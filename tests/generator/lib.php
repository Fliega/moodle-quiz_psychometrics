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

use mod_quiz\quiz_attempt;
use mod_quiz\quiz_settings;

/**
 * Creates exams with students, questions and finished attempts.
 *
 * Two ways lead to attempts. take_exam() goes through the question engine like a real student and is slow. fill_exam() writes the
 * same rows directly, so that exams with thousands of students can be made for load tests.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_psychometrics_generator extends component_generator_base {
    /**
     * Creates a course with a quiz of multiple choice questions with four options, the first of them right.
     *
     * @param array $settings Keys questions (20), pool (0, or size of the pool for random questions), multiple (questions with two
     *      right options and partial marks), course, quiz (settings of the quiz).
     * @return stdClass With the properties course, quiz, cm, context and questions (by slot, or the whole pool).
     */
    public function create_exam(array $settings = []): stdClass {
        global $DB;
        $settings += ['questions' => 20, 'pool' => 0, 'multiple' => 0, 'course' => null, 'quiz' => []];
        $exam = new stdClass();
        $exam->course = $settings['course'] ?? $this->datagenerator->create_course();
        $exam->quiz = $this->datagenerator->create_module('quiz', $settings['quiz'] + [
            'course' => $exam->course->id,
            'grade' => 100,
            'sumgrades' => $settings['questions'],
            'preferredbehaviour' => 'deferredfeedback',
            'questionsperpage' => 5,
        ]);
        $exam->cm = get_coursemodule_from_instance('quiz', $exam->quiz->id, $exam->course->id, false, MUST_EXIST);
        $exam->context = context_module::instance($exam->cm->id);
        $category = $this->questions()->create_question_category(['contextid' => $exam->context->id, 'name' => 'Exam']);
        $exam->questions = [];
        for ($i = 1; $i <= ($settings['pool'] ?: $settings['questions']); $i++) {
            $exam->questions[$i] = $this->create_choice((int) $category->id, $i, $i <= $settings['multiple']);
        }
        if ($settings['pool']) {
            $structure = quiz_settings::create($exam->quiz->id)->get_structure();
            $structure->add_random_questions(1, $settings['questions'], ['filter' => ['category' => [
                'jointype' => \core_question\local\bank\condition::JOINTYPE_DEFAULT,
                'values' => [$category->id],
                'filteroptions' => ['includesubcategories' => false],
            ]]]);
        } else {
            foreach ($exam->questions as $question) {
                quiz_add_quiz_question($question->id, $exam->quiz);
            }
        }
        quiz_settings::create($exam->quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        $exam->quiz = $DB->get_record('quiz', ['id' => $exam->quiz->id], '*', MUST_EXIST);
        return $exam;
    }

    /**
     * Generator of the question bank.
     *
     * @return core_question_generator
     */
    private function questions(): core_question_generator {
        return $this->datagenerator->get_plugin_generator('core_question');
    }

    /**
     * Creates a multiple choice question.
     *
     * @param int $categoryid
     * @param int $number
     * @param bool $multiple Two right options with half of the marks each.
     * @return stdClass
     */
    private function create_choice(int $categoryid, int $number, bool $multiple): stdClass {
        $question = $this->questions()->create_question('multichoice', $multiple ? 'two_of_four' : 'one_of_four', [
            'category' => $categoryid,
            'name' => 'Question ' . $number,
        ]);
        return question_bank::load_question_data($question->id);
    }

    /**
     * Lets a student take the exam through the question engine.
     *
     * @param stdClass $exam Result of create_exam().
     * @param int $userid
     * @param array $answers Texts of the chosen options by slot, several with a semicolon between them, null for an empty answer.
     * @param int|null $seconds Time between start and end.
     * @return int Id of the attempt.
     */
    public function take_exam(stdClass $exam, int $userid, array $answers, ?int $seconds = null): int {
        global $DB, $USER;
        // Attempts that are started by a teacher are previews, so the student has to be logged in.
        $teacher = $USER;
        \core\session\manager::set_user($DB->get_record('user', ['id' => $userid], '*', MUST_EXIST));
        $quizgenerator = $this->datagenerator->get_plugin_generator('mod_quiz');
        $attempt = $quizgenerator->create_attempt($exam->quiz->id, $userid);
        $responses = array_filter($answers, fn($answer) => $answer !== null);
        $quizgenerator->submit_responses($attempt->id, $responses, false, true);
        \core\session\manager::set_user($teacher);
        if ($seconds !== null) {
            // The engine stamps everything with the current second, so the start moves back.
            $DB->set_field('quiz_attempts', 'timestart', time() - $seconds, ['id' => $attempt->id]);
        }
        return (int) $attempt->id;
    }

    /**
     * Fills an exam with finished attempts of invented students.
     *
     * Every student has an ability, every question a difficulty and a discrimination. The chance of a right answer follows from
     * them, so that the statistics have something to find.
     *
     * @param stdClass $exam Result of create_exam().
     * @param array $settings Keys students (100), seed, faults (kind by number of the question: 'key' for a wrong key, 'known' for
     *      a question nearly everybody solves, 'noise' for guessing), harder (number of a question that is harder for users with an
     *      odd position), rapid (number of students who click through), userids (instead of new users), empty (share of empty
     *      answers).
     * @return int[] Ids of the users.
     */
    public function fill_exam(stdClass $exam, array $settings = []): array {
        global $DB;
        $settings += ['students' => 100, 'seed' => 1, 'faults' => [], 'harder' => 0, 'rapid' => 0,
            'userids' => null, 'empty' => 0.02];
        mt_srand($settings['seed']);
        $userids = $settings['userids'] ?? $this->create_students($exam, $settings['students']);
        $parameters = [];
        foreach (array_keys($exam->questions) as $number) {
            $parameters[$number] = [0.8 + mt_rand(0, 100) / 100, -1.5 + mt_rand(0, 300) / 100];
        }
        $slots = $DB->count_records('quiz_slots', ['quizid' => $exam->quiz->id]);
        $drawn = $slots < count($exam->questions);
        foreach (array_chunk($userids, 100, true) as $chunk) {
            $papers = [];
            foreach ($chunk as $position => $userid) {
                $ability = $this->normal();
                $numbers = array_keys($exam->questions);
                if ($drawn) {
                    // The seeded generator decides here too, shuffle() would do as well but reads less clearly.
                    usort($numbers, fn() => mt_rand(0, 1) ? 1 : -1);
                    $numbers = array_slice($numbers, 0, $slots);
                }
                $paper = ['userid' => $userid, 'rapid' => $position < $settings['rapid'], 'answers' => []];
                foreach ($numbers as $index => $number) {
                    [$slope, $location] = $parameters[$number];
                    if ($number === $settings['harder'] && $position % 2) {
                        $location += 1.6;
                    }
                    $chance = 1 / (1 + exp(-$slope * ($ability - $location)));
                    $chance = ['known' => 0.97, 'noise' => 0.25][$settings['faults'][$number] ?? ''] ?? $chance;
                    $chance = $paper['rapid'] ? 0.25 : $chance;
                    $right = mt_rand() / mt_getrandmax() < $chance;
                    $paper['answers'][$index + 1] = [
                        'number' => $number,
                        'right' => $right,
                        'wrongkey' => ($settings['faults'][$number] ?? '') === 'key',
                        'empty' => mt_rand() / mt_getrandmax() < $settings['empty'],
                        'other' => mt_rand(1, 3),
                    ];
                }
                $papers[] = $paper;
            }
            $this->store($exam, $papers);
        }
        return $userids;
    }

    /**
     * Random number with mean 0 and standard deviation 1.
     *
     * @return float
     */
    private function normal(): float {
        return sqrt(-2 * log((mt_rand() + 1) / (mt_getrandmax() + 1))) * cos(2 * M_PI * mt_rand() / mt_getrandmax());
    }

    /**
     * Creates enrolled users without the slow parts of the normal way.
     *
     * @param stdClass $exam
     * @param int $number
     * @return int[]
     */
    private function create_students(stdClass $exam, int $number): array {
        global $CFG, $DB;
        $prefix = 'psym' . $exam->quiz->id . 'x';
        $users = [];
        for ($i = 1; $i <= $number; $i++) {
            $users[] = [
                'username' => $prefix . $i, 'firstname' => 'Student', 'lastname' => 'No ' . $i,
                'email' => $prefix . $i . '@example.com',
                'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id, 'auth' => 'manual', 'password' => 'not cached',
                'timecreated' => time(), 'timemodified' => time(), 'lang' => $i % 2 ? 'en' : 'de',
            ];
        }
        $DB->insert_records('user', $users);
        $userids = array_map('intval', array_values($DB->get_records_select_menu(
            'user',
            $DB->sql_like('username', '?'),
            [$prefix . '%'],
            'id',
            'id, id AS same'
        )));
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $enrolid = $DB->get_field('enrol', 'id', ['courseid' => $exam->course->id, 'enrol' => 'manual'], MUST_EXIST);
        $contextid = context_course::instance($exam->course->id)->id;
        $now = time();
        $DB->insert_records('user_enrolments', array_map(fn($id) => [
            'status' => 0, 'enrolid' => $enrolid, 'userid' => $id, 'timestart' => 0, 'timeend' => 0,
            'timecreated' => $now, 'timemodified' => $now,
        ], $userids));
        $DB->insert_records('role_assignments', array_map(fn($id) => [
            'roleid' => $roleid, 'contextid' => $contextid, 'userid' => $id, 'timemodified' => $now,
        ], $userids));
        return $userids;
    }

    /**
     * Writes papers with the same rows as the question engine.
     *
     * @param stdClass $exam
     * @param array[] $papers
     */
    private function store(stdClass $exam, array $papers): void {
        global $DB;
        $marks = $DB->get_records_menu('quiz_slots', ['quizid' => $exam->quiz->id], 'slot', 'slot, maxmark');
        $layout = implode(',', array_keys($marks)) . ',0';
        $usages = $this->insert_all('question_usages', array_fill(0, count($papers), [
            'contextid' => $exam->context->id, 'component' => 'mod_quiz', 'preferredbehaviour' => 'deferredfeedback',
        ]));
        $now = time();
        $attempts = $questions = [];
        foreach ($papers as $p => $paper) {
            $start = $now - ($paper['rapid'] ? count($marks) : 60 * count($marks));
            $sum = 0.0;
            foreach ($paper['answers'] as $slot => $answer) {
                $data = $exam->questions[$answer['number']];
                $options = array_values($data->options->answers);
                [$chosen, $fraction] = $this->choose($data, $options, $answer);
                $sum += $fraction * $marks[$slot];
                $questions[] = [
                    'row' => [
                        'questionusageid' => $usages[$p], 'slot' => $slot, 'behaviour' => 'deferredfeedback',
                        'questionid' => $data->id, 'variant' => 1, 'maxmark' => $marks[$slot],
                        'minfraction' => 0, 'maxfraction' => 1,
                        'flagged' => 0, 'questionsummary' => $data->name, 'rightanswer' => 'One', 'responsesummary' => '',
                        'timemodified' => $now,
                    ],
                    'order' => implode(',', array_column($options, 'id')),
                    'single' => (bool) $data->options->single,
                    'chosen' => $chosen,
                    'fraction' => $fraction,
                    'userid' => $paper['userid'],
                    'start' => $start,
                    'saved' => (int) ($start + ($now - $start) * ceil($slot / 5) * 5 / max(5, count($marks))),
                ];
            }
            $attempts[] = [
                'quiz' => $exam->quiz->id, 'userid' => $paper['userid'], 'attempt' => 1, 'uniqueid' => $usages[$p],
                'layout' => $layout, 'currentpage' => 0, 'preview' => 0, 'state' => quiz_attempt::FINISHED,
                'timestart' => $start, 'timefinish' => $now, 'timemodified' => $now, 'timemodifiedoffline' => 0,
                'sumgrades' => $sum,
            ];
        }
        $DB->insert_records('quiz_attempts', $attempts);
        foreach (array_chunk($questions, 5000) as $chunk) {
            $this->store_steps($chunk);
        }
    }

    /**
     * Decides which options were chosen, and what they are worth.
     *
     * @param stdClass $data
     * @param stdClass[] $options
     * @param array $answer
     * @return array Positions, and share of the marks.
     */
    private function choose(stdClass $data, array $options, array $answer): array {
        if ($answer['empty']) {
            return [[], 0.0];
        }
        $right = array_keys(array_filter($options, fn($option) => $option->fraction > 0));
        $wrong = array_values(array_diff(array_keys($options), $right));
        if (!$data->options->single) {
            $chosen = $answer['right'] ? $right : [$right[$answer['other'] % 2], $wrong[0]];
        } else if ($answer['wrongkey']) {
            // Whoever knows the answer picks the first wrong option, because the key is on the wrong one.
            $chosen = $answer['right'] ? [$wrong[0]] : [[$right[0], $wrong[1], $wrong[2]][$answer['other'] - 1]];
        } else {
            $chosen = $answer['right'] ? $right : [$wrong[$answer['other'] - 1]];
        }
        $fraction = array_sum(array_map(fn($position) => (float) $options[$position]->fraction, $chosen));
        return [$chosen, max(0.0, min(1.0, $fraction))];
    }

    /**
     * Writes question attempts with three steps each: started, answered, graded.
     *
     * @param array[] $questions
     */
    private function store_steps(array $questions): void {
        global $DB;
        $ids = $this->insert_all('question_attempts', array_column($questions, 'row'));
        $steps = [];
        foreach ($questions as $q => $question) {
            $right = $question['fraction'] > 0.999 ? 'gradedright' : ($question['fraction'] > 0 ? 'gradedpartial' : 'gradedwrong');
            $steps[] = [$ids[$q], 0, 'todo', null, $question['start'], $question['userid']];
            $steps[] = [$ids[$q], 1, $question['chosen'] ? 'complete' : 'todo', null, $question['saved'], $question['userid']];
            $state = $question['chosen'] ? $right : 'gaveup';
            $steps[] = [$ids[$q], 2, $state, $question['fraction'], $question['saved'], $question['userid']];
        }
        $names = ['questionattemptid', 'sequencenumber', 'state', 'fraction', 'timecreated', 'userid'];
        $stepids = $this->insert_all('question_attempt_steps', array_map(fn($step) => array_combine($names, $step), $steps));
        $data = [];
        foreach ($questions as $q => $question) {
            $data[] = ['attemptstepid' => $stepids[3 * $q], 'name' => '_order', 'value' => $question['order']];
            foreach ($question['chosen'] as $position) {
                $data[] = [
                    'attemptstepid' => $stepids[3 * $q + 1],
                    'name' => $question['single'] ? 'answer' : 'choice' . $position,
                    'value' => $question['single'] ? $position : 1,
                ];
            }
            $data[] = ['attemptstepid' => $stepids[3 * $q + 2], 'name' => '-finish', 'value' => 1];
        }
        $DB->insert_records('question_attempt_step_data', $data);
    }

    /**
     * Inserts rows and returns their ids. Nobody else may write to the table meanwhile.
     *
     * @param string $table
     * @param array[] $rows
     * @return int[] In the order of the rows.
     */
    private function insert_all(string $table, array $rows): array {
        global $DB;
        $last = (int) $DB->get_field_sql('SELECT MAX(id) FROM {' . $table . '}');
        $DB->insert_records($table, $rows);
        $ids = $DB->get_fieldset_select($table, 'id', 'id > ? ORDER BY id', [$last]);
        return array_map('intval', $ids);
    }
}
