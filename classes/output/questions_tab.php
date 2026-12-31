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

use quiz_psychometrics\local\diagnostic_engine;
use renderer_base;

/**
 * Table of the questions with their findings.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class questions_tab extends tab {
    /** @var int Questions on one page. */
    private const PAGE_SIZE = 100;

    /** @var string[] Columns that can be sorted, and the property behind them. */
    private const SORT = ['slot' => 'sortorder', 'facility' => 'facility', 'pbis' => 'pbis', 'alphadel' => 'alphadel',
        'irta' => 'irta', 'irtb' => 'irtb'];

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        global $PAGE;
        $level = optional_param('level', '', PARAM_ALPHA);
        $level = in_array($level, ['red', 'amber', 'green'], true) ? $level : '';
        $sort = optional_param('sort', 'slot', PARAM_ALPHA);
        $sort = isset(self::SORT[$sort]) ? $sort : 'slot';
        $down = optional_param('down', false, PARAM_BOOL);
        $number = max(0, optional_param('page', 0, PARAM_INT));

        $rows = array_map(
            fn($row) => ['row' => $row, 'level' => diagnostic_engine::level($row->flags)],
            array_values($this->page->items)
        );
        $counts = array_count_values(array_column($rows, 'level'));
        $rows = array_filter($rows, fn($row) => $level === '' || $row['level'] === $level);
        self::sort($rows, self::SORT[$sort], $down);
        $url = $this->page->address();
        $url->params(array_filter(['level' => $level, 'sort' => $sort === 'slot' ? '' : $sort, 'down' => (int) $down]));
        $shown = array_slice($rows, $number * self::PAGE_SIZE, self::PAGE_SIZE);
        $PAGE->requires->js_call_amd('quiz_psychometrics/details', 'init', [(int) $this->page->run->id]);

        return [
            'levels' => $this->level_links($level, $counts),
            'columns' => $this->columns($sort, $down, $level),
            'rows' => array_map([$this, 'export_row'], $shown),
            'empty' => !$rows,
            'irt' => $this->has_irt(),
            'paging' => $output->render(new \paging_bar(count($rows), $number, self::PAGE_SIZE, $url)),
        ];
    }

    /**
     * Whether an item response model was calculated.
     *
     * @return bool
     */
    private function has_irt(): bool {
        return !empty($this->page->result['irt']);
    }

    /**
     * Sorts the questions. Questions without a value come last in both directions.
     *
     * @param array[] $rows
     * @param string $property
     * @param bool $down
     */
    private static function sort(array &$rows, string $property, bool $down): void {
        usort($rows, function ($a, $b) use ($property, $down) {
            [$x, $y] = [$a['row']->$property, $b['row']->$property];
            if ($x === null || $y === null) {
                return ($x === null) <=> ($y === null);
            }
            return $down ? (float) $y <=> (float) $x : (float) $x <=> (float) $y;
        });
    }

    /**
     * Links that show only the questions of one colour.
     *
     * @param string $current
     * @param int[] $counts
     * @return array[]
     */
    private function level_links(string $current, array $counts): array {
        $links = [];
        foreach (['' => 'all', 'red' => 'red', 'amber' => 'amber', 'green' => 'green'] as $value => $name) {
            $url = $this->page->address();
            if ($value !== '') {
                $url->param('level', $value);
            }
            $links[] = [
                'url' => $url->out(false),
                'level' => $value,
                'label' => get_string('level' . $name, 'quiz_psychometrics'),
                'count' => $value === '' ? array_sum($counts) : ($counts[$value] ?? 0),
                'active' => $value === $current,
            ];
        }
        return $links;
    }

    /**
     * Headings with links for sorting.
     *
     * @param string $sort
     * @param bool $down
     * @param string $level
     * @return array[]
     */
    private function columns(string $sort, bool $down, string $level): array {
        $columns = [];
        foreach (array_keys(self::SORT) as $name) {
            if (in_array($name, ['irta', 'irtb'], true) && !$this->has_irt()) {
                continue;
            }
            $url = $this->page->address();
            $url->params(array_filter(['level' => $level, 'sort' => $name, 'down' => (int) ($sort === $name && !$down)]));
            $columns[] = [
                'name' => $name,
                'label' => get_string($name === 'slot' ? 'question' : $name, 'quiz_psychometrics'),
                'help' => $name === 'slot' ? '' : get_string($name . '_help', 'quiz_psychometrics'),
                'url' => $url->out(false),
                'number' => $name !== 'slot',
                'sorted' => $sort === $name,
                'direction' => $down ? 'descending' : 'ascending',
                'down' => $down,
            ];
        }
        return $columns;
    }

    /**
     * One line of the table.
     *
     * @param array $entry
     * @return array
     */
    private function export_row(array $entry): array {
        $row = $entry['row'];
        $alpha = $this->page->result['summary']['alpha'];
        return [
            'id' => (int) $row->id,
            'slot' => (int) $row->slot,
            'name' => format::name($row->item, $this->page->context),
            'type' => self::type_name($row->item->qtype),
            'random' => $row->item->random,
            'level' => $entry['level'],
            'levelname' => get_string('level' . $entry['level'], 'quiz_psychometrics'),
            'responses' => (int) $row->responses,
            'facility' => format::percent($row->facility),
            'pbis' => format::number($row->pbis),
            'alphadel' => format::number($row->alphadel),
            'better' => $row->alphadel !== null && $alpha !== null && $row->alphadel > $alpha + 0.005,
            'irt' => $this->has_irt(),
            'irta' => format::number($row->irta),
            'irtb' => format::number($row->irtb),
            'flags' => format::flags($row->flags, $row->item),
        ];
    }

    /**
     * Name of a question type, also when its plugin is gone.
     *
     * @param string $qtype
     * @return string
     */
    private static function type_name(string $qtype): string {
        return $qtype !== '' && \question_bank::qtype_exists($qtype) ? \question_bank::get_qtype_name($qtype) : $qtype;
    }
}
