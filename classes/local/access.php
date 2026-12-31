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

use context_module;
use stdClass;

/**
 * Who may see which results.
 *
 * With separate groups, a teacher without access to all groups only gets the results of the own groups. Results of the whole quiz,
 * the history of a question and changes to the scoring concern everybody, so they need access to all groups.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class access {
    /**
     * Whether a person may work with the results of all students of a quiz.
     *
     * @param stdClass|\cm_info $cm
     * @param context_module $context
     * @return bool
     */
    public static function sees_everybody($cm, context_module $context): bool {
        return (int) groups_get_activity_groupmode($cm) !== SEPARATEGROUPS
            || has_capability('moodle/site:accessallgroups', $context);
    }

    /**
     * Whether a person may see the results of a group.
     *
     * @param stdClass|\cm_info $cm
     * @param context_module $context
     * @param int $groupid 0 for the whole quiz.
     * @return bool
     */
    public static function sees_group($cm, context_module $context, int $groupid): bool {
        if (self::sees_everybody($cm, $context)) {
            return true;
        }
        return $groupid > 0 && isset(groups_get_activity_allowed_groups($cm)[$groupid]);
    }

    /**
     * Whether a person may compare students by a variable.
     *
     * A comparison of course groups names the other groups and their sizes, which separate groups keep from each other. The
     * students of one group can be in other groups too, so this also holds for the results of the own group.
     *
     * @param stdClass|\cm_info $cm
     * @param context_module $context
     * @param string $variable Key of group_variable, may be empty.
     * @return bool
     */
    public static function compares($cm, context_module $context, string $variable): bool {
        return $variable !== 'groups' || self::sees_everybody($cm, $context);
    }

    /**
     * Loads a run for a web service and checks everything about it.
     *
     * @param int $runid
     * @return array Run, quiz, course module and context.
     */
    public static function require_run(int $runid): array {
        global $DB;
        $run = $DB->get_record('quiz_psychometrics_runs', ['id' => $runid], '*', MUST_EXIST);
        $quiz = $DB->get_record('quiz', ['id' => $run->quizid], '*', MUST_EXIST);
        [, $cm] = get_course_and_cm_from_instance($quiz, 'quiz');
        $context = context_module::instance($cm->id);
        \core_external\external_api::validate_context($context);
        require_capability('quiz/psychometrics:view', $context);
        $variable = run_config::from_json((string) $run->configjson)->dif;
        if (!self::sees_group($cm, $context, (int) $run->groupid) || !self::compares($cm, $context, $variable)) {
            throw new \required_capability_exception($context, 'moodle/site:accessallgroups', 'nopermissions', '');
        }
        return [$run, $quiz, $cm, $context];
    }
}
