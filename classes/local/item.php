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

/**
 * One question of the analysis. All versions of a question are the same item.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class item {
    /** @var int Question bank entry, 0 when the question has been deleted from the bank. */
    public int $entryid = 0;

    /** @var int Newest version that was answered. */
    public int $questionid = 0;

    /** @var int First slot of the quiz where it appeared. */
    public int $slot = 0;

    /** @var string Name in the question bank, unformatted. */
    public string $name = '';

    /** @var string Question type. */
    public string $qtype = '';

    /** @var float Marks it is worth in the quiz. */
    public float $maxmark = 1.0;

    /** @var bool Drawn from a pool, so that not everybody saw it. */
    public bool $random = false;

    /** @var bool Exactly one option can be chosen. */
    public bool $single = false;

    /** @var array[] Options: ['key' => hash of the text, 'label' => plain text, 'fraction' => float]. */
    public array $options = [];

    /**
     * Rebuilds an item from its array form.
     *
     * @param array $data
     * @return self
     */
    public static function from_array(array $data): self {
        $item = new self();
        foreach ($data as $name => $value) {
            $item->$name = $value;
        }
        return $item;
    }

    /**
     * Numbers of the options that earn full marks.
     *
     * @return int[]
     */
    public function keyed_options(): array {
        return array_keys(array_filter($this->options, fn($option) => $option['fraction'] > 0.999));
    }

    /**
     * Letter of an option as people name it: A, B, ... Z, AA.
     *
     * @param int $number Counted from 0.
     * @return string
     */
    public static function letter(int $number): string {
        $letter = '';
        for ($rest = $number; $rest >= 0; $rest = intdiv($rest, 26) - 1) {
            $letter = chr(65 + $rest % 26) . $letter;
        }
        return $letter;
    }
}
