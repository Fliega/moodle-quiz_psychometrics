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

namespace quiz_psychometrics\local\export;

use quiz_psychometrics\local\item;

/**
 * Raw answers, and the table that explains the codes of the questions.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class raw_writer extends writer {
    /** @var string One line for each student. */
    private const STREAM = 'Raw/attempts_stream.ndjson';

    /** @var string One line for each question. */
    private const ITEMS = 'items.csv';

    #[\Override]
    protected function start(): void {
        $this->write_csv(self::ITEMS, ['code', 'slot', 'name', 'type', 'max_mark', 'random', 'right_options', 'options']);
        foreach ($this->spool->items as $j => $item) {
            $options = [];
            foreach ($item->options as $number => $option) {
                $options[] = item::letter($number) . '=' . $option['label'];
            }
            $this->write_csv(self::ITEMS, [
                $this->codes[$j],
                $item->slot,
                $item->name,
                $item->qtype,
                (float) $item->maxmark,
                (int) $item->random,
                implode('+', array_map([item::class, 'letter'], $item->keyed_options())),
                implode(' | ', $options),
            ]);
        }
        $this->write(self::STREAM, '');
    }

    #[\Override]
    public function add(array $row): void {
        $answers = [];
        foreach ($row['x'] as $j => $x) {
            if ($x !== null) {
                $answers[$this->codes[$j]] = ['score' => $x];
                if ($row['o'][$j] !== null) {
                    $answers[$this->codes[$j]]['options'] = array_map([item::class, 'letter'], $row['o'][$j]);
                }
            }
        }
        $line = ['id' => $row['id'], 'seconds' => $row['t'], 'group' => $row['g'], 'answers' => (object) $answers];
        $this->write(self::STREAM, json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n");
    }
}
