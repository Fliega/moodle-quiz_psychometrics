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

use quiz_psychometrics\local\ctt_calculator;
use quiz_psychometrics\local\drift_tracker;
use quiz_psychometrics\local\access;
use quiz_psychometrics\local\group_variable;
use renderer_base;

/**
 * Comparison of groups, and comparison with earlier quizzes.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class fairness_tab extends tab {
    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $page = $this->page;
        $options = [['value' => '', 'label' => get_string('none'), 'selected' => $page->config->dif === '']];
        foreach (group_variable::options() as $value => $label) {
            if (!access::compares($page->cm, $page->context, $value)) {
                continue;
            }
            $options[] = ['value' => $value, 'label' => $label, 'selected' => $value === $page->config->dif];
        }
        $dif = $page->result['dif'] ?? null;
        $data = [
            'action' => (new \moodle_url('/mod/quiz/report.php'))->out(false),
            'fields' => page::hidden_fields($page->address(), ['dif']),
            'options' => $options,
            'chosen' => $page->config->dif !== '',
            'minimum' => ctt_calculator::MIN_GROUP,
            'compared' => !empty($dif['focal']),
            'drift' => $page->everybody ? $this->drift() : [],
            'everybody' => $page->everybody,
        ];
        if ($dif) {
            $data['sizes'] = $this->sizes($dif);
        }
        if ($data['compared']) {
            $data['reference'] = $dif['reference'];
            $data['rows'] = $this->comparisons();
        }
        return $data;
    }

    /**
     * Groups and the number of students in each. Very small ones could point to single people and are summed up.
     *
     * @param array $dif
     * @return array[]
     */
    private function sizes(array $dif): array {
        $compared = array_merge([$dif['reference']], $dif['focal']);
        $sizes = [];
        $small = 0;
        foreach ($dif['sizes'] as $name => $size) {
            if ($size < ctt_calculator::MIN_STUDENTS) {
                $small += $size;
                continue;
            }
            $sizes[] = ['name' => (string) $name, 'size' => $size, 'compared' => in_array((string) $name, $compared, true)];
        }
        if ($small) {
            $sizes[] = ['name' => get_string('smallgroups', 'quiz_psychometrics'), 'size' => $small, 'compared' => false];
        }
        return $sizes;
    }

    /**
     * All comparisons, the largest difference first.
     *
     * @return array[]
     */
    private function comparisons(): array {
        $tests = [];
        foreach ($this->page->items as $row) {
            foreach ($row->details['dif'] ?? [] as $test) {
                $tests[] = [$row, $test];
            }
        }
        usort($tests, fn($a, $b) => abs($b[1]['delta']) <=> abs($a[1]['delta']));
        return array_map(fn($entry) => [
            'slot' => (int) $entry[0]->slot,
            'name' => format::name($entry[0]->item, $this->page->context),
            'group' => $entry[1]['group'],
            'delta' => format::number($entry[1]['delta']),
            'harder' => get_string($entry[1]['delta'] < 0 ? 'difharder' : 'difeasier', 'quiz_psychometrics', $entry[1]['group']),
            'p' => format::probability($entry[1]['p']),
            'logistic' => format::probability($entry[1]['logistic'] ?? null),
            'class' => get_string('difclass' . strtolower($entry[1]['class']), 'quiz_psychometrics'),
            'level' => ['A' => 'green', 'B' => 'amber', 'C' => 'red'][$entry[1]['class']],
        ], array_slice($tests, 0, 200));
    }

    /**
     * Questions that behave differently than in earlier quizzes.
     *
     * @return array[]
     */
    private function drift(): array {
        $entries = array_map(fn($row) => (int) $row->entryid, $this->page->items);
        $findings = drift_tracker::findings((int) $this->page->quiz->id, $entries);
        $rows = [];
        foreach ($this->page->items as $row) {
            $finding = $findings[$row->entryid] ?? null;
            if ($finding) {
                $rows[] = [
                    'slot' => (int) $row->slot,
                    'name' => format::name($row->item, $this->page->context),
                    'before' => format::percent($finding['before']),
                    'now' => format::percent($finding['now']),
                    'pbisbefore' => format::number($finding['pbisbefore']),
                    'pbisnow' => format::number($finding['pbisnow']),
                    'flags' => format::flags([$finding], $row->item),
                ];
            }
        }
        return $rows;
    }
}
