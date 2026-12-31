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

namespace quiz_psychometrics\local\export;

use quiz_psychometrics\local\item;

/**
 * Files for R with the packages psych and mirt.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class r_writer extends writer {
    /** @var string Marks as a share from 0 to 1. */
    private const SCORES = 'R_Analysis/scored_matrix.csv';

    /** @var string Letters of the chosen options. */
    private const OPTIONS = 'R_Analysis/raw_options.csv';

    #[\Override]
    protected function start(): void {
        global $CFG;
        $this->write_csv(self::SCORES, array_merge(['id'], $this->codes));
        $this->write_csv(self::OPTIONS, array_merge(['id'], $this->codes));
        $script = file_get_contents($CFG->dirroot . '/mod/quiz/report/psychometrics/worker/run_psychometrics.R');
        $this->write('R_Analysis/run_psychometrics.R', $script);
    }

    #[\Override]
    public function add(array $row): void {
        $this->write_csv(self::SCORES, array_merge([$row['id']], array_map(fn($x) => $x === null ? 'NA' : (float) $x, $row['x'])));
        $options = [];
        foreach ($row['o'] as $chosen) {
            $options[] = $chosen ? implode('+', array_map([item::class, 'letter'], $chosen)) : 'NA';
        }
        $this->write_csv(self::OPTIONS, array_merge([$row['id']], $options));
    }
}
