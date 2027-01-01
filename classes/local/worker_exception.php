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
 * The statistics worker cannot be used. The report then falls back to the calculation in PHP.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class worker_exception extends \moodle_exception {
    /**
     * Creates the exception.
     *
     * @param string $errorcode Key in the language file.
     * @param string $detail Technical reason, only for administrators.
     */
    public function __construct(string $errorcode, string $detail = '') {
        parent::__construct($errorcode, 'quiz_psychometrics', '', null, $detail);
    }

    /**
     * Message with the technical reason, for the connection test of the administrator. Plain text, to be escaped.
     *
     * @return string
     */
    public function with_reason(): string {
        $message = get_string($this->errorcode, 'quiz_psychometrics');
        return (string) $this->debuginfo === '' ? $message : "{$message} ({$this->debuginfo})";
    }
}
