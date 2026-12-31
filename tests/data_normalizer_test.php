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

use quiz_psychometrics\local\data_normalizer;
use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\settings;
use quiz_psychometrics\local\spool;

#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\data_normalizer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\spool::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\group_variable::class)]
/**
 * Tests for reading the attempts of a quiz.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_psychometrics\local\data_normalizer
 * @covers     \quiz_psychometrics\local\spool
 * @covers     \quiz_psychometrics\local\group_variable
 */
final class data_normalizer_test extends \advanced_testcase {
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
     * Reads an exam.
     *
     * @param \stdClass $exam
     * @param run_config|null $config
     * @return array Spool, rows by code of the student, and the counters.
     */
    private function read(\stdClass $exam, ?run_config $config = null): array {
        $normalizer = new data_normalizer($exam->quiz, $config ?? run_config::create());
        $spool = $normalizer->run();
        $rows = [];
        foreach ($spool->rows() as $row) {
            $rows[$row['id']] = $row;
        }
        return [$spool, $rows, $normalizer->stats];
    }

    /**
     * Answers that went through the question engine arrive with the right marks and options, whatever the order of the options was.
     */
    public function test_real_attempts(): void {
        $exam = $this->generator->create_exam(['questions' => 3, 'multiple' => 1]);
        $users = [];
        $papers = [
            ['One; Three', 'One', 'One'],
            ['One; Two', 'Two', 'Four'],
            [null, null, 'Three'],
        ];
        foreach ($papers as $paper) {
            $user = $this->getDataGenerator()->create_and_enrol($exam->course);
            $this->generator->take_exam($exam, (int) $user->id, array_combine([1, 2, 3], $paper), 300);
            $users[] = settings::pseudonym((int) $user->id);
        }

        [$spool, $rows, $stats] = $this->read($exam);
        $this->assertCount(3, $spool->items);
        $this->assertSame(['One', 'Two', 'Three', 'Four'], array_column($spool->items[1]->options, 'label'));
        $this->assertSame([false, true, true], array_column($spool->items, 'single'));
        $this->assertEquals([1, 1, 1], $rows[$users[0]]['x']);
        $this->assertEquals([[0, 2], [0], [0]], $rows[$users[0]]['o']);
        $this->assertEquals([0.5, 0, 0], $rows[$users[1]]['x']);
        $this->assertEquals([[0, 1], [1], [3]], $rows[$users[1]]['o']);
        $this->assertEquals([0, 0, 0], $rows[$users[2]]['x']);
        $this->assertEquals([[], [], [2]], $rows[$users[2]]['o']);
        $this->assertEqualsWithDelta(300, $rows[$users[0]]['t'], 2);
        $this->assertSame(['attempts' => 3, 'rapid' => 0, 'needsgrading' => 0, 'cells' => 9], $stats);
    }

