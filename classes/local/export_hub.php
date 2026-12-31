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

namespace quiz_psychometrics\local;

use context_module;
use quiz_psychometrics\local\export\jamovi_writer;
use quiz_psychometrics\local\export\r_writer;
use quiz_psychometrics\local\export\raw_writer;
use quiz_psychometrics\local\export\spss_writer;
use quiz_psychometrics\local\export\winsteps_writer;
use quiz_psychometrics\output\dossier;
use stdClass;

/**
 * Builds the ZIP file with the data for other statistics programs.
 *
 * The answers are read once. Each writer gets every student and writes straight to its files, so the memory does not grow with
 * the number of students.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class export_hub {
    /** @var stdClass The quiz. */
    private stdClass $quiz;

    /** @var context_module Context of the quiz. */
    private context_module $context;

    /** @var run_config The filters. */
    private run_config $config;

    /**
     * Prepares an export.
     *
     * @param stdClass $quiz
     * @param context_module $context
     * @param run_config $config
     */
    public function __construct(stdClass $quiz, context_module $context, run_config $config) {
        $this->quiz = $quiz;
        $this->context = $context;
        $this->config = $config;
    }

    /**
     * Sends the file to the browser.
     *
     * @param bool $onlyreport Only the PDF report instead of everything.
     */
    public function send(bool $onlyreport): void {
        \core\session\manager::write_close();
        \core_php_time_limit::raise(HOURSECS);
        raise_memory_limit(MEMORY_EXTRA);
        $run = runner::ensure($this->quiz, $this->config);
        if (!$run->resultjson || !$run->itemcount) {
            throw new \moodle_exception('exportnone', 'quiz_psychometrics');
        }
        $name = clean_filename(format_string($this->quiz->name, true, ['context' => $this->context, 'escape' => false]));
        $folder = make_request_directory();
        if ($onlyreport) {
            $file = $folder . '/report.pdf';
            (new dossier($this->quiz, $this->context, $run, $this->config))->save($file);
            send_temp_file($file, $name . '_report.pdf');
        }
        send_temp_file($this->build($run), $name . '_psychometric_suite.zip');
    }

    /**
     * Builds the ZIP file.
     *
     * @param stdClass $run Row of quiz_psychometrics_runs with results.
     * @return string Path.
     */
    public function build(stdClass $run): string {
        $folder = make_request_directory();
        $spool = (new data_normalizer($this->quiz, $this->config))->run();
        $codes = self::codes($spool->items);
        $title = format_string($this->quiz->name, true, ['context' => $this->context, 'escape' => false]);
        $files = $writers = [];
        foreach ([r_writer::class, spss_writer::class, jamovi_writer::class, winsteps_writer::class, raw_writer::class] as $class) {
            $writers[] = new $class($folder, $spool, $codes, $title);
        }
        foreach ($spool->rows() as $row) {
            foreach ($writers as $writer) {
                $writer->add($row);
            }
        }
        foreach ($writers as $writer) {
            $files += $writer->finish();
        }
        $files['Audit_Dossier/Exam_Report.pdf'] = $folder . '/Exam_Report.pdf';
        (new dossier($this->quiz, $this->context, $run, $this->config))->save($files['Audit_Dossier/Exam_Report.pdf']);

        $archive = $folder . '/suite.zip';
        self::pack($files, $archive);
        return $archive;
    }

    /**
     * Writes the ZIP file.
     *
     * The packer of Moodle always compresses as much as possible. For the answers of a large quiz that takes ten times as long
     * as everything else together, so the level is set here.
     *
     * @param string[] $files Path by name in the ZIP file.
     * @param string $archive
     */
    private static function pack(array $files, string $archive): void {
        $zip = new \ZipArchive();
        $done = $zip->open($archive, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true;
        foreach ($files as $name => $path) {
            $done = $done && $zip->addFile($path, $name) && $zip->setCompressionName($name, \ZipArchive::CM_DEFLATE, 4);
        }
        if (!$done || !$zip->close()) {
            throw new \moodle_exception('cannotcreatezip', 'error');
        }
    }

    /**
     * Name of the column of each question. It is built from the question bank entry, so that it is the same in every quiz.
     *
     * @param item[] $items
     * @return string[]
     */
    public static function codes(array $items): array {
        return array_map(fn($item) => $item->entryid ? 'Q_' . $item->entryid : 'D_' . $item->questionid, $items);
    }
}
