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

namespace quiz_psychometrics\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy API.
 *
 * Results describe questions, so nothing about single students is stored. What remains are the people who rate questions and
 * who change the scoring.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string[] Tables with a column userid. */
    private const TABLES = ['quiz_psychometrics_actions', 'quiz_psychometrics_ratings'];

    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('quiz_psychometrics_actions', [
            'userid' => 'privacy:metadata:actions:userid',
            'action' => 'privacy:metadata:actions:action',
            'questionid' => 'privacy:metadata:actions:questionid',
            'timecreated' => 'privacy:metadata:timecreated',
        ], 'privacy:metadata:actions');
        $collection->add_database_table('quiz_psychometrics_ratings', [
            'userid' => 'privacy:metadata:ratings:userid',
            'entryid' => 'privacy:metadata:ratings:entryid',
            'rating' => 'privacy:metadata:ratings:rating',
            'timemodified' => 'privacy:metadata:timemodified',
        ], 'privacy:metadata:ratings');
        $collection->add_external_location_link('worker', [
            'answers' => 'privacy:metadata:worker:answers',
            'group' => 'privacy:metadata:worker:group',
        ], 'privacy:metadata:worker');
        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        foreach (self::TABLES as $table) {
            $list->add_from_sql(
                "SELECT ctx.id
                   FROM {" . $table . "} data
                   JOIN {course_modules} cm ON cm.instance = data.quizid
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                   JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :level
                  WHERE data.userid = :userid",
                ['level' => CONTEXT_MODULE, 'userid' => $userid]
            );
        }
        return $list;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist) {
        $quizid = self::quizid($userlist->get_context());
        if ($quizid) {
            foreach (self::TABLES as $table) {
                $userlist->add_from_sql('userid', 'SELECT userid FROM {' . $table . '} WHERE quizid = ?', [$quizid]);
            }
        }
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            $quizid = self::quizid($context);
            if (!$quizid) {
                continue;
            }
            $key = ['quizid' => $quizid, 'userid' => $contextlist->get_user()->id];
            $data = ['ratings' => [], 'actions' => []];
            foreach ($DB->get_records('quiz_psychometrics_ratings', $key, 'id') as $row) {
                $data['ratings'][] = [
                    'question' => $row->entryid,
                    'rating' => $row->rating,
                    'time' => transform::datetime($row->timemodified),
                ];
            }
            foreach ($DB->get_records('quiz_psychometrics_actions', $key, 'id') as $row) {
                $data['actions'][] = [
                    'question' => $row->questionid,
                    'action' => $row->action,
                    'time' => transform::datetime($row->timecreated),
                ];
            }
            if ($data['ratings'] || $data['actions']) {
                writer::with_context($context)->export_data([get_string('pluginname', 'quiz_psychometrics')], (object) $data);
            }
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        $quizid = self::quizid($context);
        if ($quizid) {
            $DB->delete_records('quiz_psychometrics_ratings', ['quizid' => $quizid]);
            self::forget_actors('quizid = ?', [$quizid]);
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        foreach ($contextlist->get_contexts() as $context) {
            self::delete_users($context, [$contextlist->get_user()->id]);
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist) {
        self::delete_users($userlist->get_context(), $userlist->get_userids());
    }

    /**
     * Deletes the ratings of people and takes their names out of the list of changes.
     *
     * The changes themselves stay. They explain why the grades of others are what they are.
     *
     * @param \context $context
     * @param int[] $userids
     */
    private static function delete_users(\context $context, array $userids): void {
        global $DB;
        $quizid = self::quizid($context);
        if (!$quizid || !$userids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids);
        array_unshift($params, $quizid);
        $DB->delete_records_select('quiz_psychometrics_ratings', "quizid = ? AND userid $insql", $params);
        self::forget_actors("quizid = ? AND userid $insql", $params);
    }

    /**
     * Sets the person of changes to nobody.
     *
     * @param string $where
     * @param array $params
     */
    private static function forget_actors(string $where, array $params): void {
        global $DB;
        $DB->set_field_select('quiz_psychometrics_actions', 'userid', 0, $where, $params);
    }

    /**
     * Quiz of a context.
     *
     * @param \context $context
     * @return int 0 when the context is something else.
     */
    private static function quizid(\context $context): int {
        $cm = $context instanceof \context_module ? get_coursemodule_from_id('quiz', $context->instanceid) : null;
        return $cm ? (int) $cm->instance : 0;
    }
}
