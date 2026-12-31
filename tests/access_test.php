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

use core_external\external_api;
use quiz_psychometrics\external\get_item;
use quiz_psychometrics\external\get_status;
use quiz_psychometrics\external\simulate;
use quiz_psychometrics\local\access;
use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\runner;

#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\access::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\external\get_item::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\external\get_status::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\external\simulate::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\item_details::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\format::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\tab::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\questions_tab::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\curves_tab::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\simulator_tab::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\fairness_tab::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\cutscore_tab::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\export_tab::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\privacy\provider::class)]
/**
 * Tests for who may see and do what, through the web services and the page itself.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_psychometrics\local\access
 * @covers     \quiz_psychometrics\external\get_item
 * @covers     \quiz_psychometrics\external\get_status
 * @covers     \quiz_psychometrics\external\simulate
 * @covers     \quiz_psychometrics\output\item_details
 * @covers     \quiz_psychometrics\output\format
 * @covers     \quiz_psychometrics\output\page
 * @covers     \quiz_psychometrics\output\tab
 * @covers     \quiz_psychometrics\output\questions_tab
 * @covers     \quiz_psychometrics\output\curves_tab
 * @covers     \quiz_psychometrics\output\simulator_tab
 * @covers     \quiz_psychometrics\output\fairness_tab
 * @covers     \quiz_psychometrics\output\cutscore_tab
 * @covers     \quiz_psychometrics\output\export_tab
 * @covers     \quiz_psychometrics\privacy\provider
 */
final class access_test extends \advanced_testcase {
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
     * An exam with separate groups, a non-editing teacher in the first group, and results for everybody and for each group.
     *
     * @return array Exam, groups, teacher, and runs by group id.
     */
    private function separate_groups(): array {
        $exam = $this->generator->create_exam(['questions' => 4, 'quiz' => ['groupmode' => SEPARATEGROUPS]]);
        $userids = $this->generator->fill_exam($exam, ['students' => 50]);
        $groups = [];
        foreach ([0, 1] as $index) {
            $groups[$index] = $this->getDataGenerator()->create_group(['courseid' => $exam->course->id]);
            foreach (array_slice($userids, $index * 25, 25) as $userid) {
                groups_add_member($groups[$index]->id, $userid);
            }
        }
        $teacher = $this->getDataGenerator()->create_and_enrol($exam->course, 'teacher');
        groups_add_member($groups[0]->id, $teacher->id);
        $runs = [];
        foreach ([0, (int) $groups[0]->id, (int) $groups[1]->id] as $groupid) {
            $runs[$groupid] = runner::ensure($exam->quiz, run_config::create($groupid));
        }
        return [$exam, $groups, $teacher, $runs];
    }

    /**
     * A teacher of one group only gets the results of that group.
     */
    public function test_separate_groups(): void {
        [$exam, $groups, $teacher, $runs] = $this->separate_groups();
        $this->setUser($teacher);
        $cm = get_fast_modinfo($exam->course)->get_cm($exam->cm->id);
        $this->assertTrue(access::sees_group($cm, $exam->context, (int) $groups[0]->id));
        $this->assertFalse(access::sees_group($cm, $exam->context, (int) $groups[1]->id));
        $this->assertFalse(access::sees_group($cm, $exam->context, 0));

        $this->assertTrue(get_status::execute((int) $runs[$groups[0]->id]->id)['ready']);
        foreach ([0, $groups[1]->id] as $groupid) {
            $run = $runs[$groupid];
            $items = runner::items((int) $run->id);
            foreach (
                [
                    fn() => get_status::execute((int) $run->id),
                    fn() => get_item::execute((int) $run->id, (int) array_key_first($items)),
                    fn() => simulate::execute((int) $run->id, [], []),
                ] as $call
            ) {
                try {
                    $call();
                    $this->fail('Results of other groups must not be reachable.');
                } catch (\required_capability_exception $e) {
                    $this->assertSame('nopermissions', $e->errorcode);
                }
            }
        }
    }

    /**
     * In separate groups, a tutor does not learn the names and sizes of the other groups of the own students.
     */
    public function test_comparison_of_groups(): void {
        global $PAGE;
        [$exam, $groups, $teacher] = $this->separate_groups();
        $group = (int) $groups[0]->id;
        $other = $this->getDataGenerator()->create_group(['courseid' => $exam->course->id, 'name' => 'Extra time']);
        foreach (array_slice(array_keys(groups_get_members($group, 'u.id', 'u.id')), 0, 12) as $userid) {
            groups_add_member($other->id, $userid);
        }
        $run = runner::ensure($exam->quiz, run_config::create($group, 'graded', false, 'groups'));
        $this->assertTrue(get_status::execute((int) $run->id)['ready']);
        $cm = get_fast_modinfo($exam->course)->get_cm($exam->cm->id);
        $_GET['dif'] = 'groups';
        $_GET['tab'] = 'fairness';

        $keys = function () use ($exam, $cm, $group, $PAGE): array {
            $config = (new \quiz_psychometrics\local\page_actions($exam->quiz, $cm, $exam->context, $group))->config;
            $page = new \quiz_psychometrics\output\page($exam->quiz, $cm, $exam->context, $group, $config);
            $data = (new \quiz_psychometrics\output\fairness_tab($page))->export_for_template($PAGE->get_renderer('core'));
            return [$config->dif, in_array('groups', array_column($data['options'], 'value'), true)];
        };
        $this->assertSame(['groups', true], $keys());

        $this->setUser($teacher);
        $cm = get_fast_modinfo($exam->course)->get_cm($exam->cm->id);
        $this->assertSame(['', false], $keys());
        $this->expectException(\required_capability_exception::class);
        get_status::execute((int) $run->id);
    }

