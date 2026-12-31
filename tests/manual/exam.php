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
 * Creates the exams of docs/TEST_PLAN.md, or measures an analysis. For test sites only.
 *
 * @package    quiz_psychometrics
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

use mod_quiz\quiz_settings;
use quiz_psychometrics\local\ctt_calculator;
use quiz_psychometrics\local\data_normalizer;
use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\runner;
use quiz_psychometrics\local\worker_client;

[$options] = cli_get_params(
    ['students' => 0, 'questions' => 100, 'password' => '', 'measure' => 0, 'worker' => false, 'help' => false],
    ['h' => 'help']
);
if ($options['help']) {
    cli_writeln('php mod/quiz/report/psychometrics/tests/manual/exam.php');
    cli_writeln('    --password=...                        a course with two exams of 180 and 420 students and two teachers');
    cli_writeln('    --students=5000 --questions=300       one large exam');
    cli_writeln('    --measure=<course module> [--worker]  time and memory of one analysis');
    exit(0);
}
if (!debugging('', DEBUG_DEVELOPER)) {
    cli_error('This script creates invented people. It runs only on sites with developer debugging.');
}
raise_memory_limit(MEMORY_UNLIMITED);
\core\session\manager::set_user(get_admin());

if ($options['measure']) {
    $cm = get_coursemodule_from_id('quiz', (int) $options['measure'], 0, false, MUST_EXIST);
    $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
    $measure = function (string $name, callable $work) use ($DB) {
        $memory = memory_get_usage();
        // Not available in PHP 8.1. The figure is then the highest one since the start.
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $queries = $DB->perf_get_queries();
        $start = microtime(true);
        $result = $work();
        cli_writeln(sprintf(
            '%-12s %6.1f s %6.1f MB %6d queries',
            $name,
            microtime(true) - $start,
            (memory_get_peak_usage() - $memory) / 1048576,
            $DB->perf_get_queries() - $queries
        ));
        return $result;
    };
    $spool = $measure('Read', fn() => (new data_normalizer($quiz, run_config::create()))->run());
    $result = $measure('Calculate', fn() => $options['worker']
        ? (new worker_client())->analyse($spool) : (new ctt_calculator($spool))->run());
    cli_writeln("Students: {$result['summary']['n']}, alpha: " . round($result['summary']['alpha'], 4));
    exit(0);
}

// The generators of Moodle need the packages for PHPUnit.
foreach ([$CFG->dirroot . '/vendor/autoload.php', dirname($CFG->dirroot) . '/vendor/autoload.php'] as $file) {
    if (file_exists($file)) {
        require_once($file);
    }
}
require_once($CFG->libdir . '/testing/generator/lib.php');
$CFG->noemailever = true;
$generator = new testing_data_generator();
$exams = $generator->get_plugin_generator('quiz_psychometrics');
$texts = json_decode(file_get_contents(__DIR__ . '/questions.json'), true, 4, JSON_THROW_ON_ERROR);

// Gives the invented questions a real text. The first option is the right one.
$dress = function (stdClass $exam) use ($DB, $texts): void {
    foreach ($exam->questions as $number => $question) {
        $text = $texts[($number - 1) % count($texts)];
        $round = $number > count($texts) ? ' (' . ceil($number / count($texts)) . ')' : '';
        $DB->update_record('question', (object) [
            'id' => $question->id,
            'name' => $text[0] . $round,
            'questiontext' => '<p>' . $text[1] . '</p>',
        ]);
        foreach (array_values($DB->get_records('question_answers', ['question' => $question->id], 'id')) as $index => $answer) {
            $answer->answer = '<p>' . $text[$index + 2] . '</p>';
            $DB->update_record('question_answers', $answer);
        }
        question_bank::notify_question_edited($question->id);
    }
};

if ($options['students']) {
    $name = "Exam {$options['students']} x {$options['questions']}";
    $course = $generator->create_course(['fullname' => $name, 'shortname' => $name . ' ' . time()]);
    $exam = $exams->create_exam(['questions' => (int) $options['questions'], 'course' => $course, 'quiz' => ['name' => $name]]);
    $dress($exam);
    $exams->fill_exam($exam, [
        'students' => (int) $options['students'],
        'seed' => 8,
        'faults' => [7 => 'key', 20 => 'noise'],
    ]);
    cli_writeln("$name: course module {$exam->cm->id}");
    exit(0);
}
if ($options['password'] === '') {
    cli_error('Give the two teachers a password, for example --password=...');
}

$course = $generator->create_course(['fullname' => 'Anatomy & Physiology I', 'shortname' => 'Anatomy ' . time()]);
$groups = array_map(
    fn($name) => $generator->create_group(['courseid' => $course->id, 'name' => $name]),
    ['Group A & B', 'Evening class']
);
$summer = $exams->create_exam([
    'questions' => 24,
    'multiple' => 2,
    'course' => $course,
    'quiz' => ['name' => 'Final exam, summer', 'timeclose' => time() - 200 * DAYSECS],
]);
$dress($summer);
$exams->fill_exam($summer, ['students' => 180, 'seed' => 3]);
runner::ensure($summer->quiz, run_config::create());
$DB->set_field('quiz_psychometrics_history', 'timerecorded', time() - 200 * DAYSECS, ['quizid' => $summer->quiz->id]);

// The second exam uses the same questions, so that they can be compared.
$winter = $exams->create_exam(['questions' => 0, 'course' => $course, 'quiz' => ['name' => 'Final exam, winter']]);
foreach ($summer->questions as $question) {
    quiz_add_quiz_question($question->id, $winter->quiz);
}
quiz_settings::create($winter->quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
$winter->quiz = $DB->get_record('quiz', ['id' => $winter->quiz->id], '*', MUST_EXIST);
$winter->questions = $summer->questions;
$students = $exams->fill_exam($winter, [
    'students' => 420,
    'seed' => 3,
    'faults' => [5 => 'key', 9 => 'known', 14 => 'noise'],
    'harder' => 17,
    'rapid' => 6,
]);
foreach ($students as $index => $userid) {
    groups_add_member($groups[$index % 2]->id, $userid);
}
quiz_settings::create($winter->quiz->id)->get_grade_calculator()->recompute_all_final_grades();
quiz_update_grades($winter->quiz);

$short = $exams->create_exam(['questions' => 6, 'course' => $course, 'quiz' => ['name' => 'Short test']]);
$dress($short);
$exams->fill_exam($short, ['userids' => array_slice($students, 0, 7)]);
$exams->create_exam(['questions' => 3, 'course' => $course, 'quiz' => ['name' => 'Not started yet']]);

foreach (['teacher1' => ['Tara', 'editingteacher'], 'tutor1' => ['Theo', 'teacher']] as $username => [$firstname, $role]) {
    $user = $DB->get_record('user', ['username' => $username]) ?: $generator->create_user([
        'username' => $username,
        'password' => $options['password'],
        'firstname' => $firstname,
        'lastname' => 'Example',
    ]);
    $generator->enrol_user($user->id, $course->id, $role);
}
cli_writeln("{$course->shortname}: summer {$summer->cm->id}, winter {$winter->cm->id}, short {$short->cm->id}");
