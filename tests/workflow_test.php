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

use mod_quiz\quiz_settings;
use quiz_psychometrics\local\adjustment;
use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\runner;
use quiz_psychometrics\local\regrade_simulator;

#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\runner::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\regrade_simulator::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\adjustment::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\question_editor::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\worker_client::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\drift_tracker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\task\run_irt_analysis::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\task\apply_adjustment::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\task\analyse_closed_quizzes::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\task\cleanup::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\event\scoring_adjusted::class)]
/**
 * Tests for the way from attempts to stored results, and for changes to the scoring.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_psychometrics\local\runner
 * @covers     \quiz_psychometrics\local\regrade_simulator
 * @covers     \quiz_psychometrics\local\adjustment
 * @covers     \quiz_psychometrics\local\question_editor
 * @covers     \quiz_psychometrics\local\worker_client
 * @covers     \quiz_psychometrics\local\drift_tracker
 * @covers     \quiz_psychometrics\task\run_irt_analysis
 * @covers     \quiz_psychometrics\task\apply_adjustment
 * @covers     \quiz_psychometrics\task\analyse_closed_quizzes
 * @covers     \quiz_psychometrics\task\cleanup
 * @covers     \quiz_psychometrics\observer
 * @covers     \quiz_psychometrics\event\scoring_adjusted
 */
final class workflow_test extends \advanced_testcase {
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
     * Runs all waiting ad-hoc tasks of a class.
     *
     * @param string $class
     */
    private function run_tasks(string $class): void {
        ob_start();
        try {
            $this->runAdhocTasks($class);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * A small exam with a wrong key: found, tried, changed, and the grades follow.
     */
    public function test_wrong_key_from_finding_to_new_grades(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 12]);
        $this->generator->fill_exam($exam, ['students' => 90, 'faults' => [3 => 'key'], 'empty' => 0]);
        $run = runner::ensure($exam->quiz, run_config::create());
        $this->assertSame(runner::STATUS_DONE, (int) $run->status);
        $this->assertSame('php', $run->engine);
        $items = array_values(runner::items((int) $run->id));
        $this->assertCount(12, $items);
        $this->assertSame('checkkey', $items[2]->flags[0]['flag']);
        $this->assertSame([1], $items[2]->flags[0]['options']);

        $entryid = (int) $items[2]->entryid;
        $config = run_config::create();
        $config->scenario = regrade_simulator::clean_scenario([], [$entryid => [1]], $items);
        $this->assertSame([$entryid => [1]], $config->scenario['rekey']);
        $effect = regrade_simulator::simulate($exam->quiz, $config, 50.0);
        $this->assertGreaterThan($effect['before']['alpha'] + 0.01, $effect['after']['alpha']);
        $this->assertSame(90, $effect['up'] + $effect['down'] + $effect['same']);

        $events = $this->redirectEvents();
        $id = adjustment::request($exam->quiz, $items[2], 'rekey', [1]);
        $this->run_tasks(\quiz_psychometrics\task\apply_adjustment::class);
        $names = array_map(fn($event) => $event->eventname, $events->get_events());
        $events->close();
        $this->assertContains('\quiz_psychometrics\event\scoring_adjusted', $names);
        $this->assertContains('\mod_quiz\event\attempt_regraded', $names);
        $action = $DB->get_record('quiz_psychometrics_actions', ['id' => $id]);
        $this->assertSame(adjustment::DONE, (int) $action->status);
        $details = json_decode($action->detailsjson, true);
        $this->assertSame(90, $details['regraded']);
        $this->assertSame('A', $details['before']);
        $this->assertSame('B', $details['letters']);

        // The results after the change are the ones the simulator promised.
        $after = runner::ensure($exam->quiz, run_config::create());
        $this->assertEqualsWithDelta($effect['after']['alpha'], (float) $after->alpha, 0.0001);
        $summary = json_decode($after->resultjson, true)['summary'];
        $this->assertEqualsWithDelta($effect['after']['mean'], $summary['mean'], 0.001);
        $mean = $DB->get_field_sql('SELECT AVG(sumgrades) FROM {quiz_attempts} WHERE quiz = ?', [$exam->quiz->id]);
        $this->assertEqualsWithDelta($summary['mean'], $mean / 12 * 100, 0.001);
        $grade = $DB->get_field_sql('SELECT AVG(grade) FROM {quiz_grades} WHERE quiz = ?', [$exam->quiz->id]);
        $this->assertEqualsWithDelta($summary['mean'], $grade, 0.001);
    }

