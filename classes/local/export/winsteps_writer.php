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
 * Control file for Winsteps with the data in fixed columns: 12 characters code, 2 blanks, then one digit for each question.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class winsteps_writer extends writer {
    /** @var string The control file. */
    private const CONTROL = 'Winsteps_Rasch/winsteps_control.ctl';

    /** @var int Highest digit for partial marks. */
    private const TOP = 8;

    /** @var array[] For each question the digit of each share of the marks, or null when there are too many shares. */
    private array $digits = [];

    #[\Override]
    protected function start(): void {
        $this->find_digits();
        $lines = [
            '&INST',
            'TITLE = "' . str_replace('"', "'", self::ascii($this->title, 60)) . '"',
            'NAME1 = 1',
            'NAMELEN = 12',
            'ITEM1 = 15',
            'NI = ' . count($this->codes),
            'XWIDE = 1',
            'CODES = 012345678',
            '; Each question has its own steps, because partial marks differ between questions.',
            'GROUPS = 0',
            '; A point means that the question was not presented to the student.',
            '&END',
        ];
        foreach ($this->spool->items as $j => $item) {
            $lines[] = str_pad(self::ascii($this->codes[$j] . ' ' . $item->name, 30), 30);
        }
        $lines[] = 'END NAMES';
        $this->write(self::CONTROL, implode("\r\n", $lines) . "\r\n");
    }

    /**
     * Finds out which shares of the marks occur. The digits must follow each other without gaps.
     */
    private function find_digits(): void {
        $values = array_fill(0, count($this->codes), []);
        foreach ($this->spool->rows() as $row) {
            foreach ($row['x'] as $j => $x) {
                if ($x !== null && count($values[$j]) <= self::TOP + 1) {
                    $values[$j][self::decimal(max(0, $x))] = true;
                }
            }
        }
        foreach ($values as $j => $shares) {
            $shares = array_map('floatval', array_keys($shares));
            sort($shares);
            if (count($shares) > self::TOP + 1) {
                $this->digits[$j] = null;
                continue;
            }
            // Right and wrong stay 1 and 0, even when all students were right.
            if (!array_diff($shares, [0.0, 1.0])) {
                $shares = [0.0, 1.0];
            }
            $this->digits[$j] = array_flip(array_map([self::class, 'decimal'], $shares));
        }
    }

    #[\Override]
    public function add(array $row): void {
        $line = str_pad(substr($row['id'], 0, 12), 14);
        foreach ($row['x'] as $j => $x) {
            if ($x === null) {
                $line .= '.';
            } else if ($this->digits[$j] === null) {
                $line .= (int) round(max(0, min(1, $x)) * self::TOP);
            } else {
                $line .= $this->digits[$j][self::decimal(max(0, $x))];
            }
        }
        $this->write(self::CONTROL, $line . "\r\n");
    }
}
