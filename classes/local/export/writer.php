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

namespace quiz_psychometrics\local\export;

use quiz_psychometrics\local\spool;

/**
 * Writes the answers in the format of one program.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class writer {
    /** @var string Folder for the files. */
    protected string $folder;

    /** @var spool The answers, for the questions and a second look at the data. */
    protected spool $spool;

    /** @var string[] Name of the column of each question. */
    protected array $codes;

    /** @var string Name of the quiz, plain text. */
    protected string $title;

    /** @var resource[] Open files by their name in the ZIP file. */
    private array $handles = [];

    /**
     * Opens the files.
     *
     * @param string $folder
     * @param spool $spool
     * @param string[] $codes
     * @param string $title
     */
    public function __construct(string $folder, spool $spool, array $codes, string $title) {
        $this->folder = $folder;
        $this->spool = $spool;
        $this->codes = $codes;
        $this->title = $title;
        $this->start();
    }

    /**
     * Writes everything that comes before the students.
     */
    abstract protected function start(): void;

    /**
     * Writes one student.
     *
     * @param array $row See spool.
     */
    abstract public function add(array $row): void;

    /**
     * Closes the files.
     *
     * @return string[] Path by name in the ZIP file.
     */
    public function finish(): array {
        $files = [];
        foreach ($this->handles as $name => $handle) {
            fclose($handle);
            $files[$name] = $this->path($name);
        }
        return $files;
    }

    /**
     * Path of a file while it is written.
     *
     * @param string $name
     * @return string
     */
    private function path(string $name): string {
        return $this->folder . '/' . str_replace('/', '_', $name);
    }

    /**
     * Adds text to a file.
     *
     * @param string $name Name in the ZIP file.
     * @param string $text
     */
    protected function write(string $name, string $text): void {
        $this->handles[$name] ??= fopen($this->path($name), 'wb');
        fwrite($this->handles[$name], $text);
    }

    /**
     * Adds a line of comma separated values.
     *
     * @param string $name
     * @param array $values
     */
    protected function write_csv(string $name, array $values): void {
        $this->write($name, implode(',', array_map([self::class, 'csv'], $values)) . "\n");
    }

    /**
     * One value for a CSV file. Texts that a spreadsheet would run as a formula get an apostrophe.
     *
     * @param string|int|float|null $value
     * @return string
     */
    public static function csv($value): string {
        if ($value === null || is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return self::decimal($value);
        }
        if (ctype_alnum($value)) {
            return $value;
        }
        $value = preg_replace('~[\r\n]+~', ' ', $value);
        if (preg_match('~^[=+\-@\t]~', $value)) {
            $value = "'" . $value;
        }
        return preg_match('~[",\']~', $value) ? '"' . str_replace('"', '""', $value) . '"' : $value;
    }

    /**
     * Number with a point and without needless zeros, whatever the language of the person is.
     *
     * @param float $value
     * @return string
     */
    protected static function decimal(float $value): string {
        // Nearly all marks are right or wrong. Large quizzes have millions of them, so they skip the formatting.
        if ($value === 1.0 || $value === 0.0) {
            return $value === 1.0 ? '1' : '0';
        }
        $text = rtrim(rtrim(number_format($value, 5, '.', ''), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }

    /**
     * Text in one line of plain ASCII.
     *
     * @param string $text
     * @param int $length
     * @return string
     */
    protected static function ascii(string $text, int $length): string {
        $text = \core_text::specialtoascii($text);
        return substr(trim(preg_replace('~\s+~', ' ', preg_replace('~[^\x20-\x7e]~', '?', $text))), 0, $length);
    }
}
