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

use quiz_psychometrics\local\export\writer;
use quiz_psychometrics\local\export_hub;
use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\runner;
use quiz_psychometrics\local\settings;

#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\export_hub::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\export\writer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\export\r_writer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\export\spss_writer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\export\jamovi_writer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\export\winsteps_writer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\export\raw_writer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\output\dossier::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\settings::class)]
/**
 * Tests for the ZIP file with the data for other programs.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_psychometrics\local\export_hub
 * @covers     \quiz_psychometrics\local\export\writer
 * @covers     \quiz_psychometrics\local\export\r_writer
 * @covers     \quiz_psychometrics\local\export\spss_writer
 * @covers     \quiz_psychometrics\local\export\jamovi_writer
 * @covers     \quiz_psychometrics\local\export\winsteps_writer
 * @covers     \quiz_psychometrics\local\export\raw_writer
 * @covers     \quiz_psychometrics\output\dossier
 * @covers     \quiz_psychometrics\local\settings
 */
final class export_test extends \advanced_testcase {
    /**
     * Builds an export.
     *
     * @param array $exam Settings of the exam.
     * @param array $fill Settings of the attempts.
     * @param callable|null $prepare Gets the exam and the user ids before the analysis.
     * @param string $dif
     * @return array Exam, user ids, and the content of the files by name.
     */
    private function export(array $exam, array $fill, ?callable $prepare = null, string $dif = ''): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        /** @var \quiz_psychometrics_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('quiz_psychometrics');
        $exam = $generator->create_exam($exam);
        $userids = $generator->fill_exam($exam, $fill);
        if ($prepare) {
            $prepare($exam, $userids);
        }
        $config = run_config::create(0, 'graded', false, $dif);
        $run = runner::ensure($exam->quiz, $config);
        $path = (new export_hub($exam->quiz, $exam->context, $config))->build($run);
        $folder = make_request_directory();
        $files = array_keys(get_file_packer('application/zip')->extract_to_pathname($path, $folder));
        $content = [];
        foreach ($files as $file) {
            $content[$file] = is_dir("$folder/$file") ? '' : file_get_contents("$folder/$file");
        }
        return [$exam, $userids, array_filter($content, fn($text) => $text !== '')];
    }

    /**
     * All files of the specification are there, with one line for each student and without names.
     */
    public function test_files(): void {
        global $DB;
        [$exam, $userids, $files] = $this->export(['questions' => 5, 'multiple' => 1], ['students' => 30], function ($exam) {
            global $DB;
            $DB->set_field('question', 'name', '=1+1 "Knie" isn\'t, €', ['id' => $exam->questions[2]->id]);
        });
        $this->assertEqualsCanonicalizing([
            'R_Analysis/scored_matrix.csv',
            'R_Analysis/raw_options.csv',
            'R_Analysis/run_psychometrics.R',
            'SPSS_Stata/spss_data.csv',
            'SPSS_Stata/import_and_label.sps',
            'jamovi_JASP/tidy_wide_matrix.csv',
            'Winsteps_Rasch/winsteps_control.ctl',
            'Audit_Dossier/Exam_Report.pdf',
            'Raw/attempts_stream.ndjson',
            'items.csv',
        ], array_keys($files));

        $code = 'Q_' . $exam->questions[1]->questionbankentryid;
        $lines = explode("\n", trim($files['R_Analysis/scored_matrix.csv']));
        $this->assertCount(31, $lines);
        $this->assertStringStartsWith('id,' . $code . ',', $lines[0]);
        $student = settings::pseudonym($userids[0]);
        $this->assertStringContainsString("\n" . $student . ',', $files['R_Analysis/scored_matrix.csv']);
        $all = implode('', array_diff_key($files, ['Audit_Dossier/Exam_Report.pdf' => 1]));
        $user = $DB->get_record('user', ['id' => $userids[0]]);
        foreach ([$user->username, $user->email, $user->lastname . ','] as $private) {
            $this->assertStringNotContainsString($private, $all);
        }

        $this->assertStringContainsString('"\'=1+1 ""Knie"" isn\'t, €"', $files['items.csv']);
        $sps = $files['SPSS_Stata/import_and_label.sps'];
        $this->assertStringContainsString("'2 =1+1 \"Knie\" isn''t, €'", $sps);
        $this->assertLessThan(250, max(array_map('strlen', explode("\r\n", $sps))));
        $this->assertCount(30, explode("\n", trim($files['Raw/attempts_stream.ndjson'])));
        $this->assertStringStartsWith('%PDF', $files['Audit_Dossier/Exam_Report.pdf']);
    }

