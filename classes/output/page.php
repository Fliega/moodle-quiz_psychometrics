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
use moodle_url;
use quiz_psychometrics\local\access;
use quiz_psychometrics\local\drift_tracker;
use quiz_psychometrics\local\run_config;
use quiz_psychometrics\local\runner;
use renderer_base;
use stdClass;

/**
 * Frame of the report: filters, key figures, tabs, and the content of the chosen tab.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class page implements \renderable, \templatable {
    /** @var string[] Class of each tab. */
    private const TABS = [
        'questions' => questions_tab::class,
        'curves' => curves_tab::class,
        'simulator' => simulator_tab::class,
        'fairness' => fairness_tab::class,
        'cutscore' => cutscore_tab::class,
        'export' => export_tab::class,
    ];

    /** @var stdClass The quiz. */
    public readonly stdClass $quiz;

    /** @var stdClass|\cm_info The course module. */
    public readonly object $cm;

    /** @var context_module Context of the quiz. */
    public readonly context_module $context;

    /** @var run_config The filters. */
    public readonly run_config $config;

    /** @var int Chosen group, 0 for everybody. */
    public readonly int $groupid;

    /** @var string Chosen tab. */
    public readonly string $tab;

    /** @var stdClass The analysis. */
    public readonly stdClass $run;

    /** @var array|null Stored results without the questions, null before the first calculation. */
    public readonly ?array $result;

    /** @var stdClass[] Result of runner::items(). */
    public readonly array $items;

    /** @var bool Whether the person may see all students of the quiz. */
    public readonly bool $everybody;

    /**
     * Loads the results, and calculates them when that is quick.
     *
     * @param stdClass $quiz
     * @param stdClass|\cm_info $cm
     * @param context_module $context
     * @param int $groupid
     * @param run_config $config
     */
    public function __construct(stdClass $quiz, $cm, context_module $context, int $groupid, run_config $config) {
        $this->quiz = $quiz;
        $this->cm = $cm;
        $this->context = $context;
        $this->groupid = $groupid;
        $this->config = $config;
        $tab = optional_param('tab', 'questions', PARAM_ALPHA);
        $this->tab = isset(self::TABS[$tab]) ? $tab : 'questions';
        $this->run = runner::ensure($quiz, $config);
        $result = $this->run->resultjson ? json_decode($this->run->resultjson, true) : null;
        $this->items = $result ? runner::items((int) $this->run->id) : [];
        if ($result) {
            $totals = drift_tracker::add_findings($this->run, $this->items, $result['summary']['alpha']);
            $result['summary'] = array_merge($result['summary'], $totals);
        }
        $this->result = $result;
        $this->everybody = access::sees_everybody($cm, $context);
    }

    /**
     * Address of the report.
     *
     * @param int $cmid
     * @param string $tab
     * @param run_config|null $config Filters to keep.
     * @return moodle_url
     */
    public static function url(int $cmid, string $tab = 'questions', ?run_config $config = null): moodle_url {
        $url = new moodle_url('/mod/quiz/report.php', ['id' => $cmid, 'mode' => 'psychometrics']);
        if ($tab !== 'questions') {
            $url->param('tab', $tab);
        }
        if ($config && $config->attempts !== 'graded') {
            $url->param('attempts', $config->attempts);
        }
        if ($config && $config->rapidfilter) {
            $url->param('rapid', 1);
        }
        if ($config && $config->dif !== '') {
            $url->param('dif', $config->dif);
        }
        return $url;
    }

    /**
     * Address of a tab with the current filters.
     *
     * @param string|null $tab Null for the current one.
     * @return moodle_url
     */
    public function address(?string $tab = null): moodle_url {
        return self::url((int) $this->cm->id, $tab ?? $this->tab, $this->config);
    }

    /**
     * Parameters of an address as hidden fields of a form.
     *
     * @param moodle_url $url
     * @param string[] $without Names that the form has its own fields for.
     * @return array[]
     */
    public static function hidden_fields(moodle_url $url, array $without = []): array {
        $fields = [];
        foreach (array_diff_key($url->params(), array_flip($without)) as $name => $value) {
            $fields[] = ['name' => $name, 'value' => $value];
        }
        return $fields;
    }

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $status = (int) $this->run->status;
        $waiting = in_array($status, [runner::STATUS_QUEUED, runner::STATUS_RUNNING], true);
        $ready = $this->result && $this->items;
        $data = [
            'filters' => $this->filters(),
            'action' => (new moodle_url('/mod/quiz/report.php'))->out(false),
            'sesskey' => sesskey(),
            'runid' => (int) $this->run->id,
            'waiting' => $waiting,
            'notices' => $this->notices($status),
            'ready' => $ready,
            'refreshfields' => self::hidden_fields($this->address()),
            'updated' => $this->result ? userdate($this->run->timemodified, get_string('strftimedatetimeshort', 'langconfig')) : '',
            'tabs' => $this->tabs(),
            'tablabel' => get_string('tab' . $this->tab, 'quiz_psychometrics'),
        ];
        if ($ready) {
            $data['cards'] = $this->cards();
            $class = self::TABS[$this->tab];
            $data['content'] = $output->render_from_template(
                'quiz_psychometrics/tab_' . $this->tab,
                (new $class($this))->export_for_template($output)
            );
        }
        return $data;
    }

    /**
     * Bar with the filters.
     *
     * @return array
     */
    private function filters(): array {
        $attempts = array_map(fn($value) => [
            'value' => $value,
            'label' => get_string('attempts' . $value, 'quiz_psychometrics'),
            'selected' => $value === $this->config->attempts,
        ], run_config::ATTEMPTS);
        return [
            'fields' => self::hidden_fields($this->address(), ['attempts', 'rapid']),
            'attempts' => $attempts,
            'rapid' => $this->config->rapidfilter,
            'rapidlabel' => get_string('rapidfilter', 'quiz_psychometrics', format_float($this->config->rapidseconds, -1)),
        ];
    }

    /**
     * Links of the tabs.
     *
     * @return array[]
     */
    private function tabs(): array {
        $tabs = [];
        foreach (array_keys(self::TABS) as $tab) {
            if ($tab === 'export' && !has_capability('quiz/psychometrics:export', $this->context)) {
                continue;
            }
            $tabs[] = [
                'name' => get_string('tab' . $tab, 'quiz_psychometrics'),
                'url' => $this->address($tab)->out(false),
                'active' => $tab === $this->tab,
            ];
        }
        return $tabs;
    }

    /**
     * What the reader has to know about the figures.
     *
     * @param int $status
     * @return array[]
     */
    private function notices(int $status): array {
        $notices = [];
        $add = function (string $key, string $type, $a = null) use (&$notices) {
            $notices[] = ['text' => get_string($key, 'quiz_psychometrics', $a), 'type' => $type];
        };
        if ($status === runner::STATUS_FAILED) {
            $add('statusfailed', 'danger');
        } else if ($this->result && !$this->items) {
            $needed = \quiz_psychometrics\local\ctt_calculator::MIN_STUDENTS;
            $nomarks = !$this->run->itemcount && ($this->result['notes']['attempts'] ?? 0) >= $needed;
            $add($nomarks ? 'statusnomarks' : 'statustoofew', 'info', [
                'needed' => $needed,
                'found' => $this->run->itemcount ? $this->result['summary']['n'] : ($this->result['notes']['attempts'] ?? 0),
            ]);
        }
        $notes = $this->result['notes'] ?? [];
        if (!empty($notes['needsgrading'])) {
            $add('noteneedsgrading', 'warning', $notes['needsgrading']);
        }
        if (!empty($notes['rapid'])) {
            $add('noterapid', 'info', $notes['rapid']);
        }
        if (!empty($notes['worker'])) {
            $add('noteworker', 'warning');
        }
        if ($this->items && $this->result['summary']['n'] < 50) {
            $add('notesmall', 'info', $this->result['summary']['n']);
        }
        return $notices;
    }

    /**
     * Key figures.
     *
     * @return array[]
     */
    private function cards(): array {
        $summary = $this->result['summary'];
        $levels = $summary['levels'];
        $health = $summary['health'];
        $alpha = $summary['alpha'];
        $text = fn(string $key, $a = null) => get_string($key, 'quiz_psychometrics', $a);
        $card = fn(string $key, string $value, string $note = '') => [
            'label' => $text($key),
            'help' => $text($key . '_help'),
            'value' => $value,
            'note' => $note,
        ];
        $word = $alpha === null ? '' : ($alpha >= 0.9 ? 'excellent' : ($alpha >= 0.8 ? 'good' : ($alpha >= 0.7 ? 'fair' : 'low')));
        $sd = format::number($summary['sd'], 1);
        $level = $health === null ? 'none' : ($health >= 75 ? 'green' : ($health >= 50 ? 'amber' : 'red'));
        $cards = [
            $card('health', $health === null ? format::number(null) : (string) $health, $text('healthnote', $levels)),
            $card('students', (string) $summary['n'], $text('questionsnote', count($this->items))),
            $card('alpha', format::number($alpha), $word === '' ? '' : $text('alpha' . $word)),
            $card('omega', format::number($summary['omega']), $summary['omega'] === null ? $text('omeganone') : ''),
            $card('sem', format::number($summary['sem'], 1), $text('percentpoints')),
            $card('mean', format::percent($summary['mean'] / 100, 1), $text('sdnote', $sd)),
        ];
        $cards[0]['level'] = $level;
        return $cards;
    }
}
