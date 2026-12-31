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

use quiz_psychometrics\local\runner;

/**
 * Calculates a run that is too large for a page, or needs the worker.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_irt_analysis extends \core\task\adhoc_task {
    #[\Override]
    public function get_name() {
        return get_string('taskanalysis', 'quiz_psychometrics');
    }

    #[\Override]
    public function execute() {
        global $DB;
        $run = $DB->get_record('quiz_psychometrics_runs', ['id' => $this->get_custom_data()->runid ?? 0]);
        $quiz = $run ? $DB->get_record('quiz', ['id' => $run->quizid]) : false;
        if (!$quiz) {
            return;
        }
        \core_php_time_limit::raise(HOURSECS);
        raise_memory_limit(MEMORY_EXTRA);
        $before = $run->timemodified;
        $run = runner::execute($quiz, $run, true);
        if ((int) $run->status === runner::STATUS_QUEUED && $run->timemodified == $before) {
            // Another analysis of the same quiz holds the lock. Trying again is left to Moodle.
            throw new \moodle_exception('taskbusy', 'quiz_psychometrics');
        }
        mtrace("Quiz {$quiz->id}: {$run->attemptcount} attempts, {$run->itemcount} questions, engine {$run->engine}");
    }
}
