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

use renderer_base;

/**
 * Downloads.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class export_tab extends tab {
    #[\Override]
    public function export_for_template(renderer_base $output): array {
        return [
            'action' => (new \moodle_url('/mod/quiz/report.php'))->out(false),
            'fields' => page::hidden_fields($this->page->address()),
            'sesskey' => sesskey(),
            'parts' => array_map(fn($part) => [
                'name' => get_string('export' . $part, 'quiz_psychometrics'),
                'text' => get_string('export' . $part . '_desc', 'quiz_psychometrics'),
            ], ['r', 'spss', 'jamovi', 'winsteps', 'dossier', 'raw']),
        ];
    }
}
