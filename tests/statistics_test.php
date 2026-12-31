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

use quiz_psychometrics\local\ctt_calculator;
use quiz_psychometrics\local\cutscore;
use quiz_psychometrics\local\diagnostic_engine;
use quiz_psychometrics\local\drift_tracker;
use quiz_psychometrics\local\item;
use quiz_psychometrics\local\numbers;
use quiz_psychometrics\local\spool;

#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\ctt_calculator::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\numbers::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\diagnostic_engine::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\cutscore::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\drift_tracker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\item::class)]
/**
 * Tests for the formulas and for the findings that follow from them.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_psychometrics\local\ctt_calculator
 * @covers     \quiz_psychometrics\local\numbers
 * @covers     \quiz_psychometrics\local\diagnostic_engine
 * @covers     \quiz_psychometrics\local\cutscore
 * @covers     \quiz_psychometrics\local\drift_tracker
 * @covers     \quiz_psychometrics\local\item
 */
final class statistics_test extends \advanced_testcase {
    #[\PHPUnit\Framework\Attributes\DataProvider('reference_provider')]
    /**
     * PHP and the Python worker must give the same figures, else results would jump when a worker is added.
     *
     * @dataProvider reference_provider
     * @param string $case
     */
    public function test_php_equals_worker(string $case): void {
        $data = json_decode(file_get_contents(__DIR__ . '/fixtures/reference.json'), true)[$case];
        $items = array_map(fn($row) => item::from_array([
            'maxmark' => (float) $row['max'],
            'single' => $row['single'],
            'options' => array_map(fn($fraction) => ['key' => '', 'label' => '', 'fraction' => $fraction], $row['fractions']),
        ]), $data['items']);
        $spool = new spool($items);
        foreach ($data['rows'] as $row) {
            $spool->add($row + ['id' => '', 't' => 0]);
        }
        $spool->close();
        $result = (new ctt_calculator($spool))->run();
        $this->compare($data['result']['summary'], $result['summary'], 'summary');
        $this->compare($data['result']['items'], $result['items'], 'items');
        // The second test for group differences only exists in the worker.
        foreach ($data['result']['dif']['items'] as &$tests) {
            foreach ($tests as &$test) {
                unset($test['logistic']);
            }
        }
        $this->compare($data['result']['dif'], $result['dif'], 'dif');
        $this->assertNotNull($result['summary']['omega']);
        $this->assertNotEmpty($result['dif']['items']);
    }

    /**
     * Cases of the reference file.
     *
     * @return array[]
     */
    public static function reference_provider(): array {
        return ['complete' => ['complete'], 'sparse' => ['sparse']];
    }

    /**
     * Compares two nested results.
     *
     * @param mixed $expected
     * @param mixed $actual
     * @param string $path Shown when they differ.
     */
    private function compare($expected, $actual, string $path): void {
        if (is_array($expected)) {
            $this->assertIsArray($actual, $path);
            foreach ($expected as $key => $value) {
                $this->assertArrayHasKey($key, $actual, $path);
                $this->compare($value, $actual[$key], "$path/$key");
            }
        } else if (is_float($expected) || is_int($expected)) {
            $this->assertEqualsWithDelta($expected, $actual, 0.0001, $path);
        } else {
            $this->assertSame($expected, $actual, $path);
        }
    }

    /**
     * Too few students, no questions and questions without differences do not end in an error.
     */
    public function test_edges(): void {
        $result = $this->calculate([[1, 0], [0, 1]]);
        $this->assertNull($result['summary']['alpha']);
        $this->assertSame([], $result['items']);
        $this->assertSame([], $this->calculate([])['items']);

        $result = $this->calculate(array_fill(0, 12, [1, 1, 1]));
        $this->assertNull($result['summary']['alpha']);
        $this->assertNull($result['items'][0]['pbis']);
        $this->assertEqualsWithDelta(100, $result['summary']['mean'], 0.001);
        $this->assertSame(12, $result['summary']['histogram'][100]);
    }

    /**
     * Calculates a small table.
     *
     * @param array[] $table
     * @return array
     */
    private function calculate(array $table): array {
        $items = array_map(fn() => new item(), $table[0] ?? []);
        $spool = new spool($items);
        foreach ($table as $marks) {
            $spool->add(['id' => '', 'g' => null, 't' => 0, 'x' => $marks, 'o' => array_fill(0, count($marks), null)]);
        }
        $spool->close();
        return (new ctt_calculator($spool))->run();
    }

    /**
     * Values from statistical tables.
     */
    public function test_probabilities(): void {
        $this->assertEqualsWithDelta(0.05, numbers::normal_p(1.959964), 0.0001);
        $this->assertEqualsWithDelta(0.01, numbers::chi_square_p(6.6349), 0.0001);
        $this->assertEqualsWithDelta(1.0, numbers::chi_square_p(0), 0.0001);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('flags_provider')]
    /**
     * Each rule of the traffic lights.
     *
     * @dataProvider flags_provider
     * @param string[] $expected
     * @param string $level
     * @param array $figures
     * @param array[] $dif
     */
    public function test_flags(array $expected, string $level, array $figures, array $dif = []): void {
        $item = item::from_array(['options' => [
            ['key' => 'a', 'label' => 'A', 'fraction' => 1.0],
            ['key' => 'b', 'label' => 'B', 'fraction' => 0.0],
            ['key' => 'c', 'label' => 'C', 'fraction' => 0.0],
        ]]);
        $options = [];
        foreach ($figures['options'] ?? [[0.6, 0.8, 0.4], [0.2, 0.1, -0.2], [0.2, 0.1, -0.2]] as [$share, $top, $pbis]) {
            $options[] = ['share' => $share, 'top' => $top, 'bottom' => 0.3, 'pbis' => $pbis];
        }
        $flags = diagnostic_engine::flags($item, ['options' => $options] + $figures, $dif);
        $this->assertSame($expected, array_column($flags, 'flag'));
        $this->assertSame($level, diagnostic_engine::level($flags));
    }

