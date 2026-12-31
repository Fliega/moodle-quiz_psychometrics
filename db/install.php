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

/**
 * Registers the report with the quiz.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs after the tables were created.
 *
 * @return bool
 */
function xmldb_quiz_psychometrics_install() {
    global $DB;
    if (!$DB->record_exists('quiz_reports', ['name' => 'psychometrics'])) {
        // Directly below the statistics of Moodle, which has 8000.
        $DB->insert_record('quiz_reports', (object) [
            'name' => 'psychometrics',
            'displayorder' => 7900,
            'capability' => 'quiz/psychometrics:view',
        ]);
    }
    return true;
}
