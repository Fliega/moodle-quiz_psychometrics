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

use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\runner;
use quiz_psychometrics\local\settings;

/**
 * Prepares the results of quizzes that have closed, so that the first visit does not have to wait.
 *
 * Nothing is done when an attempt is submitted. In an exam that would add a write for every student in the busiest minute.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class analyse_closed_quizzes extends \core\task\scheduled_task {
    /** @var int Seconds after closing, so that attempts in their grace period have been handed in. */
    private const DELAY = 10 * MINSECS;

    /** @var int How far back to look when the task has not run for a while. */
    private const LOOK_BACK = WEEKSECS;

    /** @var int Quizzes per run of the task. */
    private const LIMIT = 100;

    #[\Override]
    public function get_name() {
        return get_string('taskclosed', 'quiz_psychometrics');
    }

    #[\Override]
    public function execute() {
        global $DB;
        if (!settings::get('autorun')) {
            return;
        }
        $now = time();
        $quizzes = $DB->get_records_sql(
            "SELECT quiz.*
               FROM {quiz} quiz
              WHERE quiz.timeclose > :from AND quiz.timeclose <= :until
                    AND NOT EXISTS (SELECT 1 FROM {quiz_psychometrics_runs} run
                                     WHERE run.quizid = quiz.id AND run.confighash = :hash
                                           AND run.timemodified > quiz.timeclose AND run.status > 0)
                    AND EXISTS (SELECT 1 FROM {quiz_attempts} quiza
                                 WHERE quiza.quiz = quiz.id AND quiza.preview = 0 AND quiza.state = 'finished')
           ORDER BY quiz.timeclose",
            ['from' => $now - self::LOOK_BACK, 'until' => $now - self::DELAY, 'hash' => run_config::create()->hash()],
            0,
            self::LIMIT
        );
        foreach ($quizzes as $quiz) {
            try {
                $run = runner::ensure($quiz, run_config::create());
                mtrace("Quiz {$quiz->id}: status {$run->status}");
            } catch (\Throwable $e) {
                // One quiz with damaged data must not keep the others waiting.
                mtrace("Quiz {$quiz->id} failed: " . $e->getMessage());
            }
        }
    }
}
