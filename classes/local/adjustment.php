<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace quiz_psychometrics\local;

use context_module;
use mod_quiz\quiz_settings;
use moodle_exception;
use question_bank;
use question_engine;
use stdClass;

/**
 * Applies what was tried in the simulator: takes a question out of the grade, or changes its right answer.
 *
 * The work is done by a task, because regrading many attempts takes longer than a page may. Every change is written down with
 * the person who asked for it, and appears in the audit dossier.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class adjustment {
    /** @var int Waiting for cron. */
    public const QUEUED = 0;

    /** @var int Being carried out. */
    public const RUNNING = 1;

    /** @var int Finished. */
    public const DONE = 2;

    /** @var int Ended with an error, nothing or only a part was changed. */
    public const FAILED = 3;

    /**
     * Reason why a question cannot be changed from here.
     *
     * @param stdClass $row Row of runner::items().
     * @param string $action drop or rekey.
     * @return string|null Key in the language file.
     */
    public static function obstacle(stdClass $row, string $action): ?string {
        if (!$row->entryid) {
            return 'applydeleted';
        }
        if ($action === 'drop') {
            // The marks belong to the slot. Without them, students who got another question there would lose theirs too.
            return $row->item->random ? 'applyrandom' : null;
        }
        if (!$row->item->single || !in_array($row->item->qtype, ['multichoice', 'truefalse'], true)) {
            return 'applytype';
        }
        return null;
    }

    /**
     * Checks the rights for a change.
     *
     * The right to use this report is not enough: whoever may not edit the quiz or the question elsewhere may not do it here.
     *
     * @param context_module $context
     * @param string $action
     * @param int $questionid
     * @param int|null $userid Null for the current person.
     */
    public static function require_rights(context_module $context, string $action, int $questionid, ?int $userid = null): void {
        global $CFG;
        require_once($CFG->libdir . '/questionlib.php');
        require_capability('quiz/psychometrics:regrade', $context, $userid);
        require_capability('mod/quiz:regrade', $context, $userid);
        if ($action === 'rekey') {
            // Uses the current user. In the task, that is the person who asked for the change.
            question_require_capability_on($questionid, 'edit');
        } else {
            require_capability('mod/quiz:manage', $context, $userid);
        }
    }

    /**
     * Writes down a change and queues it.
     *
     * @param stdClass $quiz
     * @param stdClass $row Row of runner::items().
     * @param string $action drop or rekey.
     * @param int[] $keys Numbers of the right options for rekey.
     * @return int Id of the action.
     */
    public static function request(stdClass $quiz, stdClass $row, string $action, array $keys = []): int {
        global $DB;
        $obstacle = self::obstacle($row, $action);
        if ($obstacle) {
            throw new moodle_exception($obstacle, 'quiz_psychometrics');
        }
        $details = ['name' => $row->item->name];
        if ($action === 'rekey') {
            $details['keys'] = array_map(fn($number) => $row->item->options[$number]['key'], $keys);
            $details['letters'] = implode(', ', array_map([item::class, 'letter'], $keys));
            $details['before'] = implode(', ', array_map([item::class, 'letter'], $row->item->keyed_options()));
        }
        return self::insert($quiz, (int) $row->questionid, (int) $row->entryid, (int) $row->slot, $action, $details);
    }

    /**
     * Queues giving a dropped question its marks back.
     *
     * @param stdClass $quiz
     * @param stdClass $action Row of the change to take back.
     * @return int
     */
    public static function request_restore(stdClass $quiz, stdClass $action): int {
        $details = json_decode($action->detailsjson, true);
        if ($action->action !== 'drop' || (int) $action->status !== self::DONE || empty($details['maxmark'])) {
            throw new moodle_exception('applynorestore', 'quiz_psychometrics');
        }
        return self::insert($quiz, (int) $action->questionid, (int) $action->entryid, (int) $action->slot, 'restore', [
            'name' => $details['name'],
            'slotid' => $details['slotid'],
            'maxmark' => $details['maxmark'],
        ]);
    }

    /**
     * Whether an earlier change to the question has not been carried out yet.
     *
     * @param int $quizid
     * @param int $entryid
     * @return bool
     */
    public static function is_waiting(int $quizid, int $entryid): bool {
        global $DB;
        return $DB->record_exists_select(
            'quiz_psychometrics_actions',
            'quizid = ? AND entryid = ? AND status IN (?, ?)',
            [$quizid, $entryid, self::QUEUED, self::RUNNING]
        );
    }

    /**
     * Stores an action and its task.
     *
     * @param stdClass $quiz
     * @param int $questionid
     * @param int $entryid
     * @param int $slot
     * @param string $action
     * @param array $details
     * @return int
     */
    private static function insert(
        stdClass $quiz,
        int $questionid,
        int $entryid,
        int $slot,
        string $action,
        array $details
    ): int {
        global $DB, $USER;
        if (self::is_waiting((int) $quiz->id, $entryid)) {
            throw new moodle_exception('applyopen', 'quiz_psychometrics');
        }
        $id = $DB->insert_record('quiz_psychometrics_actions', (object) [
            'quizid' => $quiz->id,
            'questionid' => $questionid,
            'entryid' => $entryid,
            'slot' => $slot,
            'action' => $action,
            'status' => self::QUEUED,
            'detailsjson' => json_encode($details, JSON_THROW_ON_ERROR),
            'userid' => $USER->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $task = new \quiz_psychometrics\task\apply_adjustment();
        $task->set_custom_data(['actionid' => $id]);
        $task->set_userid($USER->id);
        \core\task\manager::queue_adhoc_task($task);
        return $id;
    }

    /**
     * Carries out a queued action.
     *
     * @param stdClass $action Row of quiz_psychometrics_actions.
     */
    public static function apply(stdClass $action): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');
        $quizobj = quiz_settings::create((int) $action->quizid);
        // Between the click and this moment, rights can have been taken away.
        self::require_rights($quizobj->get_context(), $action->action, (int) $action->questionid);
        if (!access::sees_everybody($quizobj->get_cm(), $quizobj->get_context())) {
            throw new \required_capability_exception($quizobj->get_context(), 'moodle/site:accessallgroups', 'nopermissions', '');
        }
        $details = json_decode($action->detailsjson, true);
        self::set_status($action, self::RUNNING, $details);
        try {
            if ($action->action === 'rekey') {
                $details += self::rekey($quizobj, $action, $details['keys']);
            } else {
                $details = self::set_mark($quizobj, $action, $details) + $details;
            }
        } catch (\Throwable $e) {
            self::set_status($action, self::FAILED, $details);
            throw $e;
        }
        self::set_status($action, self::DONE, $details);
        \quiz_psychometrics\event\scoring_adjusted::create([
            'context' => $quizobj->get_context(),
            'objectid' => $action->id,
            'other' => ['quizid' => (int) $action->quizid, 'questionid' => (int) $action->questionid, 'action' => $action->action],
        ])->trigger();
    }

    /**
     * Stores the state of an action.
     *
     * @param stdClass $action
     * @param int $status
     * @param array $details
     */
    public static function set_status(stdClass $action, int $status, array $details): void {
        global $DB;
        $DB->update_record('quiz_psychometrics_actions', (object) [
            'id' => $action->id,
            'status' => $status,
            'detailsjson' => json_encode($details, JSON_THROW_ON_ERROR),
            'timemodified' => time(),
        ]);
    }

    /**
     * Drops a question by giving its slot 0 marks, or gives the marks back. This is what the quiz editing page does as well.
     *
     * @param quiz_settings $quizobj
     * @param stdClass $action
     * @param array $details
     * @return array New details.
     */
    private static function set_mark(quiz_settings $quizobj, stdClass $action, array $details): array {
        global $DB;
        $quiz = $quizobj->get_quiz();
        $structure = $quizobj->get_structure();
        if ($action->action === 'restore') {
            $slot = $DB->get_record('quiz_slots', ['id' => $details['slotid'], 'quizid' => $quiz->id], '*', MUST_EXIST);
            $mark = (float) $details['maxmark'];
            $new = [];
        } else {
            $slot = $DB->get_record('quiz_slots', ['quizid' => $quiz->id, 'slot' => $action->slot], '*', MUST_EXIST);
            $reference = $DB->get_field('question_references', 'questionbankentryid', [
                'component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $slot->id,
            ]);
            if ((int) $reference !== (int) $action->entryid) {
                // Somebody has rearranged the quiz since the analysis.
                throw new moodle_exception('applymoved', 'quiz_psychometrics');
            }
            $mark = 0.0;
            $new = ['maxmark' => (float) $slot->maxmark, 'slotid' => (int) $slot->id];
        }
        if ($structure->update_slot_maxmark($structure->get_slot_by_id($slot->id), $mark)) {
            quiz_delete_previews($quiz);
            $grades = $quizobj->get_grade_calculator();
            $grades->recompute_quiz_sumgrades();
            self::recompute($quizobj);
        }
        return $new;
    }

    /**
     * Saves a new version of the question with another key and regrades all attempts that contain the question.
     *
     * @param quiz_settings $quizobj
     * @param stdClass $action
     * @param string[] $keys Keys of the options that are right now.
     * @return array New details.
     */
    private static function rekey(quiz_settings $quizobj, stdClass $action, array $keys): array {
        global $DB;
        $quiz = $quizobj->get_quiz();
        $newid = question_editor::save_with_keys((int) $action->questionid, $keys);

        // A slot that is pinned to a version would go on using the old key for new attempts.
        $version = $DB->get_field('question_versions', 'version', ['questionid' => $newid], MUST_EXIST);
        $DB->execute(
            "UPDATE {question_references}
                SET version = ?
              WHERE usingcontextid = ? AND component = 'mod_quiz' AND questionarea = 'slot' AND questionbankentryid = ?
                    AND version IS NOT NULL",
            [$version, $quizobj->get_context()->id, $action->entryid]
        );

        $question = question_bank::load_question($newid);
        $attempts = $DB->get_fieldset_sql(
            "SELECT DISTINCT quiza.id
               FROM {quiz_attempts} quiza
               JOIN {question_attempts} qa ON qa.questionusageid = quiza.uniqueid
               JOIN {question_versions} qv ON qv.questionid = qa.questionid
              WHERE quiza.quiz = ? AND qv.questionbankentryid = ?
           ORDER BY quiza.id",
            [$quiz->id, $action->entryid]
        );
        $skipped = 0;
        foreach ($attempts as $attemptid) {
            $skipped += self::regrade_attempt($quizobj, (int) $attemptid, (int) $action->entryid, $question) ? 0 : 1;
        }
        self::recompute($quizobj);
        return ['newquestionid' => $newid, 'regraded' => count($attempts) - $skipped, 'skipped' => $skipped];
    }

    /**
     * Regrades one question in one attempt.
     *
     * @param quiz_settings $quizobj
     * @param int $attemptid
     * @param int $entryid
     * @param \question_definition $question The new version.
     * @return bool False when the question engine refused the new version.
     */
    private static function regrade_attempt(
        quiz_settings $quizobj,
        int $attemptid,
        int $entryid,
        \question_definition $question
    ): bool {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid], '*', MUST_EXIST);
        $usage = question_engine::load_questions_usage_by_activity($attempt->uniqueid);
        $done = true;
        foreach ($usage->get_slots() as $slot) {
            if ((int) $usage->get_question($slot, false)->questionbankentryid !== $entryid) {
                continue;
            }
            if ($usage->validate_can_regrade_with_other_version($slot, $question)) {
                $done = false;
                continue;
            }
            $usage->regrade_question($slot, $attempt->state === 'finished', null, $question);
        }
        question_engine::save_questions_usage_by_activity($usage);
        \mod_quiz\event\attempt_regraded::create([
            'objectid' => $attempt->id,
            'relateduserid' => $attempt->userid,
            'context' => $quizobj->get_context(),
            'other' => ['quizid' => $attempt->quiz],
        ])->trigger();
        $transaction->allow_commit();
        return $done;
    }

    /**
     * Brings attempts, quiz grades and gradebook in line with the new marks.
     *
     * @param quiz_settings $quizobj
     */
    private static function recompute(quiz_settings $quizobj): void {
        $grades = $quizobj->get_grade_calculator();
        $grades->recompute_all_attempt_sumgrades();
        $grades->recompute_all_final_grades();
        quiz_update_grades($quizobj->get_quiz(), 0, true);
    }

    /**
     * Changes made to a quiz, newest first.
     *
     * @param int $quizid
     * @param int $limit
     * @return stdClass[] With the decoded property details.
     */
    public static function log(int $quizid, int $limit = 200): array {
        global $DB;
        $rows = $DB->get_records('quiz_psychometrics_actions', ['quizid' => $quizid], 'id DESC', '*', 0, $limit);
        foreach ($rows as $row) {
            $row->details = json_decode((string) $row->detailsjson, true) ?: [];
        }
        return $rows;
    }
}