    /**
     * A question is left out and gets its marks back.
     */
    public function test_drop_and_restore(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $exam = $this->generator->create_exam(['questions' => 5]);
        $userids = $this->generator->fill_exam($exam, ['students' => 25]);
        $quizobj = quiz_settings::create($exam->quiz->id);
        $quizobj->get_grade_calculator()->recompute_all_final_grades();
        quiz_update_grades($quizobj->get_quiz());
        $grade = fn() => (float) reset(grade_get_grades(
            $exam->course->id,
            'mod',
            'quiz',
            $exam->quiz->id,
            $userids[0]
        )->items[0]->grades)->grade;
        $before = $grade();

        $config = run_config::create();
        $run = runner::ensure($exam->quiz, $config);
        $items = array_values(runner::items((int) $run->id));
        $config->scenario = ['drop' => [(int) $items[1]->entryid], 'rekey' => []];
        $effect = regrade_simulator::simulate($exam->quiz, $config);
        $this->assertEquals(4, $effect['after']['k']);

        $dropid = adjustment::request($exam->quiz, $items[1], 'drop');
        try {
            adjustment::request($exam->quiz, $items[1], 'drop');
            $this->fail('A second change to the same question must wait.');
        } catch (\moodle_exception $e) {
            $this->assertSame('applyopen', $e->errorcode);
        }
        $this->run_tasks(\quiz_psychometrics\task\apply_adjustment::class);
        $this->assertEquals(0, $DB->get_field('quiz_slots', 'maxmark', ['quizid' => $exam->quiz->id, 'slot' => 2]));
        $this->assertEquals(4, $DB->get_field('quiz', 'sumgrades', ['id' => $exam->quiz->id]));
        $quiz = $DB->get_record('quiz', ['id' => $exam->quiz->id]);
        $after = runner::ensure($quiz, run_config::create());
        $this->assertSame(4, (int) $after->itemcount);
        $this->assertEqualsWithDelta($effect['after']['mean'], json_decode($after->resultjson, true)['summary']['mean'], 0.001);

        $action = $DB->get_record('quiz_psychometrics_actions', ['id' => $dropid]);
        adjustment::request_restore($quiz, $action);
        $this->run_tasks(\quiz_psychometrics\task\apply_adjustment::class);
        $this->assertEquals(1, $DB->get_field('quiz_slots', 'maxmark', ['quizid' => $exam->quiz->id, 'slot' => 2]));
        $this->assertEqualsWithDelta($before, $grade(), 0.001);
        $this->assertSame(['restore', 'drop'], array_column(adjustment::log((int) $quiz->id), 'action'));
    }

