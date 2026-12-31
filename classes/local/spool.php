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
 * The scored answers of one analysis in a temporary file, one line of JSON per student.
 *
 * Every calculation reads the file line by line. The memory needed therefore depends on the number of questions and not on
 * the number of students. The file lies in a folder that Moodle removes at the end of the request or task.
 *
 * A row has these keys:
 *   id  code of the student
 *   g   value for the group comparison, or null
 *   t   seconds from start to finish
 *   x   for each item the share of the marks (0 to 1, below 0 with negative marking), null when it was not presented
 *   o   for each item the numbers of the chosen options, [] when left empty, null for other question types
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class spool {
    /** @var string Path of the file. */
    public readonly string $path;

    /** @var item[] Order of the columns. */
    public readonly array $items;

    /** @var resource|null Open while rows are written. */
    private $handle = null;

    /** @var int Number of rows. */
    private int $rows = 0;

    /** @var array|null Changes that are applied while reading, see with_scenario(). */
    private ?array $scenario = null;

    /**
     * Starts an empty file.
     *
     * @param item[] $items
     * @param string|null $path Only used by with_scenario(), to read an existing file.
     */
    public function __construct(array $items, ?string $path = null) {
        $this->items = array_values($items);
        if ($path === null) {
            $path = make_request_directory() . '/attempts_stream.ndjson';
            $this->handle = fopen($path, 'wb');
        }
        $this->path = $path;
    }

    /**
     * Adds a student.
     *
     * @param array $row
     */
    public function add(array $row): void {
        fwrite($this->handle, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n");
        $this->rows++;
    }

    /**
     * Ends writing. Must be called before the first read.
     */
    public function close(): void {
        if ($this->handle) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    /**
     * Number of students.
     *
     * @return int
     */
    public function count_rows(): int {
        return $this->rows;
    }

    /**
     * The same answers scored in another way, without a second look into the database.
     *
     * @param array $scenario See run_config::$scenario.
     * @return self Has fewer items when some are dropped.
     */
    public function with_scenario(array $scenario): self {
        $keep = [];
        $rekey = [];
        $items = [];
        foreach ($this->items as $index => $item) {
            if (in_array($item->entryid, $scenario['drop'] ?? [], true)) {
                continue;
            }
            $new = clone $item;
            if (isset($scenario['rekey'][$item->entryid]) && $item->single) {
                $keys = array_map('intval', $scenario['rekey'][$item->entryid]);
                foreach ($new->options as $number => $option) {
                    $new->options[$number]['fraction'] = self::new_fraction($option['fraction'], in_array($number, $keys, true));
                }
                $rekey[count($keep)] = array_column($new->options, 'fraction');
            }
            $keep[] = $index;
            $items[] = $new;
        }
        $spool = new self($items, $this->path);
        $spool->rows = $this->rows;
        $spool->scenario = ['keep' => $keep, 'rekey' => $rekey];
        return $spool;
    }

    /**
     * Share of the marks for an option after the key has changed.
     *
     * An option that was right before and is not any more gets nothing. Partial marks of other options stay.
     *
     * @param float $old Share before.
     * @param bool $iskey Whether it is right now.
     * @return float
     */
    public static function new_fraction(float $old, bool $iskey): float {
        if ($iskey) {
            return 1.0;
        }
        return $old > 0.999 ? 0.0 : $old;
    }

    /**
     * Reads the rows.
     *
     * @return \Generator
     */
    public function rows(): \Generator {
        $handle = fopen($this->path, 'rb');
        try {
            while (($line = fgets($handle)) !== false) {
                $row = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
                yield $this->scenario === null ? $row : $this->rescore($row);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Applies the changes of with_scenario() to one row.
     *
     * @param array $row
     * @return array
     */
    private function rescore(array $row): array {
        $x = [];
        $o = [];
        foreach ($this->scenario['keep'] as $new => $old) {
            $x[$new] = $row['x'][$old];
            $o[$new] = $row['o'][$old];
            if (isset($this->scenario['rekey'][$new]) && $x[$new] !== null) {
                $chosen = $o[$new][0] ?? null;
                $x[$new] = $chosen === null ? 0.0 : (float) ($this->scenario['rekey'][$new][$chosen] ?? 0);
            }
        }
        $row['x'] = $x;
        $row['o'] = $o;
        return $row;
    }
}
