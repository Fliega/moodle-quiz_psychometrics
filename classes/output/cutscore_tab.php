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

use quiz_psychometrics\local\cutscore;
use renderer_base;

/**
 * Effect of a pass mark, and the ratings of the judges.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cutscore_tab extends tab {
    #[\Override]
    public function export_for_template(renderer_base $output): array {
        global $DB, $USER;
        $page = $this->page;
        $angoff = cutscore::angoff((int) $page->quiz->id, array_filter($page->items, fn($row) => $row->entryid));
        $cut = unformat_float(optional_param('cut', '', PARAM_RAW_TRIMMED), true);
        $cut = is_float($cut) ? $cut : round($angoff['cut'] ?? 50.0, 1);
        $cut = round(max(0, min(100, $cut)), 1);
        $effect = cutscore::evaluate($page->result, $cut);
        $own = $DB->get_records_menu(
            'quiz_psychometrics_ratings',
            ['quizid' => $page->quiz->id, 'userid' => $USER->id],
            '',
            'entryid, rating'
        );
        $canrate = has_capability('quiz/psychometrics:rate', $page->context);
        return [
            'action' => (new \moodle_url('/mod/quiz/report.php'))->out(false),
            'fields' => page::hidden_fields($page->address()),
            'sesskey' => sesskey(),
            'cut' => format_float($cut, 1, true, true),
            'passed' => $effect['passed'],
            'share' => format::number($effect['share'], 1),
            'near' => $effect['near'],
            'nearshare' => format::number($effect['nearshare'], 1),
            'sem' => format::number($page->result['summary']['sem'], 1),
            'theta' => $effect['theta'] === null ? null : format::number($effect['theta']),
            'thetasem' => format::number($effect['thetasem']),
            'judges' => $angoff['judges'],
            'rated' => $angoff['rated'],
            'total' => count($page->items),
            'suggested' => $angoff['cut'] === null ? null : format::number($angoff['cut'], 1),
            'canrate' => $canrate,
            'rows' => $canrate ? $this->rows($own, $angoff['means']) : [],
        ];
    }

    /**
     * Questions with the rating of the current judge.
     *
     * The mean of all judges only appears beside a question the person has rated already, so that it cannot influence them.
     *
     * @param array $own
     * @param float[] $means
     * @return array[]
     */
    private function rows(array $own, array $means): array {
        $rows = [];
        foreach ($this->page->items as $row) {
            if ($row->entryid) {
                $rated = isset($own[$row->entryid]);
                $rows[] = [
                    'entryid' => (int) $row->entryid,
                    'slot' => (int) $row->slot,
                    'name' => format::name($row->item, $this->page->context),
                    'rating' => $rated ? (int) $own[$row->entryid] : '',
                    'mean' => $rated ? format::percent($means[$row->entryid] / 100) : '',
                    'facility' => $rated ? format::percent($row->facility) : '',
                ];
            }
        }
        return $rows;
    }
}
