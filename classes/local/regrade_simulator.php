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

use stdClass;

/**
 * Shows what dropping questions or changing their key would do, without touching a grade.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class regrade_simulator {
    /** @var int Most scored answers for a simulation while somebody waits. */
    public const MAX_CELLS = 400000;

    /**
     * Compares the quiz as it is with the changed one.
     *
     * @param stdClass $quiz
     * @param run_config $config With a scenario.
     * @param float|null $pass Percentage needed to pass.
     * @return array With the keys before and after (n, k, alpha, sem, mean, passed), up, down, same and largest.
     */
    public static function simulate(stdClass $quiz, run_config $config, ?float $pass = null): array {
        $spool = (new data_normalizer($quiz, $config))->run();
        $changed = $spool->with_scenario($config->scenario ?? []);
        $before = (new ctt_calculator($spool))->run()['summary'];
        $after = (new ctt_calculator($changed))->run()['summary'];

        $result = ['up' => 0, 'down' => 0, 'same' => 0, 'largest' => 0.0];
        $passed = ['before' => 0, 'after' => 0];
        $new = $changed->rows();
        foreach ($spool->rows() as $row) {
            $old = self::percent($row, $spool->items);
            $now = self::percent($new->current(), $changed->items);
            $new->next();
            $shift = $now - $old;
            $result[abs($shift) < 0.005 ? 'same' : ($shift > 0 ? 'up' : 'down')]++;
            $result['largest'] = abs($shift) > abs($result['largest']) ? $shift : $result['largest'];
            $passed['before'] += $pass !== null && $old >= $pass - 1e-6 ? 1 : 0;
            $passed['after'] += $pass !== null && $now >= $pass - 1e-6 ? 1 : 0;
        }
        foreach (['before' => $before, 'after' => $after] as $side => $summary) {
            $result[$side] = array_intersect_key($summary, array_flip(['n', 'k', 'alpha', 'sem', 'mean']));
            $result[$side]['passed'] = $pass === null ? null : $passed[$side];
        }
        return $result;
    }

    /**
     * Percentage of one student. Marks below zero count as zero, as in the quiz itself.
     *
     * @param array $row
     * @param item[] $items
     * @return float
     */
    private static function percent(array $row, array $items): float {
        $earned = $possible = 0.0;
        foreach ($row['x'] as $j => $x) {
            if ($x !== null) {
                $earned += $x * $items[$j]->maxmark;
                $possible += $items[$j]->maxmark;
            }
        }
        return $possible > 0 ? max(0, $earned / $possible * 100) : 0.0;
    }

    /**
     * Checks a scenario from the browser against the questions of the quiz.
     *
     * @param array $drop Entry ids.
     * @param array $rekey Lists of option numbers by entry id.
     * @param stdClass[] $items Result of runner::items().
     * @return array Scenario with allowed values only, in a fixed order.
     */
    public static function clean_scenario(array $drop, array $rekey, array $items): array {
        $scenario = ['drop' => [], 'rekey' => []];
        foreach ($items as $row) {
            $entryid = (int) $row->entryid;
            if ($entryid && in_array($entryid, $drop)) {
                $scenario['drop'][] = $entryid;
            } else if ($entryid && isset($rekey[$entryid]) && $row->item->single) {
                $keys = array_intersect(array_keys($row->item->options), array_map('intval', $rekey[$entryid]));
                if ($keys && array_values($keys) !== $row->item->keyed_options()) {
                    $scenario['rekey'][$entryid] = array_values($keys);
                }
            }
        }
        return $scenario;
    }
}
