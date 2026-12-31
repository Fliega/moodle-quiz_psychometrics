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
 * Web services, all for the pages of the report itself.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'quiz_psychometrics_get_status' => [
        'classname' => 'quiz_psychometrics\external\get_status',
        'description' => 'Tells whether an analysis has ended.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'quiz/psychometrics:view',
    ],
    'quiz_psychometrics_get_item' => [
        'classname' => 'quiz_psychometrics\external\get_item',
        'description' => 'Returns the results of one question.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'quiz/psychometrics:view',
    ],
    'quiz_psychometrics_simulate' => [
        'classname' => 'quiz_psychometrics\external\simulate',
        'description' => 'Calculates the effect of dropping or rekeying questions.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'quiz/psychometrics:view',
    ],
];