    /**
     * What a person could not do on the pages of the quiz is not possible here either, also when the rights end while the change
     * waits.
     */
    public function test_rights_are_checked_when_the_task_runs(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 4]);
        $this->generator->fill_exam($exam, ['students' => 15]);
        $items = array_values(runner::items((int) runner::ensure($exam->quiz, run_config::create())->id));
        $teacher = $this->getDataGenerator()->create_and_enrol($exam->course, 'editingteacher');
        $this->setUser($teacher);
        $id = adjustment::request($exam->quiz, $items[0], 'drop');
        $this->setAdminUser();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/quiz:manage', CAP_PROHIBIT, $roleid, $exam->context->id, true);
        try {
            $this->run_tasks(\quiz_psychometrics\task\apply_adjustment::class);
        } catch (\required_capability_exception $e) {
            $this->assertStringContainsString('nopermissions', $e->errorcode);
        }
        $this->assertSame(adjustment::FAILED, (int) $DB->get_field('quiz_psychometrics_actions', 'status', ['id' => $id]));
        $this->assertEquals(1, $DB->get_field('quiz_slots', 'maxmark', ['quizid' => $exam->quiz->id, 'slot' => 1]));
    }

    /**
     * Separate groups that were switched on after the click stop a change by somebody who only sees one group.
     */
    public function test_groups_are_checked_when_the_task_runs(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 3]);
        $this->generator->fill_exam($exam, ['students' => 15]);
        $teacher = $this->getDataGenerator()->create_and_enrol($exam->course, 'editingteacher');
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $role, $exam->context->id, true);
        $this->setUser($teacher);
        $items = array_values(runner::items((int) runner::ensure($exam->quiz, run_config::create())->id));
        $id = adjustment::request($exam->quiz, $items[0], 'drop');
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $exam->cm->id]);
        rebuild_course_cache($exam->course->id, true);
        $this->setAdminUser();
        try {
            $this->run_tasks(\quiz_psychometrics\task\apply_adjustment::class);
        } catch (\required_capability_exception $e) {
            $this->assertStringContainsString('nopermissions', $e->errorcode);
        }
        $this->assertSame(adjustment::FAILED, (int) $DB->get_field('quiz_psychometrics_actions', 'status', ['id' => $id]));
        $this->assertEquals(1, $DB->get_field('quiz_slots', 'maxmark', ['quizid' => $exam->quiz->id, 'slot' => 1]));
    }

    /**
     * Questions that must not be changed from here, and a quiz that was rearranged meanwhile.
     */
    public function test_obstacles(): void {
        global $DB;
        $pool = $this->generator->create_exam(['questions' => 3, 'pool' => 8]);
        $this->generator->fill_exam($pool, ['students' => 20]);
        $items = array_values(runner::items((int) runner::ensure($pool->quiz, run_config::create())->id));
        $this->assertSame('applyrandom', adjustment::obstacle($items[0], 'drop'));
        $this->assertNull(adjustment::obstacle($items[0], 'rekey'));

        $exam = $this->generator->create_exam(['questions' => 4, 'multiple' => 1]);
        $this->generator->fill_exam($exam, ['students' => 15]);
        $items = array_values(runner::items((int) runner::ensure($exam->quiz, run_config::create())->id));
        $this->assertSame('applytype', adjustment::obstacle($items[0], 'rekey'));
        $this->assertFalse(adjustment::is_waiting((int) $exam->quiz->id, (int) $items[1]->entryid));
        $id = adjustment::request($exam->quiz, $items[1], 'drop');
        $this->assertTrue(adjustment::is_waiting((int) $exam->quiz->id, (int) $items[1]->entryid));
        $this->assertFalse(adjustment::is_waiting((int) $exam->quiz->id, (int) $items[2]->entryid));
        $other = $DB->get_field('quiz_slots', 'id', ['quizid' => $exam->quiz->id, 'slot' => 3]);
        $slot = $DB->get_field('quiz_slots', 'id', ['quizid' => $exam->quiz->id, 'slot' => 2]);
        $DB->set_field('question_references', 'itemid', -1, ['itemid' => $slot, 'questionarea' => 'slot']);
        $DB->set_field('question_references', 'itemid', $slot, ['itemid' => $other, 'questionarea' => 'slot']);
        try {
            $this->run_tasks(\quiz_psychometrics\task\apply_adjustment::class);
        } catch (\moodle_exception $e) {
            $this->assertSame('applymoved', $e->errorcode);
        }
        $action = $DB->get_record('quiz_psychometrics_actions', ['id' => $id]);
        $this->assertSame(adjustment::FAILED, (int) $action->status);
        $this->assertStringContainsString('Calculate again first', json_decode($action->detailsjson)->error);
    }

    /**
     * True/false questions change their key too.
     */
    public function test_rekey_truefalse(): void {
        $questions = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questions->create_question_category();
        $question = $questions->create_question('truefalse', 'true', ['category' => $category->id]);
        $false = \question_bank::load_question_data($question->id)->options;
        $text = $false->answers[$false->falseanswer]->answer;
        $newid = local\question_editor::save_with_keys((int) $question->id, [sha1('1|' . $text)]);
        $this->assertNotEquals($question->id, $newid);
        $this->assertFalse((bool) \question_bank::load_question($newid)->rightanswer);
        $this->assertTrue((bool) \question_bank::load_question($question->id)->rightanswer);
    }

    /**
     * A new version keeps texts, feedback, pictures, tags and settings.
     */
    public function test_new_version_keeps_everything_else(): void {
        $questions = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questions->create_question_category();
        $question = $questions->create_question('multichoice', 'one_of_four', ['category' => $category->id]);
        $data = \question_bank::load_question_data($question->id);
        $answerid = array_key_first($data->options->answers);
        foreach (['questiontext' => $question->id, 'answer' => $answerid] as $area => $itemid) {
            get_file_storage()->create_file_from_string([
                'contextid' => $data->contextid, 'component' => 'question', 'filearea' => $area, 'itemid' => $itemid,
                'filepath' => '/', 'filename' => $area . '.png',
            ], 'picture ' . $area);
        }
        $context = \context::instance_by_id($data->contextid);
        \core_tag_tag::set_item_tags('core_question', 'question', $question->id, $context, ['Bone']);

        $newid = local\question_editor::save_with_keys((int) $question->id, [sha1('1|Two')]);
        $new = \question_bank::load_question_data($newid);
        $this->assertSame($data->questionbankentryid, $new->questionbankentryid);
        foreach (['name', 'questiontext', 'generalfeedback', 'defaultmark', 'penalty', 'status'] as $field) {
            $this->assertEquals($data->$field, $new->$field, $field);
        }
        $answers = array_values($new->options->answers);
        $this->assertEquals([0, 1, 0, 0], array_map(fn($answer) => (float) $answer->fraction, $answers));
        $this->assertSame(array_column($data->options->answers, 'feedback'), array_column($answers, 'feedback'));
        $files = get_file_storage();
        $this->assertTrue($files->file_exists($new->contextid, 'question', 'questiontext', $newid, '/', 'questiontext.png'));
        $this->assertTrue($files->file_exists($new->contextid, 'question', 'answer', $answers[0]->id, '/', 'answer.png'));
        $this->assertSame(['Bone'], array_values(\core_tag_tag::get_item_tags_array('core_question', 'question', $newid)));
        $this->assertCount(count($data->hints), $new->hints);
    }

    /**
     * Results are calculated once, and again only when something has changed.
     */
    public function test_results_are_kept(): void {
        global $DB;
        $exam = $this->generator->create_exam(['questions' => 4]);
        $userids = $this->generator->fill_exam($exam, ['students' => 20]);
        $run = runner::ensure($exam->quiz, run_config::create());
        $DB->set_field('quiz_psychometrics_runs', 'attemptcount', 777, ['id' => $run->id]);
        $this->assertSame(777, (int) runner::ensure($exam->quiz, run_config::create())->attemptcount);
        $this->assertSame(20, (int) runner::ensure($exam->quiz, run_config::create(), true)->attemptcount);
        $this->assertNotSame($run->id, runner::ensure($exam->quiz, run_config::create(0, 'first'))->id);

        $DB->delete_records('quiz_attempts', ['quiz' => $exam->quiz->id, 'userid' => $userids[0]]);
        $this->assertSame(19, (int) runner::ensure($exam->quiz, run_config::create())->attemptcount);
    }

    /**
     * Large quizzes go to the background, and are not queued twice.
     */
    public function test_large_quiz_waits_for_cron(): void {
        global $DB;
        set_config('cellthreshold', 50, 'quiz_psychometrics');
        $exam = $this->generator->create_exam(['questions' => 4]);
        $this->generator->fill_exam($exam, ['students' => 20]);
        $run = runner::ensure($exam->quiz, run_config::create());
        $this->assertSame(runner::STATUS_QUEUED, (int) $run->status);
        $this->assertNull($run->resultjson);
        runner::ensure($exam->quiz, run_config::create(), true);
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(task\run_irt_analysis::class));
        $this->run_tasks(task\run_irt_analysis::class);
        $run = $DB->get_record('quiz_psychometrics_runs', ['id' => $run->id]);
        $this->assertSame(runner::STATUS_DONE, (int) $run->status);
        $this->assertSame(20, (int) $run->attemptcount);
    }

    /**
     * The worker program on this server is used, and its failure does not leave the teacher without results.
     */
    public function test_worker_program(): void {
        global $CFG, $DB;
        $exam = $this->generator->create_exam(['questions' => 3]);
        $this->generator->fill_exam($exam, ['students' => 110]);
        // A shell script takes the place of Python: it writes a fixed answer, or fails.
        $script = make_request_directory() . '/python';
        $item = ['n' => 110, 'facility' => 0.5, 'sd' => 0.5, 'pbis' => 0.4, 'alphadel' => 0.6, 'omitted' => 0, 'options' => []];
        $answer = json_encode([
            'version' => '9.9',
            'summary' => ['n' => 110, 'k' => 3, 'alpha' => 0.66, 'omega' => 0.7, 'sem' => 9.0, 'mean' => 50.0, 'sd' => 20.0,
                'histogram' => array_fill(0, 101, 1), 'length' => 3],
            'items' => [$item, $item, $item],
            'dif' => null,
            'irt' => ['model' => '2PL', 'converged' => true, 'calibrated' => 3, 'theta' => [-1, 0, 1], 'information' => [1, 2, 1],
                'expected' => [20, 50, 80], 'items' => array_fill(0, 3, ['a' => 1.2, 'b' => [0.3], 'marks' => [0, 1],
                    'score' => [0.2, 0.5, 0.8], 'information' => [1, 1, 1], 'categories' => [], 'options' => null])],
        ]);
        file_put_contents($script, "#!/bin/sh\ncat > \"\$3\" <<'EOF'\n$answer\nEOF\n");
        chmod($script, 0700);
        $CFG->pathtopython = $script;
        set_config('workermode', 'cli', 'quiz_psychometrics');

        $run = runner::ensure($exam->quiz, run_config::create());
        $this->assertSame(runner::STATUS_QUEUED, (int) $run->status);
        $this->assertSame('php', $run->engine);
        $this->run_tasks(task\run_irt_analysis::class);
        $run = $DB->get_record('quiz_psychometrics_runs', ['id' => $run->id]);
        $this->assertSame('worker', $run->engine);
        $this->assertEqualsWithDelta(0.66, (float) $run->alpha, 0.0001);
        $items = runner::items((int) $run->id);
        $this->assertEqualsWithDelta(1.2, (float) reset($items)->irta, 0.0001);

        file_put_contents($script, "#!/bin/sh\necho 'no module named numpy' >&2\nexit 3\n");
        runner::ensure($exam->quiz, run_config::create(), true);
        $this->run_tasks(task\run_irt_analysis::class);
        $run = $DB->get_record('quiz_psychometrics_runs', ['id' => $run->id]);
        $this->assertSame(runner::STATUS_DONE, (int) $run->status);
        $this->assertSame('php', $run->engine);
        $this->assertSame('workerunreachable', json_decode($run->resultjson)->notes->worker);
    }

    /**
     * Plain http is refused, unless the address comes from config.php.
     */
    public function test_worker_needs_https(): void {
        set_config('workermode', 'http', 'quiz_psychometrics');
        set_config('workerurl', 'http://stats.example.com', 'quiz_psychometrics');
        try {
            (new local\worker_client())->test();
            $this->fail('An address without encryption must be refused.');
        } catch (local\worker_exception $e) {
            $this->assertSame('workerneedshttps', $e->errorcode);
        }
    }

    /**
     * Closed quizzes are analysed without anybody opening the report, and fill the history.
     */
    public function test_closed_quizzes(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $exam = $this->generator->create_exam(['questions' => 4, 'course' => $course]);
        $this->generator->fill_exam($exam, ['students' => 25]);
        $task = new task\analyse_closed_quizzes();
        ob_start();
        $task->execute();
        $this->assertSame(0, $DB->count_records('quiz_psychometrics_runs'));
        $DB->set_field('quiz', 'timeclose', time() - HOURSECS, ['id' => $exam->quiz->id]);
        // An analysis of a single group must not count as the analysis of the quiz.
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        runner::ensure($exam->quiz, run_config::create((int) $group->id));
        $task->execute();
        $task->execute();
        ob_end_clean();
        $this->assertSame(2, $DB->count_records('quiz_psychometrics_runs'));
        $this->assertSame(4, $DB->count_records('quiz_psychometrics_history', ['quizid' => $exam->quiz->id]));
    }

    /**
     * The same questions in a second exam, one of them known by then.
     */
    public function test_leaked_question(): void {
        global $DB;
        $first = $this->generator->create_exam(['questions' => 8]);
        $this->generator->fill_exam($first, ['students' => 120, 'seed' => 4]);
        runner::ensure($first->quiz, run_config::create());
        $second = $this->generator->create_exam(['questions' => 0, 'course' => $first->course]);
        foreach ($first->questions as $question) {
            quiz_add_quiz_question($question->id, $second->quiz);
        }
        $second->questions = $first->questions;
        $DB->set_field('quiz_psychometrics_history', 'facility', 0.52, ['entryid' => $first->questions[5]->questionbankentryid]);
        $DB->set_field('quiz_psychometrics_history', 'pbis', 0.45, ['entryid' => $first->questions[5]->questionbankentryid]);
        $DB->set_field('quiz_psychometrics_history', 'timerecorded', time() - YEARSECS, ['quizid' => $first->quiz->id]);
        $this->generator->fill_exam($second, ['students' => 120, 'seed' => 4, 'faults' => [5 => 'known']]);
        runner::ensure($second->quiz, run_config::create());

        $entries = array_map(fn($question) => (int) $question->questionbankentryid, $first->questions);
        $findings = local\drift_tracker::findings((int) $second->quiz->id, $entries);
        $this->assertSame([$entries[5]], array_keys($findings));
        $this->assertSame('leak', $findings[$entries[5]]['flag']);
        $this->assertSame([], local\drift_tracker::findings((int) $first->quiz->id, $entries));

        // The colour of the question and the totals follow the finding.
        $run = runner::ensure($second->quiz, run_config::create());
        $items = runner::items((int) $run->id);
        $before = json_decode($run->resultjson, true)['summary'];
        $after = local\drift_tracker::add_findings($run, $items, $before['alpha']);
        $row = array_values($items)[4];
        $this->assertSame('leak', $row->flags[0]['flag']);
        $this->assertNotContains('healthy', array_column($row->flags, 'flag'));
        $this->assertSame($before['levels']['red'] + 1, $after['levels']['red']);
        $this->assertLessThan($before['health'], $after['health']);
    }

    /**
     * Nothing is left when a quiz is deleted, and old analyses go after a while.
     */
    public function test_deletion(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $exam = $this->generator->create_exam(['questions' => 4]);
        $this->generator->fill_exam($exam, ['students' => 25]);
        $other = $this->generator->create_exam(['questions' => 3]);
        $this->generator->fill_exam($other, ['students' => 25]);
        $run = runner::ensure($exam->quiz, run_config::create());
        $keep = runner::ensure($other->quiz, run_config::create());
        local\cutscore::save_ratings((int) $exam->quiz->id, 2, [5 => '60'], [5]);
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            \core_courseformat\formatactions::cm($exam->course)->delete((int) $exam->cm->id);
        } else {
            course_delete_module($exam->cm->id);
        }
        $this->assertSame(0, $DB->count_records('quiz_psychometrics_runs', ['quizid' => $exam->quiz->id]));
        $this->assertTrue($DB->record_exists('quiz_psychometrics_runs', ['id' => $keep->id]));
        $this->assertSame(0, $DB->count_records('quiz_psychometrics_items', ['runid' => $run->id]));
        $this->assertSame(0, $DB->count_records('quiz_psychometrics_ratings'));

        $DB->set_field('quiz_psychometrics_runs', 'timemodified', time() - 400 * DAYSECS);
        (new task\cleanup())->execute();
        $this->assertSame(0, $DB->count_records('quiz_psychometrics_runs'));
        $this->assertSame(0, $DB->count_records('quiz_psychometrics_items'));
        $this->assertSame(3, $DB->count_records('quiz_psychometrics_history', ['quizid' => $other->quiz->id]));
    }
}