    /**
     * Somebody in no group sees nobody, and not everybody.
     */
    public function test_separate_groups_without_a_group(): void {
        [$exam] = $this->separate_groups();
        $this->setUser($this->getDataGenerator()->create_and_enrol($exam->course, 'teacher'));
        $cm = get_fast_modinfo($exam->course)->get_cm($exam->cm->id);
        $this->assertFalse(access::sees_group($cm, $exam->context, (int) groups_get_activity_group($cm)));
    }

    /**
     * Students get nothing.
     */
    public function test_students(): void {
        $exam = $this->generator->create_exam(['questions' => 3]);
        $this->generator->fill_exam($exam, ['students' => 20]);
        $run = runner::ensure($exam->quiz, run_config::create());
        $this->setUser($this->getDataGenerator()->create_and_enrol($exam->course, 'student'));
        $this->expectException(\required_capability_exception::class);
        get_status::execute((int) $run->id);
    }

    /**
     * A question of another analysis cannot be read with the id of an own one.
     */
    public function test_question_of_another_run(): void {
        $exam = $this->generator->create_exam(['questions' => 3]);
        $this->generator->fill_exam($exam, ['students' => 20]);
        $other = $this->generator->create_exam(['questions' => 3]);
        $this->generator->fill_exam($other, ['students' => 20]);
        $run = runner::ensure($exam->quiz, run_config::create());
        $foreign = runner::items((int) runner::ensure($other->quiz, run_config::create())->id);
        $this->expectException(\moodle_exception::class);
        get_item::execute((int) $run->id, (int) array_key_first($foreign));
    }

