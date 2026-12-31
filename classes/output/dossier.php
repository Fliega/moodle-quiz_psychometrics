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

namespace quiz_psychometrics\output;

use context_module;
use quiz_psychometrics\local\access;
use quiz_psychometrics\local\adjustment;
use quiz_psychometrics\local\ctt_calculator;
use quiz_psychometrics\local\diagnostic_engine;
use quiz_psychometrics\local\drift_tracker;
use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\runner;
use stdClass;

/**
 * The report for an exam board as a PDF.
 *
 * Texts come from the template audit_dossier. The curves are drawn directly, because TCPDF does not run JavaScript.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dossier {
    /** @var int Lines of a table that are handed to TCPDF at once. Its time grows faster than the length of a table. */
    private const CHUNK = 40;

    /** @var stdClass The quiz. */
    private stdClass $quiz;

    /** @var context_module Context of the quiz. */
    private context_module $context;

    /** @var stdClass The analysis. */
    private stdClass $run;

    /** @var run_config The filters. */
    private run_config $config;

    /** @var array Decoded results. */
    private array $result;

    /** @var \pdf The document. */
    private \pdf $pdf;

    /** @var stdClass[] Rows of runner::items(). */
    private array $items;

    /**
     * Prepares the report.
     *
     * @param stdClass $quiz
     * @param context_module $context
     * @param stdClass $run Row of quiz_psychometrics_runs with results.
     * @param run_config $config
     */
    public function __construct(stdClass $quiz, context_module $context, stdClass $run, run_config $config) {
        $this->quiz = $quiz;
        $this->context = $context;
        $this->run = $run;
        $this->config = $config;
        $this->result = json_decode($run->resultjson, true);
        $this->items = runner::items((int) $run->id);
        $totals = drift_tracker::add_findings($run, $this->items, $this->result['summary']['alpha']);
        $this->result['summary'] = array_merge($this->result['summary'], $totals);
    }

    /**
     * Writes the file.
     *
     * @param string $path
     */
    public function save(string $path): void {
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');
        $this->pdf = new \pdf('P', 'mm', 'A4');
        $this->pdf->SetTitle($this->title());
        $this->pdf->setPrintHeader(false);
        $this->pdf->setFooterMargin(12);
        $this->pdf->SetMargins(18, 18, 18);
        $this->pdf->SetAutoPageBreak(true, 20);
        $this->pdf->SetFont('freesans', '', 9);
        $this->pdf->AddPage();

        $this->write(['overview' => $this->overview()]);
        $histogram = array_values($this->result['summary']['histogram']);
        $this->bars(get_string('curvehistogram', 'quiz_psychometrics'), $histogram);
        if (!empty($this->result['irt'])) {
            $this->curve(get_string('curveinformation', 'quiz_psychometrics'), 'information', null);
            $this->curve(get_string('curveexpected', 'quiz_psychometrics'), 'expected', 100.0);
        }

        $flagged = array_filter($this->items, fn($row) => diagnostic_engine::level($row->flags) !== 'green');
        $this->heading(get_string('dossierfindings', 'quiz_psychometrics'));
        $none = get_string('dossiernofindings', 'quiz_psychometrics');
        $this->write_rows('findings', array_map([$this, 'finding'], $flagged), $none);
        $this->heading(get_string('dossierquestions', 'quiz_psychometrics'));
        $this->pdf->Write(5, get_string('dossierlegend', 'quiz_psychometrics'), '', false, 'L', true);
        $this->write_rows('items', array_map([$this, 'item'], $this->items), '');
        $this->heading(get_string('dossierchanges', 'quiz_psychometrics'));
        $this->write_rows('changes', $this->changes(), get_string('nolog', 'quiz_psychometrics'));
        $this->pdf->Output($path, 'F');
    }

    /**
     * Title of the document, plain text.
     *
     * @return string
     */
    private function title(): string {
        $name = format_string($this->quiz->name, true, ['context' => $this->context, 'escape' => false]);
        return get_string('dossiertitle', 'quiz_psychometrics') . ': ' . $name;
    }

    /**
     * Writes a part of the template.
     *
     * @param array $data
     */
    private function write(array $data): void {
        global $OUTPUT;
        $html = $OUTPUT->render_from_template('quiz_psychometrics/audit_dossier', $data);
        // TCPDF only knows these attributes, which are not allowed in a template any more.
        $html = strtr($html, [
            '<table class="psym-ruled">' => '<table cellpadding="3" border="0.3">',
            '<table>' => '<table cellpadding="3">',
            '<tr>' => '<tr nobr="true">',
        ]);
        $this->pdf->writeHTML($html, true, false, true);
    }

    /**
     * Writes a heading, on the next page when only a few lines are left on this one.
     *
     * @param string $text
     */
    private function heading(string $text): void {
        if ($this->pdf->GetY() > 240) {
            $this->pdf->AddPage();
        }
        $this->pdf->Ln(3);
        $this->pdf->SetFont('freesans', 'B', 12);
        $this->pdf->Write(7, $text, '', false, 'L', true);
        $this->pdf->SetFont('freesans', '', 9);
    }

    /**
     * Writes a table in parts.
     *
     * @param string $section Section of the template.
     * @param array[] $rows
     * @param string $empty Text for no rows.
     */
    private function write_rows(string $section, array $rows, string $empty): void {
        if (!$rows) {
            $this->pdf->Write(6, $empty, '', false, 'L', true);
        }
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $this->write([$section => ['rows' => $chunk]]);
        }
    }

    /**
     * First part: what was analysed, and the key figures.
     *
     * @return array
     */
    private function overview(): array {
        $summary = $this->result['summary'];
        $course = get_course($this->quiz->course);
        $facts = [
            ['dossiercourse', format_string($course->fullname, true, ['context' => $this->context, 'escape' => false])],
            ['dossierdate', userdate(time(), get_string('strftimedatetime', 'langconfig'))],
            ['updatedlabel', userdate($this->run->timemodified, get_string('strftimedatetime', 'langconfig'))],
            ['dossierattempts', get_string('attempts' . $this->config->attempts, 'quiz_psychometrics')
                . ($this->config->rapidfilter
                    ? '; ' . get_string('rapidfilter', 'quiz_psychometrics', format_float($this->config->rapidseconds, -1)) : '')],
            ['dossierengine', get_string('engine' . $this->run->engine, 'quiz_psychometrics')],
        ];
        if ($this->config->groupid) {
            $group = groups_get_group_name($this->config->groupid);
            $facts[] = ['dossiergroup', format_string((string) $group, true, ['context' => $this->context, 'escape' => false])];
        }
        $figures = [
            ['students', (string) $summary['n']],
            ['simk', (string) count($this->items)],
            ['mean', format::percent($summary['mean'] / 100, 1)],
            ['standarddeviation', format::number($summary['sd'], 1)],
            ['alpha', format::number($summary['alpha'], 3)],
            ['omega', format::number($summary['omega'], 3)],
            ['sem', format::number($summary['sem'], 1)],
            ['health', (string) ($summary['health'] ?? "\u{2013}")],
        ];
        $lines = fn($list) => array_map(
            fn($line) => ['label' => get_string($line[0], 'quiz_psychometrics'), 'value' => $line[1]],
            $list
        );
        return [
            'title' => $this->title(),
            'facts' => $lines($facts),
            'figures' => $lines($figures),
            'groups' => $this->groups(),
            'hasgroups' => !empty($this->result['dif']['sizes']),
        ];
    }

    /**
     * Sizes of the compared groups, without very small ones.
     *
     * @return array[]
     */
    private function groups(): array {
        $sizes = array_filter($this->result['dif']['sizes'] ?? [], fn($size) => $size >= ctt_calculator::MIN_STUDENTS);
        return array_map(fn($name) => ['name' => (string) $name, 'size' => $sizes[$name]], array_keys($sizes));
    }

    /**
     * A question with its findings in words.
     *
     * @param stdClass $row
     * @return array
     */
    private function finding(stdClass $row): array {
        return [
            'slot' => (int) $row->slot,
            'name' => format::name($row->item, $this->context),
            'flags' => format::flags($row->flags, $row->item),
        ];
    }

    /**
     * A question with its figures.
     *
     * @param stdClass $row
     * @return array
     */
    private function item(stdClass $row): array {
        return [
            'slot' => (int) $row->slot,
            'name' => format::name($row->item, $this->context),
            'responses' => (int) $row->responses,
            'facility' => format::percent($row->facility),
            'pbis' => format::number($row->pbis),
            'alphadel' => format::number($row->alphadel),
            'irta' => format::number($row->irta),
            'irtb' => format::number($row->irtb),
            'level' => get_string('level' . diagnostic_engine::level($row->flags), 'quiz_psychometrics'),
        ];
    }

    /**
     * Log of the changes, for people who may see the whole quiz.
     *
     * @return array[]
     */
    private function changes(): array {
        global $DB;
        $cm = get_coursemodule_from_instance('quiz', $this->quiz->id, $this->quiz->course, false, MUST_EXIST);
        if (!access::sees_everybody($cm, $this->context)) {
            return [];
        }
        $states = ['actionqueued', 'actionrunning', 'actiondone', 'actionfailed'];
        $changes = [];
        foreach (adjustment::log((int) $this->quiz->id) as $action) {
            $user = $DB->get_record('user', ['id' => $action->userid]);
            $changes[] = [
                'time' => userdate($action->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                'user' => $user ? fullname($user) : get_string('unknownuser'),
                'text' => simulator_tab::describe($action),
                'state' => get_string($states[(int) $action->status], 'quiz_psychometrics'),
            ];
        }
        return $changes;
    }

    /**
     * Draws the frame of a chart.
     *
     * @param string $title
     * @param string $low Label at the left end.
     * @param string $high Label at the right end.
     * @param string $top Label at the upper end.
     * @return float[] Left, top, width and height of the area for the data.
     */
    private function frame(string $title, string $low, string $high, string $top): array {
        if ($this->pdf->GetY() > 215) {
            $this->pdf->AddPage();
        }
        $this->pdf->Ln(2);
        $this->pdf->SetFont('freesans', 'B', 10);
        $this->pdf->Write(6, $title, '', false, 'L', true);
        $this->pdf->SetFont('freesans', '', 8);
        $area = [28.0, $this->pdf->GetY() + 2, 160.0, 42.0];
        $this->pdf->SetDrawColor(150, 150, 150);
        $this->pdf->SetLineWidth(0.2);
        $this->pdf->Line($area[0], $area[1] + $area[3], $area[0] + $area[2], $area[1] + $area[3]);
        $this->pdf->Text($area[0] - 1, $area[1] + $area[3] + 0.5, $low);
        $this->pdf->Text($area[0] + $area[2] - 8, $area[1] + $area[3] + 0.5, $high);
        $this->pdf->Text(17, $area[1] - 1, $top);
        $this->pdf->Text(17, $area[1] + $area[3] - 4, '0');
        return $area;
    }

    /**
     * Draws the distribution of the results in steps of 5 percent.
     *
     * @param string $title
     * @param int[] $histogram Students for each percent from 0 to 100.
     */
    private function bars(string $title, array $histogram): void {
        $bins = array_fill(0, 20, 0);
        foreach ($histogram as $percent => $count) {
            $bins[min(19, intdiv($percent, 5))] += $count;
        }
        $max = max(1, max($bins));
        [$x, $y, $width, $height] = $this->frame($title, '0%', '100%', (string) $max);
        $this->pdf->SetFillColor(37, 125, 224);
        foreach ($bins as $bin => $count) {
            if ($count) {
                $size = $count / $max * $height;
                $this->pdf->Rect($x + $bin * $width / 20 + 0.4, $y + $height - $size, $width / 20 - 0.8, $size, 'F');
            }
        }
        $this->end_chart($y + $height);
    }

    /**
     * Draws a curve of the model.
     *
     * @param string $title
     * @param string $key information or expected.
     * @param float|null $max Upper end of the axis, null for the highest value.
     */
    private function curve(string $title, string $key, ?float $max): void {
        $theta = $this->result['irt']['theta'];
        $values = $this->result['irt'][$key];
        $max ??= max(0.01, max($values));
        $label = $key === 'expected' ? '100%' : format::number($max, 1);
        [$x, $y, $width, $height] = $this->frame($title, format::number($theta[0], 0), format::number(end($theta), 0), $label);
        $points = [];
        foreach ($values as $i => $value) {
            $points[] = $x + $i / (count($values) - 1) * $width;
            $points[] = $y + $height - max(0, min(1, $value / $max)) * $height;
        }
        $style = ['width' => 0.6, 'color' => [37, 125, 224]];
        $this->pdf->PolyLine($points, 'D', ['all' => $style]);
        $this->end_chart($y + $height);
    }

    /**
     * Moves below a chart.
     *
     * @param float $bottom
     */
    private function end_chart(float $bottom): void {
        $this->pdf->SetY($bottom + 7);
        $this->pdf->SetFont('freesans', '', 9);
    }
}
