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
use core\output\notification;
use moodle_url;
use quiz_psychometrics\output\format;
use quiz_psychometrics\output\page;
use stdClass;

/**
 * Everything on the page of the report that does more than show something.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class page_actions {
    /** @var run_config Filters from the address. */
    public readonly run_config $config;

    /** @var stdClass The quiz. */
    private stdClass $quiz;

    /** @var stdClass|\cm_info The course module. */
    private $cm;

    /** @var context_module Context of the quiz. */
    private context_module $context;

    /**
     * Reads the filters.
     *
     * @param stdClass $quiz
     * @param stdClass|\cm_info $cm
     * @param context_module $context
     * @param int $groupid
     */
    public function __construct(stdClass $quiz, $cm, context_module $context, int $groupid) {
        $this->quiz = $quiz;
        $this->cm = $cm;
        $this->context = $context;
        $variable = group_variable::clean(optional_param('dif', '', PARAM_RAW_TRIMMED));
        $this->config = run_config::create(
            $groupid,
            optional_param('attempts', 'graded', PARAM_ALPHA),
            optional_param('rapid', false, PARAM_BOOL),
            access::compares($cm, $context, $variable) ? $variable : ''
        );
    }

    /**
     * Carries out the action of the request, if there is one.
     *
     * @return string|null HTML of a confirmation, null when the page is to be shown as usual.
     */
    public function handle(): ?string {
        $action = optional_param('do', '', PARAM_ALPHA);
        $handlers = [
            'refresh' => 'refresh',
            'apply' => 'apply',
            'restore' => 'restore',
            'rate' => 'rate',
            'export' => 'export',
        ];
        if (!isset($handlers[$action])) {
            return null;
        }
        require_sesskey();
        return $this->{$handlers[$action]}();
    }

    /**
     * Address of a tab with the current filters.
     *
     * @param string $tab
     * @return moodle_url
     */
    private function url(string $tab): moodle_url {
        return page::url((int) $this->cm->id, $tab, $this->config);
    }

    /**
     * Calculates again.
     */
    private function refresh(): void {
        \core_php_time_limit::raise(300);
        runner::ensure($this->quiz, $this->config, true);
        redirect($this->url(optional_param('tab', 'questions', PARAM_ALPHA)));
    }

    /**
     * Asks for confirmation of the changes that were tried in the simulator, and requests them after the confirmation.
     *
     * @return string|null
     */
    private function apply(): ?string {
        global $OUTPUT;
        $this->require_whole_quiz();
        $items = runner::items((int) runner::ensure($this->quiz, $this->config)->id);
        [$drop, $rekey] = self::posted_scenario();
        $scenario = regrade_simulator::clean_scenario($drop, $rekey, $items);
        $changes = [];
        foreach ($items as $row) {
            $entryid = (int) $row->entryid;
            if (in_array($entryid, $scenario['drop'], true)) {
                $changes[] = [$row, 'drop', []];
            } else if (isset($scenario['rekey'][$entryid])) {
                $changes[] = [$row, 'rekey', $scenario['rekey'][$entryid]];
            }
        }
        $url = $this->url('simulator');
        if (!$changes) {
            redirect($url, get_string('nochanges', 'quiz_psychometrics'), null, notification::NOTIFY_INFO);
        }
        foreach ($changes as [$row, $action]) {
            // Everything is checked before the first change, so that a refusal does not leave half of them done.
            $waiting = adjustment::is_waiting((int) $this->quiz->id, (int) $row->entryid);
            $obstacle = $waiting ? 'applyopen' : adjustment::obstacle($row, $action);
            if ($obstacle) {
                $name = format::name($row->item, $this->context);
                redirect($url, s($name) . ': ' . get_string($obstacle, 'quiz_psychometrics'), null, notification::NOTIFY_ERROR);
            }
            adjustment::require_rights($this->context, $action, (int) $row->questionid);
        }
        if (!optional_param('confirm', false, PARAM_BOOL)) {
            return $OUTPUT->render_from_template('quiz_psychometrics/confirm', $this->confirmation($changes));
        }
        foreach ($changes as [$row, $action, $keys]) {
            adjustment::request($this->quiz, $row, $action, $keys);
        }
        redirect($url, get_string('changesqueued', 'quiz_psychometrics'), null, notification::NOTIFY_SUCCESS);
    }

    /**
     * Reads the form of the simulator.
     *
     * Keys arrive as key[<entry>_<option>] = 1, because Moodle does not read arrays of arrays.
     *
     * @return array Entry ids to drop, and option numbers by entry id.
     */
    private static function posted_scenario(): array {
        $rekey = [];
        foreach (array_keys(optional_param_array('key', [], PARAM_BOOL)) as $name) {
            if (preg_match('~^(\d+)_(\d+)$~', (string) $name, $match)) {
                $rekey[(int) $match[1]][] = (int) $match[2];
            }
        }
        return [array_values(optional_param_array('drop', [], PARAM_INT)), $rekey];
    }

    /**
     * Data of the page that asks before grades change.
     *
     * @param array[] $changes
     * @return array
     */
    private function confirmation(array $changes): array {
        $lines = [];
        $fields = [];
        foreach ($changes as [$row, $action, $keys]) {
            $lines[] = ['text' => get_string('confirm' . $action, 'quiz_psychometrics', [
                'slot' => $row->slot,
                'name' => format::name($row->item, $this->context),
                'keys' => implode(', ', array_map([item::class, 'letter'], $keys)),
            ])];
            if ($action === 'drop') {
                $fields[] = ['name' => 'drop[]', 'value' => $row->entryid];
            }
            foreach ($keys as $number) {
                $fields[] = ['name' => 'key[' . $row->entryid . '_' . $number . ']', 'value' => 1];
            }
        }
        return [
            'changes' => $lines,
            'fields' => array_merge($fields, page::hidden_fields($this->url('simulator'))),
            'action' => (new moodle_url('/mod/quiz/report.php'))->out(false),
            'cancel' => $this->url('simulator')->out(false),
            'sesskey' => sesskey(),
            'rekey' => in_array('rekey', array_column($changes, 1), true),
        ];
    }

    /**
     * Gives a dropped question its marks back.
     */
    private function restore(): void {
        global $DB;
        $this->require_whole_quiz();
        $key = ['id' => required_param('actionid', PARAM_INT), 'quizid' => $this->quiz->id];
        $action = $DB->get_record('quiz_psychometrics_actions', $key, '*', MUST_EXIST);
        adjustment::require_rights($this->context, 'restore', (int) $action->questionid);
        $message = get_string('changesqueued', 'quiz_psychometrics');
        $type = notification::NOTIFY_SUCCESS;
        try {
            adjustment::request_restore($this->quiz, $action);
        } catch (\moodle_exception $e) {
            // Somebody else was faster, or the button was pressed twice.
            $message = $e->getMessage();
            $type = notification::NOTIFY_ERROR;
        }
        redirect($this->url('simulator'), $message, null, $type);
    }

    /**
     * Saves the ratings of a judge.
     */
    private function rate(): void {
        global $USER;
        require_capability('quiz/psychometrics:rate', $this->context);
        $items = runner::items((int) runner::ensure($this->quiz, $this->config)->id);
        cutscore::save_ratings(
            (int) $this->quiz->id,
            (int) $USER->id,
            optional_param_array('rating', [], PARAM_RAW_TRIMMED),
            array_filter(array_map(fn($row) => (int) $row->entryid, $items))
        );
        redirect($this->url('cutscore'), get_string('ratingssaved', 'quiz_psychometrics'), null, notification::NOTIFY_SUCCESS);
    }

    /**
     * Sends the export.
     */
    private function export(): void {
        require_capability('quiz/psychometrics:export', $this->context);
        $only = optional_param('only', '', PARAM_ALPHA) === 'report';
        (new export_hub($this->quiz, $this->context, $this->config))->send($only);
        exit;
    }

    /**
     * Changes to the scoring concern everybody, so they need the right to see everybody.
     */
    private function require_whole_quiz(): void {
        if (!access::sees_everybody($this->cm, $this->context)) {
            throw new \required_capability_exception($this->context, 'moodle/site:accessallgroups', 'nopermissions', '');
        }
    }
}
