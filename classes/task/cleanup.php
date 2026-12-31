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

namespace quiz_psychometrics\task;

use quiz_psychometrics\local\settings;

/**
 * Removes old results and everything that belongs to deleted quizzes.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup extends \core\task\scheduled_task {
    #[\Override]
    public function get_name() {
        return get_string('taskcleanup', 'quiz_psychometrics');
    }

    #[\Override]
    public function execute() {
        global $DB;
        foreach (['runs', 'actions', 'ratings'] as $table) {
            $DB->delete_records_select("quiz_psychometrics_$table", 'quizid NOT IN (SELECT id FROM {quiz})');
        }
        // The history of a question outlives the quiz it came from, but not the question.
        $DB->delete_records_select('quiz_psychometrics_history', 'entryid NOT IN (SELECT id FROM {question_bank_entries})');
        $days = (int) settings::get('keepruns');
        if ($days > 0) {
            $DB->delete_records_select('quiz_psychometrics_runs', 'timemodified < ?', [time() - $days * DAYSECS]);
        }
        $DB->delete_records_select('quiz_psychometrics_items', 'runid NOT IN (SELECT id FROM {quiz_psychometrics_runs})');
    }
}
