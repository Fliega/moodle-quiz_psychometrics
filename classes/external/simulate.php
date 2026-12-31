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

namespace quiz_psychometrics\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use quiz_psychometrics\local\access;
use quiz_psychometrics\local\data_normalizer;
use quiz_psychometrics\local\regrade_simulator;
use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\runner;

/**
 * Effect of dropping questions or changing their key. Changes nothing.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class simulate extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'runid' => new external_value(PARAM_INT, 'Id of the analysis'),
            'drop' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Question bank entry'),
                'Questions to leave out'
            ),
            'rekey' => new external_multiple_structure(new external_single_structure([
                'entryid' => new external_value(PARAM_INT, 'Question bank entry'),
                'options' => new external_multiple_structure(new external_value(PARAM_INT, 'Number of a right option')),
            ]), 'Questions with another key'),
            'pass' => new external_value(PARAM_FLOAT, 'Percentage needed to pass', VALUE_DEFAULT, null, NULL_ALLOWED),
        ]);
    }

    /**
     * Calculates the effect.
     *
     * @param int $runid
     * @param int[] $drop
     * @param array[] $rekey
     * @param float|null $pass
     * @return array
     */
    public static function execute(int $runid, array $drop, array $rekey, ?float $pass = null): array {
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['runid' => $runid, 'drop' => $drop, 'rekey' => $rekey, 'pass' => $pass]
        );
        [$run, $quiz] = access::require_run($params['runid']);
        $config = run_config::from_json($run->configjson);
        [, $cells] = (new data_normalizer($quiz, $config))->size();
        if ($cells > regrade_simulator::MAX_CELLS) {
            throw new \moodle_exception('simulatortoolarge', 'quiz_psychometrics', '', regrade_simulator::MAX_CELLS);
        }
        // Reading the answers takes a moment, and the person may want to go on in another tab.
        \core\session\manager::write_close();
        \core_php_time_limit::raise(120);
        $config->scenario = regrade_simulator::clean_scenario(
            $params['drop'],
            array_column($params['rekey'], 'options', 'entryid'),
            runner::items((int) $run->id)
        );
        $result = regrade_simulator::simulate($quiz, $config, $params['pass']);
        foreach (['before', 'after'] as $side) {
            $result[$side] = array_map(fn($value) => $value === null ? null : (float) $value, $result[$side]);
        }
        return $result;
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        $side = fn(string $text) => new external_single_structure([
            'n' => new external_value(PARAM_FLOAT, 'Students'),
            'k' => new external_value(PARAM_FLOAT, 'Questions'),
            'alpha' => new external_value(PARAM_FLOAT, 'Reliability', VALUE_REQUIRED, null, NULL_ALLOWED),
            'sem' => new external_value(PARAM_FLOAT, 'Standard error in percentage points', VALUE_REQUIRED, null, NULL_ALLOWED),
            'mean' => new external_value(PARAM_FLOAT, 'Average percentage', VALUE_REQUIRED, null, NULL_ALLOWED),
            'passed' => new external_value(PARAM_FLOAT, 'Students who pass', VALUE_REQUIRED, null, NULL_ALLOWED),
        ], $text);
        return new external_single_structure([
            'before' => $side('Now'),
            'after' => $side('With the changes'),
            'up' => new external_value(PARAM_INT, 'Students with a better result'),
            'down' => new external_value(PARAM_INT, 'Students with a worse result'),
            'same' => new external_value(PARAM_INT, 'Students with the same result'),
            'largest' => new external_value(PARAM_FLOAT, 'Largest change in percentage points'),
        ]);
    }
}
