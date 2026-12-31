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

namespace quiz_psychometrics;

use quiz_psychometrics\local\access;
use quiz_psychometrics\local\cutscore;
use quiz_psychometrics\local\data_normalizer;
use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\runner;

/**
 * Figures of small exams that were worked out by hand, from real attempts to what the teacher reads.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_psychometrics\local\ctt_calculator
 * @covers     \quiz_psychometrics\local\cutscore
 * @covers     \quiz_psychometrics\local\data_normalizer
 * @covers     \quiz_psychometrics\local\runner
 * @covers     \quiz_psychometrics\local\access
 * @covers     \quiz_psychometrics\output\page
 * @covers     \quiz_psychometrics\output\cutscore_tab
 */
final class figures_test extends \advanced_testcase {
    /** @var string[] Right (1) and wrong (0) answers of ten students to three questions. */
    private const PAPERS = ['111', '111', '110', '110', '101', '100', '100', '010', '000', '000'];

    /** @var \quiz_psychometrics_generator Generator of the plugin. */
    private \quiz_psychometrics_generator $generator;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('quiz_psychometrics');
    }

    /**
     * Ten students take an exam with three questions, through the question engine.
     *
     * @param array $settings Settings of the quiz.
     * @return array Exam, and the attempts by number of the student.
     */
    private function take_small_exam(array $settings = []): array {
        $exam = $this->generator->create_exam(['questions' => 3, 'quiz' => $settings]);
        $attempts = [];
        foreach (self::PAPERS as $paper) {
            $user = $this->getDataGenerator()->create_and_enrol($exam->course);
            $answers = array_map(fn($right) => $right ? 'One' : 'Two', str_split($paper));
            $attempts[] = $this->generator->take_exam($exam, (int) $user->id, array_combine([1, 2, 3], $answers), 600);
        }
        return [$exam, $attempts];
    }

    /**
     * Results of an exam.
     *
     * @param \stdClass $exam
     * @param int $groupid
     * @return array Run, summary, and questions by slot.
     */
    private function results(\stdClass $exam, int $groupid = 0): array {
        $run = runner::ensure($exam->quiz, run_config::create($groupid));
        $items = array_column(runner::items((int) $run->id), null, 'slot');
        return [$run, json_decode($run->resultjson, true)['summary'], $items];
    }

    /**
     * Text of a page of the report.
     *
     * @param \stdClass $exam
     * @param string $tab
     * @param array $parameters
     * @return string
     */
    private function page(\stdClass $exam, string $tab = 'questions', array $parameters = []): string {
        global $PAGE;
        $_GET = ['tab' => $tab] + $parameters;
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/quiz/report.php');
        $cm = get_fast_modinfo($exam->course)->get_cm($exam->cm->id);
        $PAGE->set_cm($cm);
        $renderer = $PAGE->get_renderer('core');
        $page = new output\page($exam->quiz, $cm, $exam->context, 0, run_config::create());
        $html = $renderer->render_from_template('quiz_psychometrics/dashboard', $page->export_for_template($renderer));
        $_GET = [];
        return trim(preg_replace('~\s+~', ' ', html_entity_decode(strip_tags($html))));
    }

    /**
     * Reliability, error of measurement, difficulty and discrimination as on paper.
     *
     * The totals are 3, 3, 2, 2, 2, 1, 1, 1, 0, 0. Their variance is 10.5 / 9, and the variances of the questions are
     * 2.1 / 9, 2.5 / 9 and 2.1 / 9. That gives alpha = 1.5 * (1 - 6.7 / 10.5) = 19 / 35.
     */
    public function test_worked_example(): void {
        [$exam] = $this->take_small_exam();
        [$run, $summary, $items] = $this->results($exam);
        $this->assertEquals(10, $run->attemptcount);
        $this->assertEqualsWithDelta(19 / 35, $summary['alpha'], 0.0001);
        $this->assertEqualsWithDelta(50, $summary['mean'], 0.0001);
        $sd = 100 / 3 * sqrt(10.5 / 9);
        $this->assertEqualsWithDelta($sd, $summary['sd'], 0.0001);
        $this->assertEqualsWithDelta($sd * sqrt(16 / 35), $summary['sem'], 0.0001);

        $this->assertEqualsWithDelta(0.7, (float) $items[1]->facility, 0.0001);
        $this->assertEqualsWithDelta(0.5, (float) $items[2]->facility, 0.0001);
        $this->assertEqualsWithDelta(0.3, (float) $items[3]->facility, 0.0001);
        // The third question against the total of the other two: 1.4 / sqrt(2.1 * 5.6).
        $this->assertEqualsWithDelta(1 / sqrt(6), (float) $items[3]->pbis, 0.0001);
        // Without the third question: 2 * (1 - 4.6 / 5.6).
        $this->assertEqualsWithDelta(5 / 14, (float) $items[3]->alphadel, 0.0001);
    }

    /**
     * A question that counts three times as much changes the results of the students, but not how many solved it.
     */
    public function test_weights(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 2]);
        $DB->set_field('quiz_slots', 'maxmark', 3, ['quizid' => $exam->quiz->id, 'slot' => 2]);
        \mod_quiz\quiz_settings::create($exam->quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        foreach (range(1, 10) as $number) {
            $user = $this->getDataGenerator()->create_and_enrol($exam->course);
            // Five students solve only the first question, three only the second one, and two both.
            $answers = [1 => $number <= 5 || $number > 8 ? 'One' : 'Two', 2 => $number > 5 ? 'One' : 'Two'];
            $this->generator->take_exam($exam, (int) $user->id, $answers);
        }
        [, $summary, $items] = $this->results($exam);
        $this->assertEqualsWithDelta((5 * 25 + 3 * 75 + 2 * 100) / 10, $summary['mean'], 0.0001);
        $this->assertEqualsWithDelta(0.7, (float) $items[1]->facility, 0.0001);
        $this->assertEqualsWithDelta(0.5, (float) $items[2]->facility, 0.0001);
    }

    /**
     * A pass mark with a decimal is compared with the exact results. Two of three questions are 66.67 percent.
     */
    public function test_pass_mark_with_decimals(): void {
        [$exam] = $this->take_small_exam();
        [$run] = $this->results($exam);
        $result = json_decode($run->resultjson, true);
        foreach (['33.3' => 8, '33.4' => 5, '66.6' => 5, '66.7' => 2, '100' => 2, '0' => 10] as $cut => $passed) {
            $this->assertSame($passed, cutscore::evaluate($result, (float) $cut)['passed'], "Pass mark $cut");
        }
        $this->assertStringContainsString('50.0%', $this->page($exam, 'cutscore', ['cut' => '66.6']));
    }

    /**
     * Results that an earlier release stored without the finer counts are calculated again.
     */
    public function test_results_of_an_earlier_release(): void {
        global $DB;
        [$exam] = $this->take_small_exam();
        [$run, $summary] = $this->results($exam);
        unset($summary['tenths']);
        $DB->update_record('quiz_psychometrics_runs', (object) [
            'id' => $run->id,
            'resultjson' => json_encode(['summary' => $summary, 'notes' => []]),
            'statehash' => hash('sha256', 'of an earlier release'),
        ]);
        [, $summary] = $this->results($exam);
        $this->assertSame(10, array_sum($summary['tenths']));
    }

    /**
     * A mark that a teacher corrects by hand is in the figures the next time somebody looks.
     */
    public function test_mark_corrected_by_hand(): void {
        global $DB;
        [$exam, $attempts] = $this->take_small_exam();
        $this->results($exam);
        $attempt = $DB->get_record('quiz_attempts', ['id' => $attempts[9]]);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->uniqueid);
        $usage->manual_grade(3, 'The wording was misleading.', 1, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($usage);
        \mod_quiz\quiz_settings::create($exam->quiz->id)->get_grade_calculator()->recompute_all_attempt_sumgrades();
        [, , $items] = $this->results($exam);
        $this->assertEqualsWithDelta(0.4, (float) $items[3]->facility, 0.0001);
    }

    /**
     * Previews, attempts in progress and deleted attempts are in no figure.
     */
    public function test_attempts_that_do_not_count(): void {
        global $DB;
        [$exam, $attempts] = $this->take_small_exam();
        $user = $this->getDataGenerator()->create_and_enrol($exam->course);
        $extra = $this->generator->take_exam($exam, (int) $user->id, [1 => 'Two', 2 => 'Two', 3 => 'Two']);
        [, $summary] = $this->results($exam);
        $this->assertSame(11, $summary['n']);
        foreach ([['preview' => 1], ['preview' => 0, 'state' => 'inprogress']] as $values) {
            $DB->update_record('quiz_attempts', (object) (['id' => $extra] + $values));
            [, $summary] = $this->results($exam);
            $this->assertSame(10, $summary['n']);
            $this->assertEqualsWithDelta(19 / 35, $summary['alpha'], 0.0001);
        }
        quiz_delete_attempt($attempts[0], $exam->quiz);
        [, $summary, $items] = $this->results($exam);
        $this->assertSame(9, $summary['n']);
        $this->assertSame([], $items);
    }

    /**
     * An empty report says what is missing: nobody has taken the quiz, too few have, or no question has marks.
     */
    public function test_reason_of_an_empty_report(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 2]);
        $this->assertStringContainsString('Found: 0.', $this->page($exam));
        foreach (range(1, 10) as $number) {
            $user = $this->getDataGenerator()->create_and_enrol($exam->course);
            $this->generator->take_exam($exam, (int) $user->id, [1 => 'One', 2 => 'Two']);
            if ($number === 4) {
                $this->assertStringContainsString('Found: 4.', $this->page($exam));
            }
        }
        // A survey: the questions are there, but they count nothing.
        $DB->set_field('quiz_slots', 'maxmark', 0, ['quizid' => $exam->quiz->id]);
        $DB->set_field('question_attempts', 'maxmark', 0);
        $text = $this->page($exam);
        $this->assertStringContainsString(get_string('statusnomarks', 'quiz_psychometrics'), $text);
        $this->assertStringNotContainsString('Found:', $text);
    }

    /**
     * A question without marks beside others is left out, and the rest stays right.
     */
    public function test_question_without_marks(): void {
        global $DB;
        [$exam] = $this->take_small_exam();
        $DB->set_field('quiz_slots', 'maxmark', 0, ['quizid' => $exam->quiz->id, 'slot' => 3]);
        $DB->set_field('question_attempts', 'maxmark', 0, ['slot' => 3]);
        [, $summary, $items] = $this->results($exam);
        $this->assertSame([1, 2], array_keys($items));
        $this->assertEqualsWithDelta(5 / 14, $summary['alpha'], 0.0001);
        $this->assertEqualsWithDelta(60, $summary['mean'], 0.0001);
    }

    /**
     * Options keep their whole text when it holds a comparison, and lose only real tags.
     */
    public function test_options_with_comparisons(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 1]);
        $texts = [
            ['Reject, because p<0.05 and n>30', FORMAT_HTML, 'Reject, because p<0.05 and n>30'],
            ['<p>Accept, <b>p</b> &lt; 0.05</p>', FORMAT_HTML, 'Accept, p < 0.05'],
            ['Use <br> for a new line', FORMAT_PLAIN, 'Use <br> for a new line'],
            ['Salt &amp; pepper<!-- hidden -->', FORMAT_HTML, 'Salt & pepper'],
        ];
        $answers = $DB->get_records('question_answers', ['question' => $exam->questions[1]->id], 'id');
        foreach (array_values($answers) as $number => $answer) {
            [$answer->answer, $answer->answerformat] = $texts[$number];
            $DB->update_record('question_answers', $answer);
        }
        \question_bank::notify_question_edited($exam->questions[1]->id);
        $user = $this->getDataGenerator()->create_and_enrol($exam->course);
        $this->generator->take_exam($exam, (int) $user->id, []);
        $spool = (new data_normalizer($exam->quiz, run_config::create()))->run();
        $this->assertSame(array_column($texts, 2), array_column($spool->items[0]->options, 'label'));
    }

    /**
     * Names with a comparison are complete, markup is not part of a name.
     */
    public function test_names_with_comparisons(): void {
        $context = \context_system::instance();
        $this->assertSame('Reject if p<0.05', output\format::text('Reject if p<0.05', $context));
        $this->assertSame('Ann & "p<0.05"', output\format::text('<b>Ann</b> & "p<0.05"', $context));
        $this->assertSame('Is a < b, or a > b?', output\format::text('Is a < b, or a > b?'));
    }

    /**
     * A group that only exists for messages opens nothing, neither for a tutor nor in the comparison of groups.
     */
    public function test_group_for_messages(): void {
        $exam = $this->generator->create_exam(['questions' => 3, 'quiz' => ['groupmode' => SEPARATEGROUPS]]);
        $userids = $this->generator->fill_exam($exam, ['students' => 20]);
        $chat = $this->getDataGenerator()->create_group(['courseid' => $exam->course->id, 'participation' => 0]);
        $tutor = $this->getDataGenerator()->create_and_enrol($exam->course, 'teacher');
        foreach (array_merge($userids, [$tutor->id]) as $userid) {
            groups_add_member($chat->id, $userid);
        }
        $run = runner::ensure($exam->quiz, run_config::create((int) $chat->id, 'graded', false, 'groups'));
        $this->assertNull(json_decode($run->resultjson, true)['dif']);

        $this->setUser($tutor);
        $cm = get_fast_modinfo($exam->course)->get_cm($exam->cm->id);
        $this->assertFalse(access::sees_group($cm, $exam->context, (int) $chat->id));
        $this->expectException(\required_capability_exception::class);
        external\get_status::execute((int) $run->id);
    }

    /**
     * The figures of a group come from its members only, and follow when somebody changes the group.
     */
    public function test_figures_of_a_group(): void {
        global $DB;
        [$exam, $attempts] = $this->take_small_exam();
        $group = $this->getDataGenerator()->create_group(['courseid' => $exam->course->id]);
        $users = array_map(fn($id) => (int) $DB->get_field('quiz_attempts', 'userid', ['id' => $id]), $attempts);
        foreach ($users as $userid) {
            groups_add_member($group->id, $userid);
        }
        [, $summary] = $this->results($exam, (int) $group->id);
        $this->assertSame(10, $summary['n']);
        groups_remove_member($group->id, $users[0]);
        [, $summary] = $this->results($exam, (int) $group->id);
        $this->assertSame(9, $summary['n']);
        [, $summary] = $this->results($exam);
        $this->assertSame(10, $summary['n']);
    }
}
