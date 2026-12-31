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
 * Follows a question through all quizzes that used it.
 *
 * A question that becomes much easier while it tells students apart less well has probably become known.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class drift_tracker {
    /** @var float Loss of discrimination that turns a drift into a suspected leak. */
    private const DISCRIMINATION_LOSS = 0.10;

    /**
     * Enters the results of a quiz, or replaces its earlier entry.
     *
     * @param stdClass $quiz
     * @param stdClass[] $rows Rows of quiz_psychometrics_items.
     */
    public static function record(stdClass $quiz, array $rows): void {
        global $DB;
        $time = (int) $DB->get_field_select(
            'quiz_attempts',
            'MAX(timefinish)',
            "quiz = ? AND preview = 0 AND state = 'finished'",
            [$quiz->id]
        );
        $DB->delete_records('quiz_psychometrics_history', ['quizid' => $quiz->id]);
        $history = [];
        foreach ($rows as $row) {
            if ($row->entryid && $row->facility !== null) {
                $history[] = (object) [
                    'entryid' => $row->entryid,
                    'questionid' => $row->questionid,
                    'quizid' => (int) $quiz->id,
                    'courseid' => (int) $quiz->course,
                    'responses' => $row->responses,
                    'facility' => $row->facility,
                    'pbis' => $row->pbis,
                    'irtb' => $row->irtb,
                    'timerecorded' => $time,
                ];
            }
        }
        $DB->insert_records('quiz_psychometrics_history', $history);
    }

    /**
     * Findings for the questions of a quiz.
     *
     * @param int $quizid
     * @param int[] $entryids
     * @return array[] By entry id, with the keys flag, before, now and pbisbefore, pbisnow.
     */
    public static function findings(int $quizid, array $entryids): array {
        $findings = [];
        foreach (self::history($entryids) as $entryid => $list) {
            $current = null;
            $earlier = [];
            foreach ($list as $entry) {
                if ((int) $entry->quizid === $quizid) {
                    $current = $entry;
                }
            }
            foreach ($list as $entry) {
                if ($current && $entry !== $current && $entry->timerecorded <= $current->timerecorded) {
                    $earlier[] = $entry;
                }
            }
            $finding = $current && $earlier ? self::compare($earlier, $current) : null;
            if ($finding) {
                $findings[$entryid] = $finding;
            }
        }
        return $findings;
    }

    /**
     * Adds the findings to the questions of an analysis.
     *
     * They are not stored with the analysis, because they change when other quizzes are analysed. The history only knows whole
     * quizzes, so the analysis of a single group stays as it is.
     *
     * @param stdClass $run
     * @param stdClass[] $items Rows of runner::items(), their flags are changed.
     * @param float|null $alpha
     * @return array Result of diagnostic_engine::totals().
     */
    public static function add_findings(stdClass $run, array $items, ?float $alpha): array {
        if ((int) $run->groupid === 0) {
            $findings = self::findings((int) $run->quizid, array_map(fn($row) => (int) $row->entryid, $items));
            foreach ($items as $row) {
                if (isset($findings[$row->entryid])) {
                    $row->flags = diagnostic_engine::add($row->flags, $findings[$row->entryid]);
                }
            }
        }
        return diagnostic_engine::totals($alpha, array_map(fn($row) => diagnostic_engine::level($row->flags), $items));
    }

    /**
     * Compares a quiz with the earlier ones together.
     *
     * @param stdClass[] $earlier Rows of the history.
     * @param stdClass $current
     * @return array|null
     */
    public static function compare(array $earlier, stdClass $current): ?array {
        $n = array_sum(array_column($earlier, 'responses'));
        $solved = array_sum(array_map(fn($entry) => $entry->facility * $entry->responses, $earlier));
        if ($n < 1 || $current->responses < 1) {
            return null;
        }
        $before = $solved / $n;
        $change = $current->facility - $before;
        $pooled = ($solved + $current->facility * $current->responses) / ($n + $current->responses);
        $error = sqrt(max(1e-9, $pooled * (1 - $pooled) * (1 / $n + 1 / $current->responses)));
        if (abs($change) * 100 < settings::get('driftdelta') || numbers::normal_p($change / $error) >= 0.01) {
            return null;
        }
        $known = array_filter($earlier, fn($entry) => $entry->pbis !== null);
        $pbis = $known ? array_sum(array_map(fn($entry) => (float) $entry->pbis, $known)) / count($known) : null;
        // When nearly everybody is right, there may be no discrimination left to calculate.
        $lost = $pbis !== null && $pbis - (float) $current->pbis >= self::DISCRIMINATION_LOSS;
        return [
            'flag' => $change > 0 && $lost ? 'leak' : 'drift',
            'before' => $before,
            'now' => (float) $current->facility,
            'pbisbefore' => $pbis,
            'pbisnow' => $current->pbis === null ? null : (float) $current->pbis,
        ];
    }

    /**
     * Entries of several questions, oldest first.
     *
     * @param int[] $entryids
     * @return array[] Lists of rows by entry id.
     */
    public static function history(array $entryids): array {
        global $DB;
        $history = [];
        foreach (array_chunk(array_filter(array_unique($entryids)), 1000) as $ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids);
            $rows = $DB->get_records_select('quiz_psychometrics_history', "entryid $insql", $params, 'timerecorded, id');
            foreach ($rows as $row) {
                $history[(int) $row->entryid][] = $row;
            }
        }
        return $history;
    }
}
