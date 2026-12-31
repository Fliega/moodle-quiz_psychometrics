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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../../lib/behat/behat_base.php');

/**
 * Steps that create exams with results.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_quiz_psychometrics extends behat_base {
    /**
     * Creates a quiz with multiple choice questions and finished attempts of invented students. The third question has a wrong key,
     * its right answer is B.
     *
     * @Given /^(?P<students>\d+) students took the exam "(?P<name>[^"]*)" with (?P<questions>\d+) questions in course "(?P<course>[^"]*)"$/
     * @param int $students
     * @param string $name
     * @param int $questions
     * @param string $course Short name.
     */
    public function students_took_the_exam($students, $name, $questions, $course): void {
        global $DB;
        /** @var quiz_psychometrics_generator $generator */
        $generator = testing_util::get_data_generator()->get_plugin_generator('quiz_psychometrics');
        $exam = $generator->create_exam([
            'questions' => (int) $questions,
            'course' => $DB->get_record('course', ['shortname' => $course], '*', MUST_EXIST),
            'quiz' => ['name' => $name],
        ]);
        $generator->fill_exam($exam, ['students' => (int) $students, 'seed' => 3, 'faults' => [3 => 'key']]);
    }

    /**
     * Opens a tab of the report.
     *
     * @When /^I open the psychometrics report of "(?P<name>[^"]*)"$/
     * @param string $name Name of the quiz.
     */
    public function i_open_the_report($name): void {
        global $DB;
        $quiz = $DB->get_record('quiz', ['name' => $name], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, MUST_EXIST);
        $this->execute('behat_general::i_visit', [
            new moodle_url('/mod/quiz/report.php', ['id' => $cm->id, 'mode' => 'psychometrics']),
        ]);
    }
}
