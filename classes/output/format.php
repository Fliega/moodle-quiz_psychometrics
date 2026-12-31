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
use quiz_psychometrics\local\item;

/**
 * Figures and findings as people read them.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class format {
    /**
     * Number with fixed decimals in the language of the page.
     *
     * @param float|string|null $value
     * @param int $decimals
     * @return string An en dash when there is no value.
     */
    public static function number($value, int $decimals = 2): string {
        return $value === null ? "\u{2013}" : format_float((float) $value, $decimals);
    }

    /**
     * Share as a percentage.
     *
     * @param float|string|null $share 0 to 1.
     * @param int $decimals
     * @return string
     */
    public static function percent($share, int $decimals = 0): string {
        return $share === null ? "\u{2013}" : get_string('percents', 'moodle', format_float((float) $share * 100, $decimals));
    }

    /**
     * Probability of a test.
     *
     * @param float|null $p
     * @return string
     */
    public static function probability(?float $p): string {
        return $p !== null && $p < 0.001 ? '< ' . self::number(0.001, 3) : self::number($p, 3);
    }

    /**
     * Name of a question, plain text.
     *
     * @param item $item
     * @param \context $context
     * @return string
     */
    public static function name(item $item, \context $context): string {
        return $item->name === ''
            ? get_string('deletedquestion', 'quiz_psychometrics')
            : self::text($item->name, $context);
    }

    /**
     * A name as plain text, without markup.
     *
     * format_string() takes the sign in "p<0.05" for the start of a tag and drops the rest, so it does not get to see it.
     *
     * @param string $name
     * @param \context|null $context
     * @return string
     */
    public static function text(string $name, ?\context $context = null): string {
        // A character for private use, which no name has.
        $sign = "\u{E000}";
        $name = preg_replace('~<(?![a-z/!?])~i', $sign, $name) ?? $name;
        $options = ['escape' => false] + ($context ? ['context' => $context] : []);
        return str_replace($sign, '<', format_string($name, true, $options));
    }

    /**
     * Findings with their texts.
     *
     * @param array[] $flags
     * @param item $item
     * @return array[]
     */
    public static function flags(array $flags, item $item): array {
        $result = [];
        foreach ($flags as $flag) {
            $letters = array_map([item::class, 'letter'], $flag['options'] ?? []);
            $level = diagnostic_engine::LEVELS[$flag['flag']];
            $a = (object) [
                'options' => implode(', ', $letters),
                'group' => $flag['group'] ?? '',
                'before' => isset($flag['before']) ? self::percent($flag['before']) : '',
                'now' => isset($flag['now']) ? self::percent($flag['now']) : '',
            ];
            $result[] = [
                'label' => get_string('flag_' . $flag['flag'], 'quiz_psychometrics'),
                'help' => get_string('flag_' . $flag['flag'] . '_help', 'quiz_psychometrics', $a),
                'level' => $level,
                'levelname' => get_string('level' . $level, 'quiz_psychometrics'),
                'letters' => implode(', ', $letters),
            ];
        }
        return $result;
    }

    /**
     * Data of a chart for charts.js.
     *
     * @param string $title Read out instead of the picture.
     * @param array $x
     * @param array[] $series Each with label and data, and optionally dash.
     * @param array $options Keys kind, xlabel, ylabel, ymin, ymax, line.
     * @return array
     */
    public static function chart(string $title, array $x, array $series, array $options = []): array {
        return ['title' => $title, 'json' => json_encode(['x' => $x, 'series' => $series] + $options, JSON_THROW_ON_ERROR)];
    }
}
