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
 * Site settings with their defaults, in one place for the settings page and the code that reads them.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class settings {
    /** @var array Default of each setting. */
    public const DEFAULTS = [
        'workermode' => 'none',
        'workerurl' => '',
        'workertoken' => '',
        'workertimeout' => 300,
        'cellthreshold' => 25000,
        'autorun' => 1,
        'pbislow' => 0.15,
        'pbisgood' => 0.25,
        'pbisdistractor' => 0.20,
        'distractormin' => 5,
        'tooeasy' => 95,
        'toohard' => 15,
        'rapidseconds' => 3,
        'rapidshare' => 90,
        'driftdelta' => 20,
        'difuserfields' => '',
        'difprofilefields' => '',
        'keepruns' => 365,
    ];

    /**
     * Value of a setting, or its default while the settings page has never been saved.
     *
     * @param string $name Name of the setting.
     * @return mixed
     */
    public static function get(string $name) {
        $value = get_config('quiz_psychometrics', $name);
        return $value === false || $value === null ? self::DEFAULTS[$name] : $value;
    }

    /**
     * The secret behind the student codes in exports.
     *
     * A plain hash of the user id could be reversed by trying all ids, therefore the codes are keyed with this value.
     *
     * @return string
     */
    public static function secret(): string {
        $secret = (string) get_config('quiz_psychometrics', 'pseudonymsecret');
        if ($secret === '') {
            $lock = \core\lock\lock_config::get_lock_factory('quiz_psychometrics')->get_lock('secret', 10);
            $secret = (string) get_config('quiz_psychometrics', 'pseudonymsecret');
            if ($secret === '') {
                $secret = bin2hex(random_bytes(32));
                set_config('pseudonymsecret', $secret, 'quiz_psychometrics');
            }
            if ($lock) {
                $lock->release();
            }
        }
        return $secret;
    }

    /**
     * Code of a student: the same in every export of this site, without a way back to the account.
     *
     * @param int $userid
     * @return string 12 characters, which is also the width of the name field in Winsteps files.
     */
    public static function pseudonym(int $userid): string {
        return substr(hash_hmac('sha256', (string) $userid, self::secret()), 0, 12);
    }
}
