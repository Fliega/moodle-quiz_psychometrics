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

namespace quiz_psychometrics\output;

use quiz_psychometrics\local\adjustment;
use quiz_psychometrics\local\diagnostic_engine;
use quiz_psychometrics\local\item;
use renderer_base;

/**
 * Tries changes to the scoring, applies them, and lists what was changed.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class simulator_tab extends tab {
    #[\Override]
    public function export_for_template(renderer_base $output): array {
        global $PAGE;
        $page = $this->page;
        $canapply = $page->everybody && has_all_capabilities(['quiz/psychometrics:regrade', 'mod/quiz:regrade'], $page->context);
        $PAGE->requires->js_call_amd('quiz_psychometrics/simulator', 'init', [(int) $page->run->id]);
        return [
            'action' => (new \moodle_url('/mod/quiz/report.php'))->out(false),
            'fields' => page::hidden_fields($page->address()),
            'sesskey' => sesskey(),
            'canapply' => $canapply,
            'pass' => $this->pass_percentage(),
            'rows' => array_values(array_map([$this, 'export_row'], array_filter($page->items, fn($row) => $row->entryid))),
            'measures' => array_map(fn($name) => [
                'name' => $name,
                'label' => get_string('sim' . $name, 'quiz_psychometrics'),
            ], ['k', 'alpha', 'sem', 'mean', 'passed']),
            'log' => $page->everybody ? $this->log($canapply) : [],
        ];
    }

    /**
     * Pass mark of the gradebook as a percentage, 50 when none is set.
     *
     * @return float
     */
    private function pass_percentage(): float {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch(['courseid' => $this->page->quiz->course, 'itemtype' => 'mod', 'itemmodule' => 'quiz',
            'iteminstance' => $this->page->quiz->id, 'itemnumber' => 0]);
        return $item && $item->gradepass > 0 && $item->grademax > 0 ? round($item->gradepass / $item->grademax * 100, 1) : 50.0;
    }

    /**
     * One question with its switches.
     *
     * @param \stdClass $row
     * @return array
     */
    private function export_row(\stdClass $row): array {
        $options = [];
        if ($row->item->single) {
            foreach ($row->item->options as $number => $option) {
                $options[] = [
                    'number' => $number,
                    'letter' => item::letter($number),
                    'label' => $option['label'],
                    'right' => $option['fraction'] > 0.999,
                ];
            }
        }
        $level = diagnostic_engine::level($row->flags);
        return [
            'entryid' => (int) $row->entryid,
            'slot' => (int) $row->slot,
            'name' => format::name($row->item, $this->page->context),
            'pbis' => format::number($row->pbis),
            'facility' => format::percent($row->facility),
            'level' => $level,
            'levelname' => get_string('level' . $level, 'quiz_psychometrics'),
            'options' => $options,
            'hasoptions' => (bool) $options,
            'several' => (bool) $row->item->options,
            'nodrop' => adjustment::obstacle($row, 'drop') !== null,
        ];
    }

    /**
     * Changes made so far.
     *
     * @param bool $canapply
     * @return array[]
     */
    private function log(bool $canapply): array {
        global $DB;
        $states = [
            adjustment::QUEUED => 'actionqueued',
            adjustment::RUNNING => 'actionrunning',
            adjustment::DONE => 'actiondone',
            adjustment::FAILED => 'actionfailed',
        ];
        $actions = adjustment::log((int) $this->page->quiz->id, 50);
        $users = $actions ? $DB->get_records_list('user', 'id', array_unique(array_column($actions, 'userid'))) : [];
        $restored = [];
        $log = [];
        // Newest first: a question that was given back after this entry cannot be given back again.
        foreach ($actions as $action) {
            $log[] = [
                'id' => (int) $action->id,
                'text' => self::describe($action),
                'user' => isset($users[$action->userid]) ? fullname($users[$action->userid]) : get_string('unknownuser'),
                'time' => userdate($action->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                'state' => get_string($states[(int) $action->status], 'quiz_psychometrics'),
                'failed' => (int) $action->status === adjustment::FAILED,
                'error' => (string) ($action->details['error'] ?? ''),
                'skipped' => (int) ($action->details['skipped'] ?? 0),
                'canrestore' => $canapply && $action->action === 'drop' && (int) $action->status === adjustment::DONE
                    && !isset($restored[$action->entryid]),
            ];
            if ($action->action === 'restore' && (int) $action->status !== adjustment::FAILED) {
                $restored[$action->entryid] = true;
            }
        }
        return $log;
    }

    /**
     * An action in words.
     *
     * @param \stdClass $action Row of adjustment::log().
     * @return string Plain text.
     */
    public static function describe(\stdClass $action): string {
        return get_string('log' . $action->action, 'quiz_psychometrics', [
            'slot' => $action->slot,
            'name' => format_string($action->details['name'] ?? '', true, ['escape' => false]),
            'before' => $action->details['before'] ?? '',
            'after' => $action->details['letters'] ?? '',
        ]);
    }
}
