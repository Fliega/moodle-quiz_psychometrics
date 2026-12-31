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

/**
 * Entry point of the report, called by mod/quiz/report.php.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_quiz\local\reports\report_base;
use quiz_psychometrics\local\access;
use quiz_psychometrics\local\page_actions;
use quiz_psychometrics\output\page;

/**
 * The report: checks who may see what, carries out what was clicked, and shows a tab.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_psychometrics_report extends report_base {
    #[\Override]
    public function display($quiz, $cm, $course) {
        global $OUTPUT, $PAGE;
        $context = context_module::instance($cm->id);
        require_capability('quiz/psychometrics:view', $context);
        $groupid = (int) groups_get_activity_group($cm, true);
        $PAGE->set_url(page::url((int) $cm->id));

        if (!access::sees_group($cm, $context, $groupid)) {
            $this->print_header_and_tabs($cm, $course, $quiz, 'psychometrics');
            echo groups_print_activity_menu($cm, $PAGE->url, true);
            echo $OUTPUT->notification(get_string('notingroup'), 'info', false);
            return true;
        }

        $actions = new page_actions($quiz, $cm, $context, $groupid);
        // Ends with a redirect or a download when something was clicked. A question to confirm comes back as HTML.
        $confirmation = $actions->handle();

        $page = new page($quiz, $cm, $context, $groupid, $actions->config);
        $PAGE->set_url($page->address());
        $this->print_header_and_tabs($cm, $course, $quiz, 'psychometrics');
        if ($confirmation !== null) {
            echo $confirmation;
            return true;
        }
        echo groups_print_activity_menu($cm, $page->address(), true);
        echo $OUTPUT->render_from_template('quiz_psychometrics/dashboard', $page->export_for_template($OUTPUT));
        $PAGE->requires->js_call_amd('quiz_psychometrics/charts', 'init');
        return true;
    }
}