    /**
     * Figures and the findings they must lead to.
     *
     * @return array[]
     */
    public static function flags_provider(): array {
        $rival = [[0.2, 0.1, -0.18], [0.6, 0.8, 0.35], [0.2, 0.1, -0.2]];
        $split = [[0.4, 0.5, 0.1], [0.4, 0.42, 0.05], [0.2, 0.08, -0.1]];
        $dead = [[0.6, 0.8, 0.4], [0.37, 0.1, -0.3], [0.03, 0.0, -0.1]];
        return [
            'healthy' => [['healthy'], 'green', ['pbis' => 0.4, 'facility' => 0.6]],
            'acceptable' => [['acceptable'], 'green', ['pbis' => 0.2, 'facility' => 0.6]],
            'wrong key' => [['checkkey'], 'red', ['pbis' => -0.18, 'facility' => 0.2, 'options' => $rival]],
            'negative without rival' => [['negative'], 'red', ['pbis' => -0.1, 'facility' => 0.6]],
            'ambiguous' => [['ambiguous'], 'red', ['pbis' => 0.1, 'facility' => 0.4, 'options' => $split]],
            'weak' => [['weak'], 'amber', ['pbis' => 0.1, 'facility' => 0.6]],
            'dead option' => [['deaddistractor'], 'amber', ['pbis' => 0.4, 'facility' => 0.6, 'options' => $dead]],
            'too easy' => [['extreme'], 'amber', ['pbis' => 0.3, 'facility' => 0.97]],
            'too hard' => [['extreme'], 'amber', ['pbis' => 0.3, 'facility' => 0.1]],
            'limit is not too easy' => [['acceptable'], 'green', ['pbis' => 0.3, 'facility' => 0.95]],
            'no differences' => [['novariance', 'extreme'], 'amber', ['pbis' => null, 'facility' => 1.0]],
            'bias' => [['bias'], 'red', ['pbis' => 0.4, 'facility' => 0.6], [['class' => 'C', 'group' => 'B']]],
            'small difference' => [['healthy'], 'green', ['pbis' => 0.4, 'facility' => 0.6], [['class' => 'B', 'group' => 'B']]],
        ];
    }

    /**
     * Health of the whole quiz.
     */
    public function test_health(): void {
        $this->assertSame(100, diagnostic_engine::health(0.95, ['green', 'green']));
        $this->assertSame(0, diagnostic_engine::health(0.3, ['red']));
        $this->assertSame(62, diagnostic_engine::health(0.7, ['green', 'amber']));
        $this->assertSame(99, diagnostic_engine::health(0.95, array_merge(array_fill(0, 298, 'green'), ['red', 'red'])));
        $this->assertNull(diagnostic_engine::health(null, ['green']));
    }

    /**
     * The example of a leaked question: from 52 to 91 percent while the discrimination collapses.
     */
    public function test_drift(): void {
        $row = fn($facility, $pbis, $n = 100) => (object) ['facility' => $facility, 'pbis' => $pbis, 'responses' => $n];
        $finding = drift_tracker::compare([$row(0.50, 0.42), $row(0.54, 0.38)], $row(0.91, 0.08));
        $this->assertSame('leak', $finding['flag']);
        $this->assertEqualsWithDelta(0.52, $finding['before'], 0.001);
        $this->assertSame('drift', drift_tracker::compare([$row(0.52, 0.40)], $row(0.91, 0.39))['flag']);
        $this->assertSame('drift', drift_tracker::compare([$row(0.80, 0.40)], $row(0.45, 0.10))['flag']);
        $this->assertNull(drift_tracker::compare([$row(0.52, 0.40)], $row(0.60, 0.10)));
        // With few students, a large difference can be chance.
        $this->assertNull(drift_tracker::compare([$row(0.52, 0.40, 8)], $row(0.80, 0.10, 8)));
    }

    /**
     * Number of students who pass, and the ability at the pass mark.
     */
    public function test_pass_mark(): void {
        $histogram = array_fill(0, 101, 0);
        $histogram[40] = 10;
        $histogram[49] = 5;
        $histogram[50] = 5;
        $histogram[80] = 20;
        $result = ['summary' => ['n' => 40, 'sem' => 3.0, 'histogram' => $histogram], 'irt' => [
            'theta' => [-1, 0, 1], 'expected' => [20, 50, 90], 'information' => [2, 4, 2],
        ]];
        $effect = cutscore::evaluate($result, 50.0);
        $this->assertSame(25, $effect['passed']);
        $this->assertEqualsWithDelta(62.5, $effect['share'], 0.001);
        $this->assertSame(10, $effect['near']);
        $this->assertEqualsWithDelta(0.0, $effect['theta'], 0.001);
        $this->assertEqualsWithDelta(0.5, $effect['thetasem'], 0.001);
        $this->assertNull(cutscore::evaluate($result, 10.0)['theta']);
    }

    /**
     * Letters of the options.
     */
    public function test_letters(): void {
        $this->assertSame(['A', 'Z', 'AA', 'AB'], array_map([item::class, 'letter'], [0, 25, 26, 27]));
    }
}
