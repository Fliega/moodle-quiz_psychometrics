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
 * Site settings. The quiz module creates the page and includes this file.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use quiz_psychometrics\local\group_variable;
use quiz_psychometrics\local\settings as defaults;

if ($ADMIN->fulltree) {
    $quizpsychometricsadd = function (string $class, string $name, ...$more) use ($settings) {
        $settings->add(new $class(
            'quiz_psychometrics/' . $name,
            new lang_string($name, 'quiz_psychometrics'),
            new lang_string($name . '_desc', 'quiz_psychometrics'),
            defaults::DEFAULTS[$name],
            ...$more
        ));
    };
    $quizpsychometricsheading = function (string $name, $a = null) use ($settings) {
        $settings->add(new admin_setting_heading(
            'quiz_psychometrics/settings_' . $name,
            new lang_string('settings_' . $name, 'quiz_psychometrics'),
            get_string('settings_' . $name . '_desc', 'quiz_psychometrics', $a)
        ));
    };

    $quizpsychometricsheading('worker', html_writer::link(
        new moodle_url('/mod/quiz/report/psychometrics/testworker.php'),
        get_string('workertest', 'quiz_psychometrics')
    ));
    $quizpsychometricsadd('admin_setting_configselect', 'workermode', [
        'none' => new lang_string('workermodenone', 'quiz_psychometrics'),
        'http' => new lang_string('workermodehttp', 'quiz_psychometrics'),
        'cli' => new lang_string('workermodecli', 'quiz_psychometrics'),
    ]);
    $quizpsychometricsadd('admin_setting_configtext', 'workerurl', PARAM_URL, 60);
    $quizpsychometricsadd('admin_setting_configpasswordunmask', 'workertoken');
    $quizpsychometricsadd('admin_setting_configtext', 'workertimeout', PARAM_INT, 6);

    $quizpsychometricsheading('run');
    $quizpsychometricsadd('admin_setting_configtext', 'cellthreshold', PARAM_INT, 8);
    $quizpsychometricsadd('admin_setting_configcheckbox', 'autorun');
    $quizpsychometricsadd('admin_setting_configtext', 'keepruns', PARAM_INT, 6);

    $quizpsychometricsheading('rules');
    foreach (['pbislow', 'pbisgood', 'pbisdistractor'] as $quizpsychometricsname) {
        $quizpsychometricsadd('admin_setting_configtext', $quizpsychometricsname, PARAM_FLOAT, 6);
    }
    foreach (['distractormin', 'tooeasy', 'toohard', 'driftdelta'] as $quizpsychometricsname) {
        $quizpsychometricsadd('admin_setting_configtext', $quizpsychometricsname, PARAM_INT, 6);
    }

    $quizpsychometricsheading('rapid');
    $quizpsychometricsadd('admin_setting_configtext', 'rapidseconds', PARAM_FLOAT, 6);
    $quizpsychometricsadd('admin_setting_configtext', 'rapidshare', PARAM_INT, 6);

    $quizpsychometricsheading('groups');
    // Multiselects expect an array as default.
    $quizpsychometricsfields = array_combine(group_variable::USER_FIELDS, [
        new lang_string('preferredlanguage'),
        new lang_string('country'),
        new lang_string('institution'),
        new lang_string('department'),
    ]);
    $settings->add(new admin_setting_configmultiselect(
        'quiz_psychometrics/difuserfields',
        new lang_string('difuserfields', 'quiz_psychometrics'),
        new lang_string('difuserfields_desc', 'quiz_psychometrics'),
        [],
        $quizpsychometricsfields
    ));
    $quizpsychometricsprofile = $DB->get_records_menu('user_info_field', null, 'name', 'id, name');
    if ($quizpsychometricsprofile) {
        $settings->add(new admin_setting_configmultiselect(
            'quiz_psychometrics/difprofilefields',
            new lang_string('difprofilefields', 'quiz_psychometrics'),
            new lang_string('difprofilefields_desc', 'quiz_psychometrics'),
            [],
            array_map(fn($name) => format_string($name), $quizpsychometricsprofile)
        ));
    }
}
