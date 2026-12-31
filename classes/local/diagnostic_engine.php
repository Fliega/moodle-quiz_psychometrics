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
 * Turns the figures of a question into findings a teacher can act on.
 *
 * Each finding is a key. The texts belong to the language file as flag_<key> and flag_<key>_help.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class diagnostic_engine {
    /** @var string[] Colour of each finding. */
    public const LEVELS = [
        'checkkey' => 'red',
        'negative' => 'red',
        'ambiguous' => 'red',
        'bias' => 'red',
        'leak' => 'red',
        'drift' => 'amber',
        'weak' => 'amber',
        'deaddistractor' => 'amber',
        'extreme' => 'amber',
        'novariance' => 'amber',
        'healthy' => 'green',
        'acceptable' => 'green',
    ];

    /** @var float Share of the best students a wrong option needs to count as a rival of the key. */
    private const RIVAL_SHARE = 0.30;

    /**
     * Findings of one question, the most urgent first.
     *
     * @param item $item
     * @param array $result Figures from the calculator or the worker.
     * @param array[] $dif Group comparisons of this question.
     * @return array[] Each with the key flag, and options or group where they help to find the cause.
     */
    public static function flags(item $item, array $result, array $dif = []): array {
        $flags = [];
        $pbis = $result['pbis'];
        $facility = $result['facility'];
        if ($pbis === null) {
            $flags[] = ['flag' => 'novariance'];
        } else if ($pbis < 0) {
            $rivals = self::rivals($item, $result, fn($option) => ($option['pbis'] ?? 0) > settings::get('pbisdistractor'));
            $flags[] = $rivals ? ['flag' => 'checkkey', 'options' => $rivals] : ['flag' => 'negative'];
        } else if ($pbis < settings::get('pbislow')) {
            $rivals = self::rivals($item, $result, fn($option) => ($option['top'] ?? 0) >= self::RIVAL_SHARE);
            $flags[] = $rivals ? ['flag' => 'ambiguous', 'options' => $rivals] : ['flag' => 'weak'];
        }
        foreach ($dif as $test) {
            if ($test['class'] === 'C') {
                $flags[] = ['flag' => 'bias', 'group' => $test['group']];
            }
        }
        $dead = self::rivals($item, $result, fn($option) => $option['share'] < settings::get('distractormin') / 100);
        // With two options, a rarely chosen one only repeats that the question is easy.
        if ($dead && count($item->options) > 2) {
            $flags[] = ['flag' => 'deaddistractor', 'options' => $dead];
        }
        if ($facility !== null && ($facility > settings::get('tooeasy') / 100 || $facility < settings::get('toohard') / 100)) {
            $flags[] = ['flag' => 'extreme'];
        }
        if (!$flags) {
            $healthy = $facility >= 0.25 && $facility <= 0.85 && $pbis >= settings::get('pbisgood');
            $flags[] = ['flag' => $healthy ? 'healthy' : 'acceptable'];
        }
        return $flags;
    }

    /**
     * Wrong options that meet a condition.
     *
     * @param item $item
     * @param array $result
     * @param callable $condition Gets the figures of the option.
     * @return int[] Numbers of the options.
     */
    private static function rivals(item $item, array $result, callable $condition): array {
        $rivals = [];
        foreach ($result['options'] ?? [] as $number => $option) {
            if (($item->options[$number]['fraction'] ?? 1) <= 0 && $condition($option)) {
                $rivals[] = $number;
            }
        }
        return $rivals;
    }

    /**
     * Worst colour among findings.
     *
     * @param array[] $flags
     * @return string red, amber or green.
     */
    public static function level(array $flags): string {
        $levels = array_map(fn($flag) => self::LEVELS[$flag['flag']] ?? 'green', $flags);
        return in_array('red', $levels, true) ? 'red' : (in_array('amber', $levels, true) ? 'amber' : 'green');
    }

    /**
     * Adds a finding that comes from outside of the quiz, and puts the most urgent colour first.
     *
     * @param array[] $flags
     * @param array $finding
     * @return array[]
     */
    public static function add(array $flags, array $finding): array {
        // A question with a problem is not called healthy any more.
        $flags = array_filter($flags, fn($flag) => self::LEVELS[$flag['flag']] !== 'green');
        $flags[] = $finding;
        $order = ['red' => 0, 'amber' => 1];
        // The sort of PHP is stable, so the order within a colour stays.
        usort($flags, fn($a, $b) => $order[self::LEVELS[$a['flag']]] <=> $order[self::LEVELS[$b['flag']]]);
        return $flags;
    }

    /**
     * Number of questions of each colour, and the health of the quiz.
     *
     * @param float|null $alpha
     * @param string[] $levels Colour of each question.
     * @return array With the keys levels and health.
     */
    public static function totals(?float $alpha, array $levels): array {
        return [
            'levels' => array_count_values($levels) + ['red' => 0, 'amber' => 0, 'green' => 0],
            'health' => self::health($alpha, $levels),
        ];
    }

    /**
     * Health of the whole quiz from 0 to 100.
     *
     * One half comes from the reliability, where 0.5 gives nothing and 0.9 everything. The other half is the share of
     * questions without findings, where an amber question counts half.
     *
     * @param float|null $alpha
     * @param string[] $levels Colour of each question.
     * @return int|null
     */
    public static function health(?float $alpha, array $levels): ?int {
        if ($alpha === null || !$levels) {
            return null;
        }
        $points = ['green' => 1, 'amber' => 0.5, 'red' => 0];
        $items = array_sum(array_map(fn($level) => $points[$level], $levels)) / count($levels);
        // Rounded down, so that 100 always means that no question has a finding.
        return (int) floor(round(50 * max(0, min(1, ($alpha - 0.5) / 0.4)) + 50 * $items, 6));
    }
}
