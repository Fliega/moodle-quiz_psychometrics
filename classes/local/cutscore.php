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
 * Pass marks: how many students pass, how sure that decision is, and the pass mark a panel of judges suggests.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cutscore {
    /**
     * Number of students by result in tenths of a percent, as exact as a pass mark can be entered.
     *
     * Whole percentages are not enough: with a pass mark of 57.3, a result of 57.5 has to pass.
     *
     * @param spool $spool
     * @return int[]
     */
    public static function tenths(spool $spool): array {
        $counts = [];
        foreach ($spool->rows() as $row) {
            $tenths = (int) floor(regrade_simulator::percent($row, $spool->items) * 10 + 1e-6);
            $counts[$tenths] = ($counts[$tenths] ?? 0) + 1;
        }
        ksort($counts);
        return $counts;
    }

    /**
     * Effect of a pass mark.
     *
     * @param array $result Decoded resultjson of a run.
     * @param float $cut Percentage.
     * @return array With the keys passed, share, near and nearshare, and theta and thetasem with an item response model.
     */
    public static function evaluate(array $result, float $cut): array {
        $summary = $result['summary'];
        $sem = $summary['sem'];
        $passed = $near = 0;
        // Analyses without the finer counts have whole percentages only.
        $steps = isset($summary['tenths']) ? 10 : 1;
        foreach ($summary['tenths'] ?? $summary['histogram'] as $step => $count) {
            $passed += $step >= ceil($cut * $steps - 1e-6) ? $count : 0;
            $near += $sem !== null && abs(($step + 0.5) / $steps - $cut) <= $sem ? $count : 0;
        }
        $n = max(1, $summary['n']);
        $answer = ['passed' => $passed, 'share' => $passed / $n * 100, 'near' => $near, 'nearshare' => $near / $n * 100,
            'theta' => null, 'thetasem' => null];
        $irt = $result['irt'] ?? null;
        if ($irt && !empty($irt['expected'])) {
            $answer['theta'] = self::theta_at($irt['theta'], $irt['expected'], $cut);
            if ($answer['theta'] !== null) {
                $information = self::value_at($irt['theta'], $irt['information'], $answer['theta']);
                $answer['thetasem'] = $information > 1e-6 ? 1 / sqrt($information) : null;
            }
        }
        return $answer;
    }

    /**
     * Ability at which the expected result crosses the pass mark.
     *
     * @param float[] $theta
     * @param float[] $expected Percentages.
     * @param float $cut
     * @return float|null Null when the mark lies outside of the curve.
     */
    private static function theta_at(array $theta, array $expected, float $cut): ?float {
        for ($i = 1; $i < count($theta); $i++) {
            if ($expected[$i - 1] <= $cut && $expected[$i] >= $cut && $expected[$i] > $expected[$i - 1]) {
                $share = ($cut - $expected[$i - 1]) / ($expected[$i] - $expected[$i - 1]);
                return $theta[$i - 1] + $share * ($theta[$i] - $theta[$i - 1]);
            }
        }
        return null;
    }

    /**
     * Value of a curve between two of its points.
     *
     * @param float[] $x
     * @param float[] $y
     * @param float $at
     * @return float
     */
    private static function value_at(array $x, array $y, float $at): float {
        for ($i = 1; $i < count($x); $i++) {
            if ($at <= $x[$i]) {
                return $y[$i - 1] + ($at - $x[$i - 1]) / ($x[$i] - $x[$i - 1]) * ($y[$i] - $y[$i - 1]);
            }
        }
        return (float) end($y);
    }

    /**
     * Saves the ratings of a judge.
     *
     * @param int $quizid
     * @param int $userid
     * @param array $ratings Percentage by entry id, '' removes a rating.
     * @param int[] $entryids Questions of the quiz.
     */
    public static function save_ratings(int $quizid, int $userid, array $ratings, array $entryids): void {
        global $DB;
        $key = ['quizid' => $quizid, 'userid' => $userid];
        $transaction = $DB->start_delegated_transaction();
        $old = $DB->get_records_menu('quiz_psychometrics_ratings', $key, '', 'entryid, id');
        foreach (array_intersect(array_keys($ratings), $entryids) as $entryid) {
            $rating = trim((string) $ratings[$entryid]);
            if ($rating === '' || !is_number($rating)) {
                if ($rating === '' && isset($old[$entryid])) {
                    $DB->delete_records('quiz_psychometrics_ratings', ['id' => $old[$entryid]]);
                }
                continue;
            }
            $rating = max(0, min(100, (int) round((float) $rating)));
            $row = $key + ['entryid' => $entryid, 'rating' => $rating, 'timemodified' => time()];
            if (isset($old[$entryid])) {
                $DB->update_record('quiz_psychometrics_ratings', (object) ($row + ['id' => $old[$entryid]]));
            } else {
                $DB->insert_record('quiz_psychometrics_ratings', (object) $row);
            }
        }
        $transaction->allow_commit();
    }

    /**
     * Pass mark from the ratings: the mean of all judges for each question, weighted with its marks.
     *
     * @param int $quizid
     * @param stdClass[] $items Result of runner::items().
     * @return array With the keys cut (null until every question has a rating), judges, rated and means.
     */
    public static function angoff(int $quizid, array $items): array {
        global $DB;
        $means = $DB->get_records_sql_menu(
            "SELECT entryid, AVG(rating) AS mean FROM {quiz_psychometrics_ratings} WHERE quizid = ? GROUP BY entryid",
            [$quizid]
        );
        $sum = $marks = 0.0;
        $rated = 0;
        foreach ($items as $row) {
            if (isset($means[$row->entryid])) {
                $rated++;
                $sum += $means[$row->entryid] * $row->item->maxmark;
                $marks += $row->item->maxmark;
            }
        }
        return [
            'cut' => $items && $rated === count($items) ? $sum / $marks : null,
            'judges' => $DB->count_records_sql(
                "SELECT COUNT(DISTINCT userid) FROM {quiz_psychometrics_ratings} WHERE quizid = ?",
                [$quizid]
            ),
            'rated' => $rated,
            'means' => array_map('floatval', $means),
        ];
    }
}