    /**
     * The rows of the fast generator are the ones the question engine understands. Otherwise the load tests would prove nothing.
     */
    public function test_generated_attempts_can_be_loaded_by_the_engine(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 6, 'multiple' => 2]);
        $this->generator->fill_exam($exam, ['students' => 12]);
        [, $rows] = $this->read($exam);
        $this->assertCount(12, $rows);
        foreach ($DB->get_records('quiz_attempts', ['quiz' => $exam->quiz->id]) as $attempt) {
            $usage = \question_engine::load_questions_usage_by_activity($attempt->uniqueid);
            $usage->regrade_all_questions(true);
            $row = $rows[settings::pseudonym((int) $attempt->userid)];
            foreach ($usage->get_slots() as $slot) {
                $this->assertEqualsWithDelta((float) $usage->get_question_fraction($slot), $row['x'][$slot - 1], 0.001);
            }
            $this->assertEqualsWithDelta((float) $attempt->sumgrades, (float) $usage->get_total_mark(), 0.001);
        }
    }

    /**
     * Random questions give each student other questions. What somebody did not get is empty and not wrong.
     */
    public function test_random_questions(): void {
        $exam = $this->generator->create_exam(['questions' => 4, 'pool' => 10]);
        foreach (range(1, 8) as $i) {
            $user = $this->getDataGenerator()->create_and_enrol($exam->course);
            $this->generator->take_exam($exam, (int) $user->id, array_fill(1, 4, $i % 2 ? 'One' : 'Two'));
        }
        [$spool, $rows] = $this->read($exam);
        $this->assertGreaterThan(4, count($spool->items));
        foreach ($spool->items as $item) {
            $this->assertTrue($item->random);
        }
        foreach ($rows as $row) {
            $given = array_filter($row['x'], fn($x) => $x !== null);
            $this->assertCount(4, $given);
            $this->assertCount(1, array_unique($given));
        }
    }

    /**
     * A question that was edited between two attempts stays one question.
     */
    public function test_versions_are_one_question(): void {
        $exam = $this->generator->create_exam(['questions' => 2]);
        $first = $this->getDataGenerator()->create_and_enrol($exam->course);
        $second = $this->getDataGenerator()->create_and_enrol($exam->course);
        $this->generator->take_exam($exam, (int) $first->id, [1 => 'One', 2 => 'Two']);
        $keys = [sha1('1|Two')];
        \quiz_psychometrics\local\question_editor::save_with_keys((int) $exam->questions[1]->id, $keys);
        $this->generator->take_exam($exam, (int) $second->id, [1 => 'Two', 2 => 'Two']);

        [$spool, $rows] = $this->read($exam);
        $this->assertCount(2, $spool->items);
        $this->assertCount(4, $spool->items[0]->options);
        $this->assertSame([1], $spool->items[0]->keyed_options());
        $this->assertSame([[0], [1]], $rows[settings::pseudonym((int) $first->id)]['o']);
        $this->assertSame([[1], [1]], $rows[settings::pseudonym((int) $second->id)]['o']);
        $this->assertEquals(1, $rows[settings::pseudonym((int) $second->id)]['x'][0]);
    }

    /**
     * Attempts that were clicked through can be left out.
     */
    public function test_rapid_guessing(): void {
        $exam = $this->generator->create_exam(['questions' => 20]);
        $this->generator->fill_exam($exam, ['students' => 30, 'rapid' => 7]);
        [, $rows, $stats] = $this->read($exam);
        $this->assertCount(30, $rows);
        $this->assertSame(0, $stats['rapid']);
        [, $rows, $stats] = $this->read($exam, run_config::create(0, 'graded', true));
        $this->assertCount(23, $rows);
        $this->assertSame(7, $stats['rapid']);
    }

    /**
     * Each student counts once, with the chosen attempt.
     */
    public function test_attempt_choice(): void {
        $exam = $this->generator->create_exam(['questions' => 2, 'quiz' => ['grademethod' => QUIZ_ATTEMPTLAST]]);
        $user = $this->getDataGenerator()->create_and_enrol($exam->course);
        $quizgenerator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        foreach ([['Two', 'One'], ['One', 'One'], ['Two', 'Two']] as $number => $answers) {
            $quizobj = \mod_quiz\quiz_settings::create($exam->quiz->id, $user->id);
            $usage = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
            $usage->set_preferred_behaviour('deferredfeedback');
            $attempt = quiz_create_attempt($quizobj, $number + 1, false, time(), false, $user->id);
            quiz_start_new_attempt($quizobj, $usage, $attempt, $number + 1, time());
            quiz_attempt_save_started($quizobj, $usage, $attempt);
            $quizgenerator->submit_responses(
                $attempt->id,
                [1 => $answers[0], 2 => $answers[1]],
                false,
                true
            );
        }
        $expected = ['graded' => [0, 0], 'first' => [0, 1], 'last' => [0, 0], 'highest' => [1, 1]];
        foreach ($expected as $choice => $marks) {
            [, $rows] = $this->read($exam, run_config::create(0, $choice));
            $this->assertCount(1, $rows);
            $this->assertEquals($marks, reset($rows)['x'], $choice);
        }
    }

    /**
     * Only members of the chosen group, and no names or ids in the file.
     */
    public function test_groups_and_codes(): void {
        $exam = $this->generator->create_exam(['questions' => 3]);
        $userids = $this->generator->fill_exam($exam, ['students' => 10]);
        $names = ['A & B', 'Second'];
        foreach ($names as $index => $name) {
            $group = $this->getDataGenerator()->create_group(['courseid' => $exam->course->id, 'name' => $name]);
            foreach (array_slice($userids, $index * 4, 4) as $userid) {
                groups_add_member($group->id, $userid);
            }
        }
        $hidden = $this->getDataGenerator()->create_group([
            'courseid' => $exam->course->id, 'name' => 'Hidden', 'visibility' => GROUPS_VISIBILITY_NONE,
        ]);
        groups_add_member($hidden->id, $userids[9]);

        [$spool, $rows] = $this->read($exam, run_config::create(0, 'graded', false, 'groups'));
        $this->assertSame('A & B', $rows[settings::pseudonym($userids[0])]['g']);
        $this->assertSame('Second', $rows[settings::pseudonym($userids[7])]['g']);
        $this->assertNull($rows[settings::pseudonym($userids[8])]['g']);
        $this->assertNull($rows[settings::pseudonym($userids[9])]['g']);
        $this->assertStringNotContainsString('Student', file_get_contents($spool->path));
        $this->assertStringNotContainsString('@example.com', file_get_contents($spool->path));

        [, $rows] = $this->read($exam, run_config::create((int) $group->id));
        $this->assertEqualsCanonicalizing(
            array_map([settings::class, 'pseudonym'], array_slice($userids, 4, 4)),
            array_keys($rows)
        );
    }

    /**
     * Profile fields only work while an administrator allows them.
     */
    public function test_profile_fields_need_permission(): void {
        $exam = $this->generator->create_exam(['questions' => 2]);
        $this->generator->fill_exam($exam, ['students' => 4]);
        $this->assertSame('', \quiz_psychometrics\local\group_variable::clean('user:lang'));
        [, $rows] = $this->read($exam, run_config::create(0, 'graded', false, 'user:lang'));
        $this->assertSame([null], array_unique(array_column($rows, 'g')));

        set_config('difuserfields', 'lang', 'quiz_psychometrics');
        $this->assertSame('user:lang', \quiz_psychometrics\local\group_variable::clean('user:lang'));
        $this->assertSame('', \quiz_psychometrics\local\group_variable::clean('user:email'));
        [, $rows] = $this->read($exam, run_config::create(0, 'graded', false, 'user:lang'));
        $this->assertEqualsCanonicalizing(['de', 'en'], array_values(array_unique(array_column($rows, 'g'))));
    }

    /**
     * Essays count from the moment a person has graded them.
     */
    public function test_manual_grading(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 1]);
        $questions = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questions->create_question_category(['contextid' => $exam->context->id]);
        $essay = $questions->create_question('essay', null, ['category' => $category->id]);
        quiz_add_quiz_question($essay->id, $exam->quiz);
        $user = $this->getDataGenerator()->create_and_enrol($exam->course);
        $attemptid = $this->generator->take_exam($exam, (int) $user->id, [
            1 => 'One',
            2 => 'My text',
        ]);
        [, $rows, $stats] = $this->read($exam);
        $this->assertSame(1, $stats['needsgrading']);
        $this->assertEquals([1, null], reset($rows)['x']);

        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
        $usage = \question_engine::load_questions_usage_by_activity($attempt->uniqueid);
        $usage->manual_grade(2, 'Good', 0.6, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($usage);
        [, $rows, $stats] = $this->read($exam);
        $this->assertSame(0, $stats['needsgrading']);
        $this->assertEquals([1, 0.6], reset($rows)['x']);
        $this->assertNull(reset($rows)['o'][1]);
    }

    /**
     * Another key gives the same marks as a real regrade would.
     */
    public function test_scenario(): void {
        $exam = $this->generator->create_exam(['questions' => 3]);
        $user = $this->getDataGenerator()->create_and_enrol($exam->course);
        $this->generator->take_exam($exam, (int) $user->id, [1 => 'One', 2 => 'Two', 3 => 'One']);
        [$spool] = $this->read($exam);
        $changed = $spool->with_scenario([
            'drop' => [$spool->items[0]->entryid],
            'rekey' => [$spool->items[1]->entryid => [1]],
        ]);
        $this->assertInstanceOf(spool::class, $changed);
        $this->assertCount(2, $changed->items);
        $this->assertSame([1], $changed->items[0]->keyed_options());
        $this->assertSame([0], $spool->items[1]->keyed_options());
        $rows = iterator_to_array($changed->rows());
        $this->assertEquals([1, 1], $rows[0]['x']);
        $this->assertSame([[1], [0]], $rows[0]['o']);
    }
}
