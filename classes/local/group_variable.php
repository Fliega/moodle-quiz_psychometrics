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

use stdClass;

/**
 * What the group comparison may use, and the value of each student.
 *
 * Course groups are always possible. Fields of the user profile can be sensitive, so an administrator has to name them first.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_variable {
    /** @var string[] Standard fields an administrator can allow. */
    public const USER_FIELDS = ['lang', 'country', 'institution', 'department'];

    /**
     * Variables that can be chosen on this site.
     *
     * @return string[] Label by key, unescaped.
     */
    public static function options(): array {
        global $DB;
        $options = ['groups' => get_string('difgroups', 'quiz_psychometrics')];
        $labels = [
            'lang' => get_string('preferredlanguage'),
            'country' => get_string('country'),
            'institution' => get_string('institution'),
            'department' => get_string('department'),
        ];
        foreach (array_intersect(self::USER_FIELDS, explode(',', (string) settings::get('difuserfields'))) as $field) {
            $options['user:' . $field] = $labels[$field];
        }
        $allowed = array_filter(explode(',', (string) settings::get('difprofilefields')));
        if ($allowed) {
            [$insql, $params] = $DB->get_in_or_equal($allowed);
            $format = ['context' => \context_system::instance(), 'escape' => false];
            foreach ($DB->get_records_select_menu('user_info_field', "id $insql", $params, 'name', 'id, name') as $id => $name) {
                $options['profile:' . $id] = format_string($name, true, $format);
            }
        }
        return $options;
    }

    /**
     * Turns a value from the address into an allowed key.
     *
     * @param string $key
     * @return string Empty when it is not allowed.
     */
    public static function clean(string $key): string {
        return isset(self::options()[$key]) ? $key : '';
    }

    /**
     * Value of each student. Students without one are missing in the result.
     *
     * The key is checked again here, because an administrator may have withdrawn a field while the analysis was waiting.
     *
     * @param string $key
     * @param stdClass $quiz
     * @param int[] $userids
     * @return string[] By user id.
     */
    public static function values(string $key, stdClass $quiz, array $userids): array {
        global $DB;
        if ($key === '' || !$userids || self::clean($key) === '') {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        [$type, $field] = explode(':', $key . ':');
        if ($type === 'groups') {
            // The first group counts for somebody who is in several. Groups with hidden members stay out of the comparison.
            $values = $DB->get_records_sql_menu(
                "SELECT gm.userid, MIN(gm.groupid) AS groupid
                   FROM {groups_members} gm
                   JOIN {groups} g ON g.id = gm.groupid
                  WHERE g.courseid = :courseid AND g.participation = 1 AND g.visibility IN (0, 1) AND gm.userid $insql
               GROUP BY gm.userid",
                $params + ['courseid' => $quiz->course]
            );
            $names = $DB->get_records_menu('groups', ['courseid' => $quiz->course], '', 'id, name');
            $values = array_map(fn($id) => $names[$id] ?? '', $values);
        } else if ($type === 'user') {
            $values = $DB->get_records_select_menu('user', "id $insql", $params, '', 'id, ' . $field);
        } else {
            $values = $DB->get_records_select_menu(
                'user_info_data',
                "fieldid = :fieldid AND userid $insql",
                $params + ['fieldid' => (int) $field],
                '',
                'userid, data'
            );
        }
        $values = array_map(fn($value) => \core_text::substr(trim((string) $value), 0, 100), $values);
        return array_filter($values, fn($value) => $value !== '');
    }
}
