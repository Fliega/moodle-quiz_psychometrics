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
 * Connection test for administrators.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use quiz_psychometrics\local\worker_client;
use quiz_psychometrics\local\worker_exception;

$section = 'modsettingsquizcatpsychometrics';
$url = new moodle_url('/mod/quiz/report/psychometrics/testworker.php');
require_login(null, false);
require_capability('moodle/site:config', context_system::instance());
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('workertest', 'quiz_psychometrics'));
$PAGE->set_heading($SITE->fullname);

$message = null;
if (optional_param('start', false, PARAM_BOOL)) {
    require_sesskey();
    core_php_time_limit::raise(400);
    if (!worker_client::is_available()) {
        $message = [get_string('workertestnone', 'quiz_psychometrics'), 'warning'];
    } else {
        try {
            $message = [get_string('workertestok', 'quiz_psychometrics', s((new worker_client())->test())), 'success'];
        } catch (worker_exception $e) {
            // The text can contain a part of what the other server sent.
            $message = [s($e->with_reason()), 'error'];
        }
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('workertest', 'quiz_psychometrics'));
if ($message) {
    echo $OUTPUT->notification($message[0], $message[1], false);
}
echo html_writer::tag('p', get_string('workertestintro', 'quiz_psychometrics'));
$url->param('start', 1);
echo $OUTPUT->single_button($url, get_string('workertestbutton', 'quiz_psychometrics'), 'post');
echo html_writer::link(new moodle_url('/admin/settings.php', ['section' => $section]), get_string('back'));
echo $OUTPUT->footer();
