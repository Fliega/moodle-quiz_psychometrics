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

use core_text;
use stdClass;

/**
 * Turns the attempts of a quiz into a table of students by questions and writes it to a spool file.
 *
 * It works in two passes. The first one finds out which questions the students really got, because a random slot holds a
 * different question for each of them. The second one reads the answers in portions of attempts.
 *
 * Portions are needed because get_recordset_sql() is not a cursor everywhere: the drivers for MariaDB and MySQL load the
 * whole result before they return the first row, and a large exam has millions of question steps.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class data_normalizer {
    /** @var int Question attempts that are read at once. */
    private const PORTION = 4000;

    /** @var int Characters of an option text that are kept. */
    private const LABEL_LENGTH = 100;

    /** @var string[] Question types whose options can be told apart from the stored answer. */
    private const CHOICE_TYPES = ['multichoice', 'truefalse', 'calculatedmulti', 'multichoiceset'];

    /** @var stdClass The quiz. */
    private stdClass $quiz;

    /** @var run_config The filters. */
    private run_config $config;

    /** @var item[] By key of the item. */
    private array $items = [];

    /** @var array Question id to position in $items. */
    private array $column = [];

    /** @var array Question id to [answer id => option number]. */
    private array $optionnumber = [];

    /** @var array Counters for the notes on the page. */
    public array $stats = ['attempts' => 0, 'rapid' => 0, 'needsgrading' => 0, 'cells' => 0];

    /**
     * Prepares reading.
     *
     * @param stdClass $quiz Row of the table quiz.
     * @param run_config $config
     */
    public function __construct(stdClass $quiz, run_config $config) {
        $this->quiz = $quiz;
        $this->config = $config;
    }

    /**
     * Reads everything.
     *
     * @return spool Closed and ready to be read.
     */
    public function run(): spool {
        $this->find_items();
        $spool = new spool(array_values($this->items));
        if ($this->items) {
            $lastid = 0;
            $size = $this->portion_size();
            while ($attempts = $this->next_attempts($lastid, $size)) {
                $this->write_portion($attempts, $spool);
                $lastid = (int) array_key_last($attempts);
            }
        } else {
            // Tells a quiz without marks from one that nobody has taken yet.
            $this->stats['attempts'] = $this->size()[0];
        }
        $spool->close();
        return $spool;
    }

    /**
     * Condition for the attempts that count, for the alias quiza.
     *
     * @return array SQL and parameters.
     */
    public function attempts_sql(): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/report/reportlib.php');
        $methods = ['first' => QUIZ_ATTEMPTFIRST, 'last' => QUIZ_ATTEMPTLAST, 'highest' => QUIZ_GRADEHIGHEST];
        $method = $methods[$this->config->attempts] ?? (int) $this->quiz->grademethod;
        if ($method == QUIZ_GRADEAVERAGE) {
            // Several attempts of one person are not independent, so one has to be picked. The first is the least coached.
            $method = QUIZ_ATTEMPTFIRST;
        }
        $sql = "quiza.quiz = :quizid AND quiza.preview = 0 AND quiza.state = 'finished' AND "
            . quiz_report_grade_method_sql($method, 'quiza');
        $params = ['quizid' => (int) $this->quiz->id];
        if ($this->config->groupid) {
            $sql .= ' AND EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.userid = quiza.userid AND gm.groupid = :groupid)';
            $params['groupid'] = $this->config->groupid;
        }
        return [$sql, $params];
    }

    /**
     * Number of attempts and scored answers, to decide whether the analysis can run while somebody waits.
     *
     * @return array Attempts and answers.
     */
    public function size(): array {
        global $DB;
        [$where, $params] = $this->attempts_sql();
        $attempts = $DB->count_records_sql("SELECT COUNT(1) FROM {quiz_attempts} quiza WHERE $where", $params);
        $slots = $DB->count_records_select('quiz_slots', 'quizid = ? AND maxmark > 0', [$this->quiz->id]);
        return [$attempts, $attempts * $slots];
    }

    /**
     * First pass: the questions that were answered, newest version first for their name and options.
     */
    private function find_items(): void {
        global $DB;
        [$where, $params] = $this->attempts_sql();
        $questions = $DB->get_records_sql(
            "SELECT found.questionid, found.slot, found.maxmark, q.name, q.qtype, qv.questionbankentryid, qv.version
               FROM (SELECT qa.questionid, MIN(qa.slot) AS slot, MAX(qa.maxmark) AS maxmark
                       FROM {quiz_attempts} quiza
                       JOIN {question_attempts} qa ON qa.questionusageid = quiza.uniqueid
                      WHERE $where AND qa.maxmark > 0
                   GROUP BY qa.questionid) found
          LEFT JOIN {question} q ON q.id = found.questionid
          LEFT JOIN {question_versions} qv ON qv.questionid = q.id
           ORDER BY found.slot, qv.questionbankentryid, qv.version DESC, found.questionid",
            $params
        );
        $randomslots = $this->random_slots();
        foreach ($questions as $question) {
            $key = $question->questionbankentryid ? 'e' . $question->questionbankentryid : 'q' . $question->questionid;
            if (!isset($this->items[$key])) {
                $item = new item();
                $item->entryid = (int) $question->questionbankentryid;
                $item->questionid = (int) $question->questionid;
                $item->slot = (int) $question->slot;
                $item->name = (string) $question->name;
                $item->qtype = (string) ($question->qtype ?? 'missingtype');
                $item->maxmark = (float) $question->maxmark;
                $item->random = isset($randomslots[$item->slot]);
                $this->items[$key] = $item;
            }
            $this->column[(int) $question->questionid] = $key;
        }
        $positions = array_flip(array_keys($this->items));
        $this->column = array_map(fn($key) => $positions[$key], $this->column);
        $this->load_options($questions);
    }

    /**
     * Slots that draw their question from a pool.
     *
     * @return array Keyed by slot number.
     */
    private function random_slots(): array {
        global $DB;
        return $DB->get_records_sql_menu(
            "SELECT slot.slot, 1 AS israndom
               FROM {quiz_slots} slot
               JOIN {question_set_references} ref ON ref.itemid = slot.id
              WHERE slot.quizid = ? AND ref.component = 'mod_quiz' AND ref.questionarea = 'slot'",
            [$this->quiz->id]
        );
    }

    /**
     * Loads the options of choice questions and gives equal options of different versions the same number.
     *
     * The ids of the options change with every version of a question. Their text is what connects them.
     *
     * @param stdClass[] $questions Result of the first pass.
     */
    private function load_options(array $questions): void {
        global $DB;
        $choice = array_filter($questions, fn($question) => in_array($question->qtype, self::CHOICE_TYPES, true));
        foreach (array_chunk(array_map('intval', array_keys($choice)), 500) as $ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids);
            $answers = $DB->get_records_select(
                'question_answers',
                "question $insql",
                $params,
                'question, id',
                'id, question, answer, answerformat, fraction'
            );
            // The newest version comes first in $ids and decides about the order and the labels.
            $byquestion = array_fill_keys($ids, []);
            foreach ($answers as $answer) {
                $byquestion[(int) $answer->question][] = $answer;
            }
            foreach ($byquestion as $questionid => $list) {
                $this->add_options($questionid, $list);
            }
            $multiple = $DB->get_records_select_menu(
                'qtype_multichoice_options',
                "questionid $insql AND single = 0",
                $params,
                '',
                'questionid, single'
            );
            foreach ($ids as $id) {
                $item = array_values($this->items)[$this->column[$id]];
                $item->single = in_array($item->qtype, ['multichoice', 'truefalse'], true) && !isset($multiple[$id]);
            }
        }
    }

    /**
     * Adds the options of one version of a question to its item.
     *
     * @param int $questionid
     * @param stdClass[] $answers In the order of their ids.
     */
    private function add_options(int $questionid, array $answers): void {
        $item = array_values($this->items)[$this->column[$questionid]];
        $known = array_flip(array_column($item->options, 'key'));
        $seen = [];
        foreach ($answers as $answer) {
            $text = trim((string) $answer->answer);
            // Two options with the same text stay two options.
            $seen[$text] = ($seen[$text] ?? 0) + 1;
            $key = sha1($seen[$text] . '|' . $text);
            if (!isset($known[$key])) {
                $known[$key] = count($item->options);
                if ((int) $answer->answerformat !== (int) FORMAT_PLAIN) {
                    // Not strip_tags(): it takes the sign in "p<0.05" for the start of a tag and drops the rest.
                    $text = html_entity_decode(preg_replace('~<!--.*?-->|</?[a-z][^<>]*>~is', '', $text) ?? $text, ENT_QUOTES);
                }
                $label = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
                $item->options[] = [
                    'key' => $key,
                    'label' => core_text::substr($label, 0, self::LABEL_LENGTH),
                    'fraction' => (float) $answer->fraction,
                ];
            }
            $this->optionnumber[$questionid][(int) $answer->id] = $known[$key];
        }
    }

    /**
     * Attempts per portion, fewer when each has many questions.
     *
     * @return int
     */
    private function portion_size(): int {
        global $DB;
        $slots = $DB->count_records('quiz_slots', ['quizid' => $this->quiz->id]);
        return max(5, min(200, intdiv(self::PORTION, max(1, $slots))));
    }

    /**
     * The next attempts by id.
     *
     * @param int $lastid Id of the last attempt that was read.
     * @param int $limit
     * @return stdClass[] By id of the attempt.
     */
    private function next_attempts(int $lastid, int $limit): array {
        global $DB;
        [$where, $params] = $this->attempts_sql();
        return $DB->get_records_sql(
            "SELECT quiza.id, quiza.uniqueid, quiza.userid, quiza.timestart, quiza.timefinish
               FROM {quiz_attempts} quiza
              WHERE $where AND quiza.id > :lastid
           ORDER BY quiza.id",
            $params + ['lastid' => $lastid],
            0,
            $limit
        );
    }

    /**
     * Second pass for one portion.
     *
     * @param stdClass[] $attempts
     * @param spool $spool
     */
    private function write_portion(array $attempts, spool $spool): void {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal(array_map(fn($a) => (int) $a->uniqueid, $attempts), SQL_PARAMS_NAMED);
        $answers = $this->load_final_steps($insql, $params);
        $this->load_choices($answers, $insql, $params);
        $byusage = [];
        foreach ($answers as $answer) {
            $byusage[$answer['usage']][] = $answer;
        }
        $groups = group_variable::values($this->config->dif, $this->quiz, array_map(fn($a) => (int) $a->userid, $attempts));
        $blank = array_fill(0, count($this->items), null);
        foreach ($attempts as $attempt) {
            $this->stats['attempts']++;
            $own = $byusage[(int) $attempt->uniqueid] ?? [];
            if ($this->config->rapidfilter && $this->is_rapid($own, (int) $attempt->timestart)) {
                $this->stats['rapid']++;
                continue;
            }
            $x = $blank;
            $o = $blank;
            foreach ($own as $answer) {
                $column = $this->column[$answer['question']] ?? null;
                if ($column === null) {
                    continue;
                }
                if ($answer['state'] === 'needsgrading') {
                    $this->stats['needsgrading']++;
                    continue;
                }
                $x[$column] = round((float) $answer['fraction'], 5);
                $o[$column] = $answer['chosen'];
                $this->stats['cells']++;
            }
            $spool->add([
                'id' => settings::pseudonym((int) $attempt->userid),
                'g' => $groups[(int) $attempt->userid] ?? null,
                't' => max(0, (int) $attempt->timefinish - (int) $attempt->timestart),
                'x' => $x,
                'o' => $o,
            ]);
        }
    }

    /**
     * Result of each question attempt, and when its answer was first saved.
     *
     * @param string $insql Condition for the question usages.
     * @param array $params
     * @return array[] By id of the question attempt.
     */
    private function load_final_steps(string $insql, array $params): array {
        global $DB;
        // Autosaved steps have negative numbers and do not count until they are submitted.
        // The order follows an index. Sorted by the id of the question attempt, PostgreSQL reads the whole table for each portion.
        $steps = $DB->get_recordset_sql(
            "SELECT qas.id, qa.id AS qaid, qa.questionusageid, qa.questionid, qas.sequencenumber, qas.state, qas.fraction,
                    qas.timecreated
               FROM {question_attempts} qa
               JOIN {question_attempt_steps} qas ON qas.questionattemptid = qa.id
              WHERE qa.questionusageid $insql AND qa.maxmark > 0 AND qas.sequencenumber >= 0
           ORDER BY qa.questionusageid, qa.slot, qas.sequencenumber",
            $params
        );
        $answers = [];
        foreach ($steps as $step) {
            $id = (int) $step->qaid;
            $answers[$id] ??= [
                'usage' => (int) $step->questionusageid,
                'question' => (int) $step->questionid,
                'saved' => null,
                'chosen' => null,
            ];
            $answers[$id]['state'] = $step->state;
            $answers[$id]['fraction'] = $step->fraction;
            if ($answers[$id]['saved'] === null && $step->sequencenumber > 0 && $step->state !== 'gaveup') {
                $answers[$id]['saved'] = (int) $step->timecreated;
            }
        }
        $steps->close();
        // A question without marks for its answer, such as a survey item, says nothing about ability.
        return array_filter($answers, fn($answer) => !($answer['state'] === 'finished' && $answer['fraction'] === null));
    }

    /**
     * Adds the chosen options of choice questions.
     *
     * @param array[] $answers Result of load_final_steps(), changed in place.
     * @param string $insql Condition for the question usages.
     * @param array $params
     */
    private function load_choices(array &$answers, string $insql, array $params): void {
        global $DB;
        if (!$this->optionnumber) {
            return;
        }
        [$typesql, $typeparams] = $DB->get_in_or_equal(self::CHOICE_TYPES, SQL_PARAMS_NAMED, 'type');
        $like = $DB->sql_like('data.name', ':choice');
        $rows = $DB->get_recordset_sql(
            "SELECT data.id, qa.id AS qaid, qas.sequencenumber, data.name, data.value
               FROM {question_attempts} qa
               JOIN {question} q ON q.id = qa.questionid
               JOIN {question_attempt_steps} qas ON qas.questionattemptid = qa.id
               JOIN {question_attempt_step_data} data ON data.attemptstepid = qas.id
              WHERE qa.questionusageid $insql AND q.qtype $typesql AND qas.sequencenumber >= 0 AND qa.maxmark > 0
                    AND (data.name = 'answer' OR data.name = '_order' OR $like)
           ORDER BY qa.questionusageid, qa.slot, qas.sequencenumber, data.id",
            $params + $typeparams + ['choice' => 'choice%']
        );
        $current = null;
        $data = [];
        foreach ($rows as $row) {
            if ($current !== null && $current !== (int) $row->qaid) {
                $this->set_chosen($answers, $current, $data);
                $data = [];
            }
            $current = (int) $row->qaid;
            if ($row->name === '_order') {
                $data['order'] = array_map('intval', explode(',', $row->value));
            } else {
                // Later steps replace earlier ones completely, a choice that was taken back is stored as 0.
                $data['steps'][(int) $row->sequencenumber][$row->name] = $row->value;
            }
        }
        $rows->close();
        if ($current !== null) {
            $this->set_chosen($answers, $current, $data);
        }
        foreach ($answers as &$answer) {
            if ($answer['chosen'] === null && isset($this->optionnumber[$answer['question']])) {
                $answer['chosen'] = [];
            }
        }
    }

    /**
     * Translates the stored answer of one question attempt into option numbers.
     *
     * @param array[] $answers Changed in place.
     * @param int $id Id of the question attempt.
     * @param array $data With the keys order and steps.
     */
    private function set_chosen(array &$answers, int $id, array $data): void {
        if (!isset($answers[$id]) || empty($data['steps'])) {
            return;
        }
        $numbers = $this->optionnumber[$answers[$id]['question']] ?? [];
        $last = $data['steps'][max(array_keys($data['steps']))];
        $chosen = [];
        if (isset($data['order'])) {
            $picked = isset($last['answer']) ? [(int) $last['answer']] : [];
            foreach ($last as $name => $value) {
                if ($value && preg_match('/^choice(\d+)$/', $name, $match)) {
                    $picked[] = (int) $match[1];
                }
            }
            foreach ($picked as $position) {
                $chosen[] = $numbers[$data['order'][$position] ?? 0] ?? null;
            }
        } else if (isset($last['answer']) && $last['answer'] !== '') {
            // True/false questions store 1 for "True", which is always the first option.
            $chosen[] = $last['answer'] ? 0 : 1;
        }
        // The options may have been shuffled, their numbers follow the question.
        $chosen = array_filter($chosen, fn($number) => $number !== null);
        sort($chosen);
        $answers[$id]['chosen'] = $chosen;
    }

    /**
     * Whether an attempt was clicked through.
     *
     * Moodle stores when a page was saved and not how long each question was looked at. The time since the last page is
     * therefore divided among the questions of the page. An attempt without any answer counts as rapid too.
     *
     * @param array[] $answers Of one attempt.
     * @param int $start Start of the attempt.
     * @return bool
     */
    private function is_rapid(array $answers, int $start): bool {
        $pages = array_count_values(array_filter(array_column($answers, 'saved')));
        if (!$pages) {
            return true;
        }
        ksort($pages);
        $slow = 0;
        foreach ($pages as $time => $count) {
            if (($time - $start) / $count >= $this->config->rapidseconds) {
                $slow += $count;
            }
            $start = $time;
        }
        return $slow / array_sum($pages) * 100 < $this->config->rapidshare;
    }
}
