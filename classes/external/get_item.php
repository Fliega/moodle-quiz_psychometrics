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
use core_external\external_single_structure;
use core_external\external_value;
use quiz_psychometrics\local\access;
use quiz_psychometrics\local\runner;
use quiz_psychometrics\output\item_details;

/**
 * Everything about one question, for the dialogue of the report.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_item extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'runid' => new external_value(PARAM_INT, 'Id of the analysis'),
            'itemid' => new external_value(PARAM_INT, 'Id of the question in the analysis'),
        ]);
    }

    /**
     * Returns the content of the dialogue.
     *
     * @param int $runid
     * @param int $itemid
     * @return array
     */
    public static function execute(int $runid, int $itemid): array {
        global $PAGE;
        $params = self::validate_parameters(self::execute_parameters(), ['runid' => $runid, 'itemid' => $itemid]);
        [$run, $quiz, $cm, $context] = access::require_run($params['runid']);
        $row = runner::items((int) $run->id)[$params['itemid']] ?? null;
        if (!$row) {
            throw new \moodle_exception('invalidrecord', 'error', '', 'quiz_psychometrics_items');
        }
        $details = new item_details($run, $quiz, $row, access::sees_everybody($cm, $context), $context);
        $renderer = $PAGE->get_renderer('core');
        return [
            'title' => $details->title(),
            'html' => $renderer->render_from_template('quiz_psychometrics/item_modal', $details->export_for_template($renderer)),
        ];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'title' => new external_value(PARAM_RAW, 'Name of the question, plain text'),
            'html' => new external_value(PARAM_RAW, 'Content of the dialogue'),
        ]);
    }
}
