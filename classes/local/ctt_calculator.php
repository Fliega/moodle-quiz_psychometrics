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

/**
 * Classical test theory in PHP: difficulty, discrimination, reliability, options and group comparison.
 *
 * All formulas work with questions that only some students saw. For a quiz where everybody got the same questions they give
 * the textbook values. The Python worker returns the same structure, and the tests compare both.
 *
 * The rows are read three times: for the means, for everything that needs the means, and for the covariances behind omega.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ctt_calculator {
    /** @var int Smallest number of students for any figure. */
    public const MIN_STUDENTS = 10;

    /** @var int Smallest number of students for option statistics. */
    public const MIN_OPTIONS = 20;

    /** @var int Smallest number of students in each compared group. */
    public const MIN_GROUP = 50;

    /** @var float Share of the students in the upper and lower group. */
    private const EXTREME = 0.27;

    /** @var int Upper limit for students times questions squared, above which omega is left to the worker. */
    private const OMEGA_LIMIT = 200000000;

    /** @var int Intervals of equal ability in the group comparison. */
    private const STRATA = 10;

    /** @var int Groups that are compared with the largest one. */
    private const MAX_GROUPS = 5;

    /** @var spool The answers. */
    private spool $spool;

    /** @var int Number of questions. */
    private int $count;

    /** @var float[] Marks of each question. */
    private array $max;

    /** @var float[] Percentage reached by each student, in the order of the rows. */
    private array $percent = [];

    /** @var array[] Sums of each question from the first pass. */
    private array $sums = [];

    /**
     * Prepares the calculation.
     *
     * @param spool $spool
     */
    public function __construct(spool $spool) {
        $this->spool = $spool;
        $this->count = count($spool->items);
        $this->max = array_map(fn($item) => $item->maxmark, $spool->items);
    }

    /**
     * Calculates everything.
     *
     * @return array With the keys summary, items and dif. Items are in the order of the spool.
     */
    public function run(): array {
        $this->first_pass();
        $students = count($this->percent);
        $summary = ['n' => $students, 'k' => $this->count, 'alpha' => null, 'omega' => null, 'sem' => null, 'mean' => null,
            'sd' => null, 'histogram' => array_fill(0, 101, 0), 'length' => null];
        if ($students < self::MIN_STUDENTS || !$this->count) {
            return ['summary' => $summary, 'items' => [], 'dif' => null];
        }
        foreach ($this->percent as $value) {
            $summary['histogram'][(int) max(0, min(100, floor($value + 1e-9)))]++;
        }
        $mean = array_sum($this->percent) / $students;
        $square = array_sum(array_map(fn($value) => ($value - $mean) ** 2, $this->percent));
        $summary['mean'] = $mean;
        $summary['sd'] = sqrt($square / ($students - 1));
        $summary['length'] = array_sum(array_column($this->sums, 'n')) / $students;

        [$items, $reliability] = $this->second_pass($summary['length']);
        $summary['alpha'] = $reliability;
        if ($reliability !== null) {
            $summary['sem'] = $summary['sd'] * sqrt(max(0, 1 - $reliability));
        }
        $summary['omega'] = $this->omega();
        return ['summary' => $summary, 'items' => $items, 'dif' => $this->compare_groups()];
    }

    /**
     * First pass: result of each student and mean of each question.
     */
    private function first_pass(): void {
        $this->sums = array_fill(0, $this->count, ['n' => 0, 'sum' => 0.0, 'square' => 0.0]);
        foreach ($this->spool->rows() as $row) {
            $earned = 0.0;
            $possible = 0.0;
            foreach ($row['x'] as $j => $x) {
                if ($x === null) {
                    continue;
                }
                $this->sums[$j]['n']++;
                $this->sums[$j]['sum'] += $x;
                $this->sums[$j]['square'] += $x * $x;
                $earned += $x * $this->max[$j];
                $possible += $this->max[$j];
            }
            $this->percent[] = $possible > 0 ? $earned / $possible * 100 : 0.0;
        }
    }

    /**
     * Second pass: everything that relates a question to the rest of the quiz.
     *
     * Alpha is written with the average variance v and the average covariance c of the questions and the length k:
     * alpha = k * c / (v + (k - 1) * c). Both averages follow from the sum S of the centred marks of a student, because the
     * products of all pairs are S squared minus the squares. That needs no matrix and works when the questions differ
     * between students.
     *
     * @param float $length Questions per student.
     * @return array Items and alpha.
     */
    private function second_pass(float $length): array {
        $sorted = $this->percent;
        sort($sorted);
        $extreme = max(1, (int) round(count($sorted) * self::EXTREME));
        $lower = $sorted[$extreme - 1];
        $upper = $sorted[count($sorted) - $extreme];
        $apart = $upper > $lower;

        $means = array_map(fn($sum) => $sum['n'] ? $sum['sum'] / $sum['n'] : 0.0, $this->sums);
        $empty = ['n' => 0, 'x' => 0.0, 'y' => 0.0, 'xx' => 0.0, 'yy' => 0.0, 'xy' => 0.0, 'top' => 0, 'bottom' => 0,
            'omitted' => 0, 'options' => []];
        $work = array_fill(0, $this->count, $empty);
        foreach ($this->spool->items as $j => $item) {
            $work[$j]['options'] = array_fill(0, count($item->options), ['all' => 0, 'top' => 0, 'bottom' => 0, 'y' => 0.0]);
        }
        $squares = 0.0;
        $products = 0.0;
        $cells = 0;
        $pairs = 0;
        $removed = array_fill(0, $this->count, ['squares' => 0.0, 'products' => 0.0, 'pairs' => 0]);

        foreach ($this->spool->rows() as $index => $row) {
            $seen = array_filter($row['x'], fn($x) => $x !== null);
            $size = count($seen);
            $possible = 0.0;
            $earned = 0.0;
            $centred = [];
            foreach ($seen as $j => $x) {
                $centred[$j] = ($x - $means[$j]) * $this->max[$j];
                $possible += $this->max[$j];
                $earned += $x * $this->max[$j];
            }
            $sum = array_sum($centred);
            $square = array_sum(array_map(fn($z) => $z * $z, $centred));
            $squares += $square;
            $products += $sum * $sum - $square;
            $cells += $size;
            $pairs += $size * ($size - 1);
            $istop = $apart && $this->percent[$index] >= $upper;
            $isbottom = $apart && $this->percent[$index] <= $lower;
            foreach ($seen as $j => $x) {
                $z = $centred[$j];
                $removed[$j]['squares'] += $z * $z;
                $removed[$j]['products'] += 2 * $z * ($sum - $z);
                $removed[$j]['pairs'] += 2 * ($size - 1);

                // The question itself is left out of the total it is compared with, else every question would look good.
                $rest = $possible - $this->max[$j];
                if ($rest <= 0) {
                    continue;
                }
                $y = ($earned - $x * $this->max[$j]) / $rest;
                $w = &$work[$j];
                $w['n']++;
                $w['x'] += $x;
                $w['y'] += $y;
                $w['xx'] += $x * $x;
                $w['yy'] += $y * $y;
                $w['xy'] += $x * $y;
                $w['top'] += $istop ? 1 : 0;
                $w['bottom'] += $isbottom ? 1 : 0;
                $chosen = $row['o'][$j];
                if ($chosen === []) {
                    $w['omitted']++;
                }
                foreach ($chosen ?? [] as $number) {
                    $w['options'][$number]['all']++;
                    $w['options'][$number]['top'] += $istop ? 1 : 0;
                    $w['options'][$number]['bottom'] += $isbottom ? 1 : 0;
                    $w['options'][$number]['y'] += $y;
                }
                unset($w);
            }
        }

        $items = [];
        $students = count($this->percent);
        foreach ($work as $j => $w) {
            $n = $this->sums[$j]['n'];
            $variance = $n > 1 ? max(0, ($this->sums[$j]['square'] - $this->sums[$j]['sum'] ** 2 / $n) / ($n - 1)) : 0;
            $items[$j] = [
                'n' => $n,
                'facility' => $n ? $means[$j] : null,
                'sd' => $n > 1 ? sqrt($variance) : null,
                'pbis' => numbers::correlation($w['n'], $w['x'], $w['y'], $w['xx'], $w['yy'], $w['xy']),
                'alphadel' => self::alpha(
                    $squares - $removed[$j]['squares'],
                    $cells - $n,
                    $products - $removed[$j]['products'],
                    $pairs - $removed[$j]['pairs'],
                    ($cells - $n) / $students
                ),
                'omitted' => $w['omitted'],
                'options' => $w['n'] >= self::MIN_OPTIONS ? $this->options($w) : [],
            ];
        }
        return [$items, self::alpha($squares, $cells, $products, $pairs, $length)];
    }

    /**
     * Shares and discrimination of the options of one question.
     *
     * @param array $w Sums of the second pass.
     * @return array[]
     */
    private function options(array $w): array {
        $options = [];
        foreach ($w['options'] as $number => $option) {
            $options[$number] = [
                'share' => $option['all'] / $w['n'],
                'top' => $w['top'] ? $option['top'] / $w['top'] : null,
                'bottom' => $w['bottom'] ? $option['bottom'] / $w['bottom'] : null,
                // Chosen or not is 0 or 1, so its sum and its sum of squares are both the count.
                'pbis' => numbers::correlation($w['n'], $option['all'], $w['y'], $option['all'], $w['yy'], $option['y']),
            ];
        }
        return $options;
    }

    /**
     * Cronbach's alpha from sums, see second_pass().
     *
     * @param float $squares Sum of the squared centred marks.
     * @param int $cells Number of marks.
     * @param float $products Sum of the products of all pairs, each pair counted twice.
     * @param int $pairs Number of these products.
     * @param float $length Questions per student.
     * @return float|null
     */
    private static function alpha(float $squares, int $cells, float $products, int $pairs, float $length): ?float {
        if ($length < 2 || $pairs < 1 || $squares < 1e-9) {
            return null;
        }
        $variance = $squares / $cells;
        $covariance = $products / $pairs;
        $total = $variance + ($length - 1) * $covariance;
        return $total > 1e-12 ? $length * $covariance / $total : null;
    }

    /**
     * Third pass: omega, which needs the covariance of each pair of questions.
     *
     * @return float|null Null for quizzes where many pairs of questions never met, and for very large ones.
     */
    private function omega(): ?float {
        $students = count($this->percent);
        if ($this->count < 3 || $students * $this->count ** 2 > self::OMEGA_LIMIT) {
            return null;
        }
        $n = $this->sums;
        $complete = min(array_column($n, 'n')) === $students;
        $means = array_map(fn($sum) => $sum['n'] ? $sum['sum'] / $sum['n'] : 0.0, $n);
        $products = array_fill(0, $this->count, array_fill(0, $this->count, 0.0));
        $pairs = $complete ? [] : array_fill(0, $this->count, array_fill(0, $this->count, 0));
        foreach ($this->spool->rows() as $row) {
            $centred = [];
            foreach ($row['x'] as $j => $x) {
                if ($x !== null) {
                    $centred[$j] = ($x - $means[$j]) * $this->max[$j];
                }
            }
            foreach ($centred as $i => $a) {
                foreach ($centred as $j => $b) {
                    if ($j > $i) {
                        break;
                    }
                    $products[$i][$j] += $a * $b;
                    if (!$complete) {
                        $pairs[$i][$j]++;
                    }
                }
            }
        }
        for ($i = 0; $i < $this->count; $i++) {
            for ($j = 0; $j <= $i; $j++) {
                $number = $complete ? $students : $pairs[$i][$j];
                if ($number < self::MIN_STUDENTS) {
                    return null;
                }
                $products[$i][$j] /= $number - 1;
                $products[$j][$i] = $products[$i][$j];
            }
        }
        return numbers::omega($products, array_sum(array_column($n, 'n')) / $students / $this->count);
    }

    /**
     * Compares groups with the method of Mantel and Haenszel.
     *
     * Students are sorted into intervals of similar results first. Within an interval, both groups should solve a question
     * equally often. Answers with partial marks count as solved from half of the marks on.
     *
     * @return array|null Null when no group variable was chosen or fewer than two groups are large enough.
     */
    private function compare_groups(): ?array {
        $sizes = [];
        foreach ($this->spool->rows() as $row) {
            if ($row['g'] !== null) {
                $sizes[$row['g']] = ($sizes[$row['g']] ?? 0) + 1;
            }
        }
        if (!$sizes) {
            return null;
        }
        $result = ['sizes' => $sizes, 'reference' => null, 'focal' => [], 'items' => []];
        ksort($sizes, SORT_STRING);
        arsort($sizes);
        $large = array_slice(array_keys(array_filter($sizes, fn($size) => $size >= self::MIN_GROUP)), 0, self::MAX_GROUPS + 1);
        if (count($large) < 2) {
            return $result;
        }
        $large = array_map('strval', $large);
        $result['reference'] = array_shift($large);
        $result['focal'] = $large;

        $sorted = $this->percent;
        sort($sorted);
        $limits = [];
        for ($i = 1; $i < self::STRATA; $i++) {
            $limits[] = $sorted[(int) floor(count($sorted) * $i / self::STRATA)];
        }
        $limits = array_values(array_unique($limits));
        // Counts by question, group, interval, and solved or not.
        $counts = [];
        foreach ($this->spool->rows() as $index => $row) {
            $group = (string) $row['g'];
            if ($row['g'] === null || ($group !== $result['reference'] && !in_array($group, $large, true))) {
                continue;
            }
            $stratum = 0;
            foreach ($limits as $limit) {
                $stratum += $this->percent[$index] >= $limit ? 1 : 0;
            }
            foreach ($row['x'] as $j => $x) {
                if ($x !== null) {
                    $solved = $x >= 0.5 ? 1 : 0;
                    $counts[$j][$group][$stratum][$solved] = ($counts[$j][$group][$stratum][$solved] ?? 0) + 1;
                }
            }
        }
        foreach (array_keys($this->spool->items) as $j) {
            foreach ($large as $group) {
                $test = self::mantel_haenszel($counts[$j][$result['reference']] ?? [], $counts[$j][$group] ?? []);
                if ($test) {
                    $result['items'][$j][] = ['group' => $group] + $test;
                }
            }
        }
        return $result;
    }

    /**
     * Mantel-Haenszel statistic for one question and one pair of groups.
     *
     * @param array[] $reference Counts of the reference group by interval and solved or not.
     * @param array[] $focal Counts of the other group.
     * @return array|null With the keys delta (ETS scale, negative when harder for the other group), p and class.
     */
    public static function mantel_haenszel(array $reference, array $focal): ?array {
        $size = fn($counts) => array_sum(array_map('array_sum', $counts));
        if ($size($reference) < self::MIN_GROUP || $size($focal) < self::MIN_GROUP) {
            return null;
        }
        $up = $down = $observed = $expected = $variance = 0.0;
        foreach ($reference as $stratum => $r) {
            $f = $focal[$stratum] ?? [];
            [$a, $b, $c, $d] = [$r[1] ?? 0, $r[0] ?? 0, $f[1] ?? 0, $f[0] ?? 0];
            $total = $a + $b + $c + $d;
            if ($a + $b === 0 || $c + $d === 0) {
                continue;
            }
            $up += $a * $d / $total;
            $down += $b * $c / $total;
            $observed += $a;
            $expected += ($a + $b) * ($a + $c) / $total;
            $variance += ($a + $b) * ($c + $d) * ($a + $c) * ($b + $d) / ($total * $total * max(1, $total - 1));
        }
        if ($up <= 0 || $down <= 0 || $variance <= 0) {
            return null;
        }
        $delta = -2.35 * log($up / $down);
        $p = numbers::chi_square_p(max(0, abs($observed - $expected) - 0.5) ** 2 / $variance);
        $size = abs($delta);
        $class = $p >= 0.05 || $size < 1 ? 'A' : ($size >= 1.5 && $p < 0.01 ? 'C' : 'B');
        return ['delta' => $delta, 'p' => $p, 'class' => $class];
    }
}
