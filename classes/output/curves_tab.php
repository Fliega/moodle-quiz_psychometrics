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

use quiz_psychometrics\local\worker_client;
use renderer_base;

/**
 * Distribution of the results, and the curves of the item response model.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class curves_tab extends tab {
    /** @var int Width of a bar in percentage points. */
    private const BIN = 5;

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $irt = $this->page->result['irt'] ?? null;
        $data = ['histogram' => $this->histogram(), 'irt' => (bool) $irt];
        if (!$irt) {
            $few = $this->page->result['summary']['n'] < worker_client::MIN_IRT;
            $data['reason'] = get_string(
                $few ? 'noirtfew' : (worker_client::is_available() ? 'noirtproblem' : 'noirtworker'),
                'quiz_psychometrics',
                worker_client::MIN_IRT
            );
            return $data;
        }
        $ability = get_string('ability', 'quiz_psychometrics');
        $data['model'] = get_string('model', 'quiz_psychometrics', [
            'model' => $irt['model'],
            'calibrated' => $irt['calibrated'],
            'total' => count($this->page->items),
        ]);
        $data['notconverged'] = empty($irt['converged']);
        $data['information'] = format::chart(
            get_string('curveinformation', 'quiz_psychometrics'),
            $irt['theta'],
            [['label' => get_string('information', 'quiz_psychometrics'), 'data' => self::rounded($irt['information'])]],
            ['kind' => 'line', 'xlabel' => $ability, 'ylabel' => get_string('information', 'quiz_psychometrics'), 'ymin' => 0]
        );
        $data['expected'] = format::chart(
            get_string('curveexpected', 'quiz_psychometrics'),
            $irt['theta'],
            [['label' => get_string('expectedresult', 'quiz_psychometrics'), 'data' => self::rounded($irt['expected'])]],
            [
                'kind' => 'line',
                'xlabel' => $ability,
                'ylabel' => get_string('expectedresult', 'quiz_psychometrics'),
                'ymin' => 0,
                'ymax' => 100,
            ]
        );
        $best = array_keys($irt['information'], max($irt['information']))[0];
        $data['peak'] = get_string('informationpeak', 'quiz_psychometrics', format::number($irt['theta'][$best], 1));
        return $data;
    }

    /**
     * Rounds the points of a curve, which makes the page smaller.
     *
     * @param float[] $values
     * @return float[]
     */
    private static function rounded(array $values): array {
        return array_map(fn($value) => round($value, 2), $values);
    }

    /**
     * Number of students by result. 100 percent belongs to the last bar.
     *
     * @return array
     */
    private function histogram(): array {
        $bins = array_fill(0, intdiv(100, self::BIN), 0);
        foreach ($this->page->result['summary']['histogram'] as $percent => $count) {
            $bins[min(count($bins) - 1, intdiv($percent, self::BIN))] += $count;
        }
        $labels = array_map(
            fn($bin) => $bin * self::BIN . "\u{2013}" . ($bin === count($bins) - 1 ? 100 : ($bin + 1) * self::BIN - 1),
            array_keys($bins)
        );
        return format::chart(
            get_string('curvehistogram', 'quiz_psychometrics'),
            $labels,
            [['label' => get_string('students', 'quiz_psychometrics'), 'data' => $bins]],
            [
                'kind' => 'bar',
                'xlabel' => get_string('resultpercent', 'quiz_psychometrics'),
                'ylabel' => get_string('students', 'quiz_psychometrics'),
                'ymin' => 0,
            ]
        );
    }
}
