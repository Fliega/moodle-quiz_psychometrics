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
 * Decides when an analysis is calculated, by whom, and stores its results.
 *
 * A run is one row per quiz and set of filters. Small quizzes are calculated while the page loads. Large ones, and everything
 * that needs the worker, go to an ad-hoc task. The old results stay visible meanwhile.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class runner {
    /** @var int No results yet. */
    public const STATUS_NEW = 0;

    /** @var int Waiting for cron. */
    public const STATUS_QUEUED = 1;

    /** @var int Being calculated. */
    public const STATUS_RUNNING = 2;

    /** @var int Results are stored. */
    public const STATUS_DONE = 3;

    /** @var int The last calculation ended with an error. */
    public const STATUS_FAILED = 4;

    /** @var int Seconds after which a waiting or running analysis is taken for lost. */
    private const LOST_AFTER = 2 * HOURSECS;

    /** @var int Fewest students for an entry in the history of a question. */
    private const MIN_HISTORY = 20;

    /** @var int Raised when stored results of an earlier release are incomplete, so that they are calculated again. */
    private const VERSION = 2;

    /**
     * Returns the run for these filters and makes sure that current results exist or are on their way.
     *
     * @param stdClass $quiz
     * @param run_config $config
     * @param bool $force Calculate again even though nothing has changed.
     * @return stdClass Row of quiz_psychometrics_runs.
     */
    public static function ensure(stdClass $quiz, run_config $config, bool $force = false): stdClass {
        global $DB;
        $run = self::get_run($quiz, $config);
        $state = self::state_hash($quiz, $config);
        $active = in_array((int) $run->status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true);
        if ($active && $run->timemodified > time() - self::LOST_AFTER) {
            return $run;
        }
        if (!$force && $run->statehash === $state && (int) $run->status === self::STATUS_DONE) {
            return $run;
        }
        // An analysis that failed is not repeated at every visit, only after a change or on request.
        if (!$force && $run->statehash === $state && (int) $run->status === self::STATUS_FAILED) {
            return $run;
        }

        [$attempts, $cells] = (new data_normalizer($quiz, $config))->size();
        $worker = worker_client::is_available() && $attempts >= worker_client::MIN_IRT;
        $large = $cells > (int) settings::get('cellthreshold');
        if (!$large) {
            $run = self::execute($quiz, $run, false);
        }
        if ($large || $worker) {
            self::queue($run);
        }
        return $DB->get_record('quiz_psychometrics_runs', ['id' => $run->id], '*', MUST_EXIST);
    }

    /**
     * Hands a run to cron.
     *
     * @param stdClass $run
     */
    public static function queue(stdClass $run): void {
        global $DB;
        $DB->update_record('quiz_psychometrics_runs', (object) [
            'id' => $run->id,
            'status' => self::STATUS_QUEUED,
            'timemodified' => time(),
        ]);
        $task = new \quiz_psychometrics\task\run_irt_analysis();
        $task->set_custom_data(['runid' => (int) $run->id]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Finds or creates the row of a run.
     *
     * @param stdClass $quiz
     * @param run_config $config
     * @return stdClass
     */
    private static function get_run(stdClass $quiz, run_config $config): stdClass {
        global $DB;
        $key = ['quizid' => (int) $quiz->id, 'confighash' => $config->hash()];
        $run = $DB->get_record('quiz_psychometrics_runs', $key);
        if ($run) {
            return $run;
        }
        $lock = self::lock((int) $quiz->id, 10);
        try {
            // Somebody else may have created it while this request waited for the lock.
            $run = $DB->get_record('quiz_psychometrics_runs', $key);
            if (!$run) {
                $id = $DB->insert_record('quiz_psychometrics_runs', (object) ($key + [
                    'groupid' => $config->groupid,
                    'status' => self::STATUS_NEW,
                    'configjson' => $config->to_json(),
                    'timecreated' => time(),
                    'timemodified' => time(),
                ]));
                $run = $DB->get_record('quiz_psychometrics_runs', ['id' => $id], '*', MUST_EXIST);
            }
        } finally {
            $lock?->release();
        }
        return $run;
    }

    /**
     * Lock against two calculations of the same quiz.
     *
     * @param int $quizid
     * @param int $wait Seconds.
     * @return \core\lock\lock|null
     */
    public static function lock(int $quizid, int $wait): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory('quiz_psychometrics')->get_lock('quiz' . $quizid, $wait, HOURSECS) ?: null;
    }

    /**
     * Fingerprint of everything the results depend on.
     *
     * @param stdClass $quiz
     * @param run_config $config
     * @return string
     */
    public static function state_hash(stdClass $quiz, run_config $config): string {
        global $DB;
        $attempts = $DB->get_record_sql(
            "SELECT COUNT(1) AS number, MAX(id) AS lastid, MAX(timemodified) AS lastchange, SUM(sumgrades) AS marks
               FROM {quiz_attempts}
              WHERE quiz = ? AND preview = 0 AND state = 'finished'",
            [$quiz->id]
        );
        $state = [
            self::VERSION,
            (int) $attempts->number,
            (int) $attempts->lastid,
            (int) $attempts->lastchange,
            format_float((float) $attempts->marks, 3, false),
            (int) $quiz->grademethod,
            $DB->get_records_menu('quiz_slots', ['quizid' => $quiz->id], 'slot', 'slot, maxmark'),
        ];
        if ($config->groupid || $config->dif === 'groups') {
            $where = $config->groupid ? 'groupid = ?' : 'groupid IN (SELECT id FROM {groups} WHERE courseid = ?)';
            $value = $config->groupid ?: $quiz->course;
            $state[] = $DB->count_records_select('groups_members', $where, [$value]);
            $state[] = (int) $DB->get_field_select('groups_members', 'MAX(timeadded)', $where, [$value]);
        }
        return hash('sha256', json_encode($state));
    }

    /**
     * Calculates a run and stores the results.
     *
     * @param stdClass $quiz
     * @param stdClass $run
     * @param bool $useworker Hand the calculation to the worker when one is set up.
     * @return stdClass The run after the calculation.
     */
    public static function execute(stdClass $quiz, stdClass $run, bool $useworker): stdClass {
        global $DB;
        $config = run_config::from_json($run->configjson);
        $lock = self::lock((int) $quiz->id, 30);
        if (!$lock) {
            // The other calculation may be for other filters, so this run stays as it is and the page asks again later.
            return $run;
        }
        try {
            $run->status = self::STATUS_RUNNING;
            $run->timemodified = time();
            $DB->update_record('quiz_psychometrics_runs', $run);
            // Taken before reading, so that an attempt that arrives meanwhile makes the results count as outdated.
            $state = self::state_hash($quiz, $config);
            try {
                $normalizer = new data_normalizer($quiz, $config);
                $spool = $normalizer->run();
                [$result, $engine, $problem] = self::calculate($spool, $useworker);
                $result['notes'] = $normalizer->stats + ['worker' => $problem];
                self::store($quiz, $run, $config, $spool, $result, $engine, $state);
            } catch (\Throwable $e) {
                $DB->update_record('quiz_psychometrics_runs', (object) [
                    'id' => $run->id,
                    'status' => self::STATUS_FAILED,
                    'statehash' => $state,
                    'timemodified' => time(),
                ]);
                throw $e;
            }
        } finally {
            $lock->release();
        }
        return $DB->get_record('quiz_psychometrics_runs', ['id' => $run->id], '*', MUST_EXIST);
    }

    /**
     * Calculates with the worker, or in PHP when there is none or it fails.
     *
     * @param spool $spool
     * @param bool $useworker
     * @return array Result, name of the engine, and the error of the worker or null.
     */
    private static function calculate(spool $spool, bool $useworker): array {
        $problem = null;
        if ($useworker && worker_client::is_available() && $spool->items && $spool->count_rows() >= ctt_calculator::MIN_STUDENTS) {
            try {
                return [(new worker_client())->analyse($spool), 'worker', null];
            } catch (worker_exception $e) {
                $problem = $e->errorcode;
                mtrace('quiz_psychometrics: ' . $e->getMessage() . ' ' . $e->debuginfo);
            }
        }
        return [(new ctt_calculator($spool))->run(), 'php', $problem];
    }

    /**
     * Stores the results in place of the old ones.
     *
     * @param stdClass $quiz
     * @param stdClass $run
     * @param run_config $config
     * @param spool $spool
     * @param array $result
     * @param string $engine
     * @param string $state
     */
    private static function store(
        stdClass $quiz,
        stdClass $run,
        run_config $config,
        spool $spool,
        array $result,
        string $engine,
        string $state
    ): void {
        global $DB;
        $summary = $result['summary'];
        $rows = [];
        $levels = [];
        foreach ($result['items'] as $j => $figures) {
            $row = self::item_row((int) $run->id, $j, $spool->items[$j], $figures, $result);
            $levels[] = diagnostic_engine::level(json_decode($row->flagsjson, true));
            $rows[] = $row;
        }
        $irt = $result['irt'] ?? null;
        unset($irt['items']);
        $dif = $result['dif'] ?? null;
        unset($dif['items']);
        $summary = array_merge($summary, diagnostic_engine::totals($summary['alpha'], $levels));
        $summary['tenths'] = cutscore::tenths($spool);

        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('quiz_psychometrics_items', ['runid' => $run->id]);
        $DB->insert_records('quiz_psychometrics_items', $rows);
        $DB->update_record('quiz_psychometrics_runs', (object) [
            'id' => $run->id,
            'statehash' => $state,
            'status' => self::STATUS_DONE,
            'engine' => $engine,
            'attemptcount' => $summary['n'],
            'itemcount' => count($spool->items),
            'alpha' => $summary['alpha'],
            'omega' => $summary['omega'],
            'sem' => $summary['sem'],
            'resultjson' => json_encode(
                ['summary' => $summary, 'irt' => $irt, 'dif' => $dif, 'notes' => $result['notes']],
                JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR
            ),
            'timemodified' => time(),
        ]);
        if ($config->is_official() && $summary['n'] >= self::MIN_HISTORY) {
            drift_tracker::record($quiz, $rows);
        }
        $transaction->allow_commit();
    }

    /**
     * Row of the items table.
     *
     * @param int $runid
     * @param int $order
     * @param item $item
     * @param array $figures
     * @param array $result The whole result, for the model and the group comparison.
     * @return stdClass
     */
    private static function item_row(int $runid, int $order, item $item, array $figures, array $result): stdClass {
        $dif = $result['dif']['items'][$order] ?? [];
        $deltas = array_column($dif, 'delta');
        usort($deltas, fn($a, $b) => abs($b) <=> abs($a));
        $irt = $result['irt']['items'][$order] ?? null;
        // Columns have room for 5 digits before the point, a model without a solution can give more.
        $limit = fn($value) => $value === null ? null : max(-9999, min(9999, (float) $value));
        $thresholds = $irt['b'] ?? [];
        return (object) [
            'runid' => $runid,
            'questionid' => $item->questionid,
            'entryid' => $item->entryid,
            'slot' => $item->slot,
            'sortorder' => $order,
            'responses' => $figures['n'],
            'facility' => $figures['facility'],
            'sd' => $figures['sd'],
            'pbis' => $figures['pbis'],
            'alphadel' => $limit($figures['alphadel']),
            'irta' => $limit($irt['a'] ?? null),
            'irtb' => $thresholds ? $limit(array_sum($thresholds) / count($thresholds)) : null,
            'difstat' => $limit($deltas[0] ?? null),
            'flagsjson' => json_encode(diagnostic_engine::flags($item, $figures, $dif), JSON_THROW_ON_ERROR),
            'detailsjson' => json_encode([
                'item' => get_object_vars($item),
                'omitted' => $figures['omitted'] ?? 0,
                'options' => $figures['options'] ?? [],
                'dif' => $dif,
                'irt' => $irt,
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Stored questions of a run with their names of today.
     *
     * @param int $runid
     * @return stdClass[] With the decoded properties flags and details.
     */
    public static function items(int $runid): array {
        global $DB;
        $rows = $DB->get_records('quiz_psychometrics_items', ['runid' => $runid], 'sortorder');
        foreach ($rows as $row) {
            $row->flags = json_decode($row->flagsjson, true);
            $row->details = json_decode($row->detailsjson, true);
            $row->item = item::from_array($row->details['item']);
            unset($row->flagsjson, $row->detailsjson);
        }
        return $rows;
    }
}
