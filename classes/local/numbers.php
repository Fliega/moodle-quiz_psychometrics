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
 * Small numeric helpers without a state.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class numbers {
    /**
     * Correlation from sums, null when one side does not vary.
     *
     * @param float $n Number of pairs.
     * @param float $x Sum of x.
     * @param float $y Sum of y.
     * @param float $xx Sum of x squared.
     * @param float $yy Sum of y squared.
     * @param float $xy Sum of the products.
     * @return float|null
     */
    public static function correlation(float $n, float $x, float $y, float $xx, float $yy, float $xy): ?float {
        if ($n < 3) {
            return null;
        }
        $varx = $xx - $x * $x / $n;
        $vary = $yy - $y * $y / $n;
        if ($varx < 1e-9 || $vary < 1e-9) {
            return null;
        }
        return max(-1.0, min(1.0, ($xy - $x * $y / $n) / sqrt($varx * $vary)));
    }

    /**
     * Complementary error function, accurate to about 1e-7.
     *
     * @param float $x
     * @return float
     */
    public static function erfc(float $x): float {
        $z = abs($x);
        $t = 1 / (1 + 0.5 * $z);
        // Coefficients of the approximation in Numerical Recipes, chapter 6.2.
        $series = [-1.26551223, 1.00002368, 0.37409196, 0.09678418, -0.18628806, 0.27886807, -1.13520398, 1.48851587, -0.82215223,
            0.17087277];
        $sum = 0.0;
        foreach (array_reverse($series) as $coefficient) {
            $sum = $sum * $t + $coefficient;
        }
        $value = $t * exp(-$z * $z + $sum);
        return $x >= 0 ? $value : 2 - $value;
    }

    /**
     * Probability of a chi-square value or a larger one with one degree of freedom.
     *
     * @param float $chisquare
     * @return float
     */
    public static function chi_square_p(float $chisquare): float {
        return $chisquare <= 0 ? 1.0 : min(1.0, self::erfc(sqrt($chisquare / 2)));
    }

    /**
     * Two-sided probability of a z value.
     *
     * @param float $z
     * @return float
     */
    public static function normal_p(float $z): float {
        return min(1.0, self::erfc(abs($z) / M_SQRT2));
    }

    /**
     * McDonald's omega of a model with one factor, fitted to the correlations with iterated principal axes.
     *
     * @param array[] $covariance Square matrix.
     * @param float $share Part of the questions that one student got, below 1 with random questions.
     * @return float|null Null when the factor cannot be found.
     */
    public static function omega(array $covariance, float $share = 1.0): ?float {
        $used = array_values(array_filter(array_keys($covariance), fn($i) => $covariance[$i][$i] > 1e-9));
        $count = count($used);
        if ($count < 3) {
            return null;
        }
        $sd = array_map(fn($i) => sqrt($covariance[$i][$i]), $used);
        $r = [];
        foreach ($used as $a => $i) {
            foreach ($used as $b => $j) {
                $r[$a][$b] = $covariance[$i][$j] / ($sd[$a] * $sd[$b]);
            }
        }
        $loading = array_fill(0, $count, 0.5);
        $communality = array_fill(0, $count, 0.25);
        for ($round = 0; $round < 200; $round++) {
            // One step of the power method on the matrix with the communalities in its diagonal.
            $next = [];
            $norm = 0.0;
            foreach ($r as $a => $row) {
                $sum = ($communality[$a] - $row[$a]) * $loading[$a];
                foreach ($row as $b => $value) {
                    $sum += $value * $loading[$b];
                }
                $next[$a] = $sum;
                $norm += $loading[$a] * $loading[$a];
            }
            if ($norm < 1e-12) {
                return null;
            }
            $eigen = 0.0;
            $length = 0.0;
            foreach ($next as $a => $value) {
                $eigen += $value * $loading[$a] / $norm;
                $length += $value * $value;
            }
            if ($eigen <= 0 || $length < 1e-12) {
                return null;
            }
            $change = 0.0;
            $scale = sqrt($eigen / $length);
            foreach ($next as $a => $value) {
                $new = max(-0.999, min(0.999, $value * $scale));
                $change = max($change, abs($new - $loading[$a]));
                $loading[$a] = $new;
                $communality[$a] = $new * $new;
            }
            if ($change < 1e-6) {
                break;
            }
        }
        $common = 0.0;
        $unique = 0.0;
        foreach ($loading as $a => $value) {
            $common += $value * $sd[$a];
            $unique += (1 - $value * $value) * $sd[$a] * $sd[$a];
        }
        // Like alpha, this describes a quiz of the length a student really had, not of the whole pool.
        $common *= $share;
        $unique *= $share;
        return $common * $common / ($common * $common + $unique);
    }
}