    /**
     * Fixed columns for Winsteps, partial marks as digits in a row, and points for questions a student did not get.
     */
    public function test_winsteps_columns(): void {
        [, , $files] = $this->export(['questions' => 4, 'pool' => 9, 'multiple' => 3], ['students' => 40]);
        $lines = explode("\r\n", rtrim($files['Winsteps_Rasch/winsteps_control.ctl']));
        $this->assertContains('ITEM1 = 15', $lines);
        $this->assertContains('NAMELEN = 12', $lines);
        $this->assertContains('NI = 9', $lines);
        $start = array_search('&END', $lines);
        $end = array_search('END NAMES', $lines);
        $this->assertSame(9, $end - $start - 1);
        foreach (array_slice($lines, $start + 1, 9) as $label) {
            $this->assertSame(30, strlen($label));
        }
        $data = array_slice($lines, $end + 1);
        $this->assertCount(40, $data);
        foreach ($data as $line) {
            $this->assertMatchesRegularExpression('~^[0-9a-f]{12}  [012.]{9}$~', $line);
            $this->assertSame(5, substr_count($line, '.'));
        }
        $this->assertStringContainsString('2', implode('', array_map(fn($line) => substr($line, 14), $data)));
        $this->assertStringContainsString(',NA,', $files['R_Analysis/scored_matrix.csv']);
        $this->assertStringContainsString(',-99', $files['SPSS_Stata/spss_data.csv']);
    }

    /**
     * The group appears only when somebody asked for the comparison.
     */
    public function test_group_column(): void {
        $prepare = function ($exam, $userids) {
            $group = $this->getDataGenerator()->create_group(['courseid' => $exam->course->id, 'name' => '=cmd "A"']);
            groups_add_member($group->id, $userids[0]);
        };
        [, , $files] = $this->export(['questions' => 3], ['students' => 12], $prepare, 'groups');
        $this->assertStringContainsString('"\'=cmd ""A"""', $files['jamovi_JASP/tidy_wide_matrix.csv']);
        [, , $files] = $this->export(['questions' => 3], ['students' => 12], $prepare);
        $this->assertStringNotContainsString('cmd', $files['jamovi_JASP/tidy_wide_matrix.csv']);
    }

    /**
     * Single values of a CSV file.
     */
    public function test_csv_values(): void {
        $this->assertSame('', writer::csv(null));
        $this->assertSame('0', writer::csv(-0.000001));
        $this->assertSame('-0.33333', writer::csv(-1 / 3));
        $this->assertSame('1', writer::csv(1.0));
        $this->assertSame('"\'+49, 1"', writer::csv("+49,\n1"));
        $this->assertSame('plain', writer::csv('plain'));
    }

    /**
     * Codes depend on the secret of the site, so nobody can find a student by trying all ids.
     */
    public function test_codes_of_students(): void {
        $this->resetAfterTest();
        $code = settings::pseudonym(42);
        $this->assertMatchesRegularExpression('~^[0-9a-f]{12}$~', $code);
        $this->assertSame($code, settings::pseudonym(42));
        $this->assertNotSame(substr(hash('sha256', '42' . get_site_identifier()), 0, 12), $code);
        set_config('pseudonymsecret', str_repeat('0', 64), 'quiz_psychometrics');
        $this->assertNotSame($code, settings::pseudonym(42));
    }
}
