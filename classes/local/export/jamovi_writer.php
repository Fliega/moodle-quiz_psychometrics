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

/**
 * One tidy table for jamovi and JASP. Both read empty cells as missing.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class jamovi_writer extends writer {
    /** @var string The table. */
    private const DATA = 'jamovi_JASP/tidy_wide_matrix.csv';

    #[\Override]
    protected function start(): void {
        $this->write_csv(self::DATA, array_merge(['id', 'seconds', 'group', 'percent'], $this->codes));
    }

    #[\Override]
    public function add(array $row): void {
        $earned = $possible = 0.0;
        foreach ($row['x'] as $j => $x) {
            if ($x !== null) {
                $earned += $x * $this->spool->items[$j]->maxmark;
                $possible += $this->spool->items[$j]->maxmark;
            }
        }
        $this->write_csv(self::DATA, array_merge(
            [$row['id'], (int) $row['t'], $row['g'], $possible > 0 ? round($earned / $possible * 100, 2) : null],
            array_map(fn($x) => $x === null ? null : (float) $x, $row['x'])
        ));
    }
}