    /**
     * Texts from the question bank and names of groups arrive escaped once.
     */
    public function test_details_and_simulation(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 6]);
        $userids = $this->generator->fill_exam($exam, ['students' => 400, 'harder' => 2]);
        $DB->set_field('question', 'name', 'Bones & <b>joints</b> <script>alert(1)</script>', ['id' => $exam->questions[2]->id]);
        $names = ['A & <i>B</i>', 'Second'];
        foreach ($names as $index => $name) {
            $group = $this->getDataGenerator()->create_group(['courseid' => $exam->course->id, 'name' => $name]);
            foreach ($userids as $position => $userid) {
                if ($position % 2 === $index) {
                    groups_add_member($group->id, $userid);
                }
            }
        }
        $run = runner::ensure($exam->quiz, run_config::create(0, 'graded', false, 'groups'));
        $items = array_values(runner::items((int) $run->id));
        $this->assertContains('bias', array_column($items[1]->flags, 'flag'));

        $answer = external_api::clean_returnvalue(
            get_item::execute_returns(),
            get_item::execute((int) $run->id, (int) $items[1]->id)
        );
        $this->assertStringContainsString('Bones & joints', $answer['title']);
        $this->assertStringNotContainsString('<script>', $answer['title'] . $answer['html']);
        $this->assertStringNotContainsString('&amp;amp;', $answer['html']);
        $this->assertStringContainsString('Four', $answer['html']);

        $effect = external_api::clean_returnvalue(
            simulate::execute_returns(),
            simulate::execute(
                (int) $run->id,
                [(int) $items[0]->entryid, 999999],
                [['entryid' => (int) $items[2]->entryid, 'options' => [1, 77]]],
                50.0
            )
        );
        $this->assertEquals(6, $effect['before']['k']);
        $this->assertEquals(5, $effect['after']['k']);
        $this->assertSame(400, $effect['up'] + $effect['down'] + $effect['same']);
        $this->assertNotNull($effect['after']['passed']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('roles_provider')]
    /**
     * Every tab can be shown to every role that may see the report, with and without a model.
     *
     * @dataProvider roles_provider
     * @param string $role
     */
    public function test_all_tabs(string $role): void {
        global $DB, $PAGE;
        $exam = $this->generator->create_exam(['questions' => 6]);
        $this->generator->fill_exam($exam, ['students' => 60, 'faults' => [3 => 'key']]);
        $this->setUser($this->getDataGenerator()->create_and_enrol($exam->course, $role));
        $run = runner::ensure($exam->quiz, run_config::create());
        foreach ([false, true] as $withmodel) {
            if ($withmodel) {
                $result = json_decode($run->resultjson, true);
                $result['irt'] = ['model' => '2PL', 'converged' => false, 'calibrated' => 6, 'theta' => [-1, 0, 1],
                    'information' => [1, 2, 1], 'expected' => [20, 50, 80]];
                $DB->set_field('quiz_psychometrics_runs', 'resultjson', json_encode($result), ['id' => $run->id]);
            }
            foreach (['questions', 'curves', 'simulator', 'fairness', 'cutscore', 'export'] as $tab) {
                $_GET['tab'] = $tab;
                $PAGE = new \moodle_page();
                $PAGE->set_url('/mod/quiz/report.php');
                $PAGE->set_cm(get_fast_modinfo($exam->course)->get_cm($exam->cm->id));
                $renderer = $PAGE->get_renderer('core');
                $cm = get_fast_modinfo($exam->course)->get_cm($exam->cm->id);
                $page = new output\page($exam->quiz, $cm, $exam->context, 0, run_config::create());
                $html = $renderer->render_from_template('quiz_psychometrics/dashboard', $page->export_for_template($renderer));
                $this->assertStringContainsString('Reliability (alpha)', $html);
                $this->assertStringNotContainsString('[[', $html, $tab);
                $canexport = $role !== 'teacher';
                $this->assertSame($canexport, str_contains($html, '>Export</a>'), $tab);
                if ($tab === 'simulator') {
                    $this->assertSame($canexport, str_contains($html, 'data-region="psym-apply"'));
                }
            }
        }
        unset($_GET['tab']);
    }

    /**
     * Roles that may see the report.
     *
     * @return array[]
     */
    public static function roles_provider(): array {
        return ['teacher' => ['teacher'], 'editing teacher' => ['editingteacher'], 'manager' => ['manager']];
    }

    /**
     * Ratings of judges are independent, limited to 0 to 100 and to questions of the quiz.
     */
    public function test_ratings_and_privacy(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 2]);
        $this->generator->fill_exam($exam, ['students' => 20]);
        $quizid = (int) $exam->quiz->id;
        $items = runner::items((int) runner::ensure($exam->quiz, run_config::create())->id);
        $entries = array_values(array_map(fn($row) => (int) $row->entryid, $items));
        $ann = $this->getDataGenerator()->create_and_enrol($exam->course, 'teacher');
        $ben = $this->getDataGenerator()->create_and_enrol($exam->course, 'teacher');
        local\cutscore::save_ratings($quizid, (int) $ann->id, [$entries[0] => '40', $entries[1] => '250', 99 => '5'], $entries);
        $this->assertSame(2, $DB->count_records('quiz_psychometrics_ratings'));
        local\cutscore::save_ratings($quizid, (int) $ben->id, [$entries[0] => '60', $entries[1] => 'abc'], $entries);
        $angoff = local\cutscore::angoff($quizid, $items);
        $this->assertEqualsWithDelta(75.0, $angoff['cut'], 0.001);
        $this->assertSame(2, $angoff['judges']);
        local\cutscore::save_ratings($quizid, (int) $ann->id, [$entries[1] => ''], $entries);
        $this->assertNull(local\cutscore::angoff($quizid, $items)['cut']);

        $this->setUser($ann);
        $row = reset($items);
        $DB->insert_record('quiz_psychometrics_actions', (object) ['quizid' => $quizid, 'questionid' => $row->questionid,
            'entryid' => $row->entryid, 'slot' => 1, 'action' => 'drop', 'status' => 2, 'detailsjson' => '{}',
            'userid' => $ann->id, 'timecreated' => 1, 'timemodified' => 1]);
        $list = privacy\provider::get_contexts_for_userid((int) $ann->id);
        $this->assertEquals([$exam->context->id], $list->get_contextids());
        $approved = new \core_privacy\local\request\approved_contextlist($ann, 'quiz_psychometrics', $list->get_contextids());
        privacy\provider::export_user_data($approved);
        $data = \core_privacy\local\request\writer::with_context($exam->context)->get_data(['Psychometrics']);
        $this->assertCount(1, $data->ratings);
        $this->assertCount(1, $data->actions);
        $users = new \core_privacy\local\request\userlist($exam->context, 'quiz_psychometrics');
        privacy\provider::get_users_in_context($users);
        $this->assertEqualsCanonicalizing([$ann->id, $ben->id], $users->get_userids());
        privacy\provider::delete_data_for_user($approved);
        $this->assertSame(0, $DB->count_records('quiz_psychometrics_ratings', ['userid' => $ann->id]));
        $this->assertSame(1, $DB->count_records('quiz_psychometrics_ratings', ['userid' => $ben->id]));
        $this->assertSame(0, (int) $DB->get_field('quiz_psychometrics_actions', 'userid', []));
        privacy\provider::delete_data_for_all_users_in_context($exam->context);
        $this->assertSame(0, $DB->count_records('quiz_psychometrics_ratings'));
    }
}
