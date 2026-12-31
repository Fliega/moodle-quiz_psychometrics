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
use quiz_psychometrics\local\drift_tracker;
use quiz_psychometrics\local\item;
use renderer_base;
use stdClass;

/**
 * One question in depth: options, curves, groups and earlier quizzes.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class item_details implements \renderable, \templatable {
    /** @var stdClass The analysis. */
    private stdClass $run;

    /** @var stdClass The quiz. */
    private stdClass $quiz;

    /** @var stdClass Row of runner::items(). */
    private stdClass $row;

    /** @var bool Whether the history may be shown. */
    private bool $everybody;

    /** @var context_module Context of the quiz. */
    private context_module $context;

    /**
     * Prepares the output.
     *
     * @param stdClass $run
     * @param stdClass $quiz
     * @param stdClass $row
     * @param bool $everybody
     * @param context_module $context
     */
    public function __construct(stdClass $run, stdClass $quiz, stdClass $row, bool $everybody, context_module $context) {
        $this->run = $run;
        $this->quiz = $quiz;
        $this->row = $row;
        $this->everybody = $everybody;
        $this->context = $context;
    }

    /**
     * Title of the dialogue, plain text.
     *
     * @return string
     */
    public function title(): string {
        return get_string('questiontitle', 'quiz_psychometrics', [
            'slot' => $this->row->slot,
            'name' => format::name($this->row->item, $this->context),
        ]);
    }

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $row = $this->row;
        $history = $this->everybody && $row->entryid ? $this->history() : [];
        drift_tracker::add_findings($this->run, [$row], null);
        $irt = $row->details['irt'] ?? null;
        return [
            'flags' => format::flags($row->flags, $row->item),
            'facts' => $this->facts(),
            'options' => $this->options(),
            'hasoptions' => !empty($row->details['options']),
            'fewstudents' => empty($row->details['options']) && $row->item->options,
            'omitted' => (int) $row->details['omitted'],
            'curve' => $irt ? $this->curve($irt) : null,
            'optioncurves' => !empty($irt['options']) ? $this->option_curves($irt['options']) : null,
            'groups' => $this->groups(),
            'hasgroups' => !empty($row->details['dif']),
            'history' => $history,
            'hashistory' => count($history) > 1,
        ];
    }

    /**
     * Figures at the top.
     *
     * @return array[]
     */
    private function facts(): array {
        $row = $this->row;
        $facts = [
            ['facility', format::percent($row->facility)],
            ['pbis', format::number($row->pbis)],
            ['alphadel', format::number($row->alphadel)],
            ['responses', (string) $row->responses],
        ];
        if ($row->irta !== null) {
            $facts[] = ['irta', format::number($row->irta)];
            $facts[] = ['irtb', format::number($row->irtb)];
        }
        return array_map(fn($fact) => [
            'label' => get_string($fact[0], 'quiz_psychometrics'),
            'value' => $fact[1],
        ], $facts);
    }

    /**
     * Table of the options. The bars are the share of the best and the weakest students.
     *
     * @return array[]
     */
    private function options(): array {
        $options = [];
        foreach ($this->row->details['options'] as $number => $figures) {
            $option = $this->row->item->options[$number];
            $options[] = [
                'letter' => item::letter($number),
                'label' => $option['label'] === '' ? get_string('optionwithouttext', 'quiz_psychometrics') : $option['label'],
                'right' => $option['fraction'] > 0.999,
                'partly' => $option['fraction'] > 0 && $option['fraction'] <= 0.999,
                'share' => format::percent($figures['share']),
                'top' => format::percent($figures['top']),
                'bottom' => format::percent($figures['bottom']),
                'topwidth' => (int) round(100 * ($figures['top'] ?? 0)),
                'bottomwidth' => (int) round(100 * ($figures['bottom'] ?? 0)),
                'pbis' => format::number($figures['pbis']),
            ];
        }
        return $options;
    }

    /**
     * Item characteristic curve.
     *
     * @param array $irt
     * @return array
     */
    private function curve(array $irt): array {
        $theta = json_decode($this->run->resultjson, true)['irt']['theta'];
        $series = [['label' => get_string('expectedscore', 'quiz_psychometrics'), 'data' => self::hundred($irt['score'])]];
        return format::chart(get_string('curveitem', 'quiz_psychometrics'), $theta, $series, [
            'kind' => 'line',
            'xlabel' => get_string('ability', 'quiz_psychometrics'),
            'ylabel' => get_string('shareofmarks', 'quiz_psychometrics'),
            'ymin' => 0,
            'ymax' => 100,
        ]);
    }

    /**
     * Curves of the options from the nominal response model.
     *
     * @param array $curves
     * @return array
     */
    private function option_curves(array $curves): array {
        $theta = json_decode($this->run->resultjson, true)['irt']['theta'];
        $series = [];
        foreach ($curves as $number => $curve) {
            // More lines than colours cannot be told apart. The options after the eighth are in the table.
            if ($curve !== null && count($series) < 8) {
                $right = $this->row->item->options[$number]['fraction'] > 0.999;
                $label = item::letter($number);
                $series[] = [
                    'label' => $right ? get_string('optionright', 'quiz_psychometrics', $label) : $label,
                    'data' => self::hundred($curve),
                    'slot' => $number,
                    'bold' => $right,
                ];
            }
        }
        return format::chart(get_string('curveoptions', 'quiz_psychometrics'), $theta, $series, [
            'kind' => 'line',
            'xlabel' => get_string('ability', 'quiz_psychometrics'),
            'ylabel' => get_string('shareofstudents', 'quiz_psychometrics'),
            'ymin' => 0,
            'ymax' => 100,
        ]);
    }

    /**
     * Shares as percentages with one decimal.
     *
     * @param float[] $values
     * @return float[]
     */
    private static function hundred(array $values): array {
        return array_map(fn($value) => round($value * 100, 1), $values);
    }

    /**
     * Group comparisons.
     *
     * @return array[]
     */
    private function groups(): array {
        return array_map(fn($test) => [
            'group' => $test['group'],
            'delta' => format::number($test['delta']),
            'p' => format::probability($test['p']),
            'class' => get_string('difclass' . strtolower($test['class']), 'quiz_psychometrics'),
        ], $this->row->details['dif'] ?? []);
    }

    /**
     * Results in other quizzes. A quiz the person may not look into appears without its name.
     *
     * @return array[]
     */
    private function history(): array {
        global $DB;
        $list = drift_tracker::history([(int) $this->row->entryid])[(int) $this->row->entryid] ?? [];
        $result = [];
        foreach (array_slice($list, -20) as $entry) {
            $name = '';
            $cm = get_coursemodule_from_instance('quiz', $entry->quizid, $entry->courseid);
            if ($cm) {
                $context = context_module::instance($cm->id);
                $visible = has_capability('mod/quiz:viewreports', $context) && has_capability('quiz/psychometrics:view', $context)
                    && can_access_course(get_course($cm->course));
                $name = $visible ? format_string($cm->name, true, ['context' => $context, 'escape' => false]) : '';
            }
            $result[] = [
                'quiz' => $name === '' ? get_string('otherquiz', 'quiz_psychometrics') : $name,
                'current' => (int) $entry->quizid === (int) $this->quiz->id,
                'time' => userdate($entry->timerecorded, get_string('strftimedate', 'langconfig')),
                'responses' => $entry->responses,
                'facility' => format::percent($entry->facility),
                'pbis' => format::number($entry->pbis),
            ];
        }
        return $result;
    }
}
