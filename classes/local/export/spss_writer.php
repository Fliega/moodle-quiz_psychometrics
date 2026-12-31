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

/**
 * Data and syntax for SPSS. PSPP reads the same files.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class spss_writer extends writer {
    /** @var string Marks as a share from 0 to 1. */
    private const DATA = 'SPSS_Stata/spss_data.csv';

    /** @var string Syntax. */
    private const SYNTAX = 'SPSS_Stata/import_and_label.sps';

    /** @var int Value that means "not presented". */
    private const MISSING = -99;

    #[\Override]
    protected function start(): void {
        $this->write_csv(self::DATA, array_merge(['id'], $this->codes));
        $lines = [
            '* Encoding: UTF-8.',
            '* Set the working directory to the folder of this file first, for example:',
            '* CD "C:\Exam\SPSS_Stata".',
            '',
            'GET DATA /TYPE=TXT',
            '  /FILE="spss_data.csv"',
            '  /ARRANGEMENT=DELIMITED',
            '  /DELCASE=LINE',
            '  /FIRSTCASE=2',
            '  /DELIMITERS=","',
            '  /VARIABLES=',
            '    id A12',
        ];
        foreach ($this->codes as $code) {
            $lines[] = '    ' . $code . ' F8.5';
        }
        $lines[] = '  .';
        $lines[] = '';
        $lines[] = 'MISSING VALUES ' . $this->variables() . ' (' . self::MISSING . ').';
        $lines[] = 'VARIABLE LABELS';
        $lines[] = "  id 'Code of the student'";
        foreach ($this->spool->items as $j => $item) {
            $lines[] = '  /' . $this->codes[$j] . ' ' . self::quoted($item->slot . ' ' . $item->name);
        }
        $lines[] = '  .';
        $lines[] = 'VARIABLE LEVEL ' . $this->variables() . ' (SCALE).';
        $lines[] = 'EXECUTE.';
        $lines[] = '';
        $lines[] = 'DESCRIPTIVES VARIABLES=' . $this->variables() . '.';
        $lines[] = '';
        if (count($this->codes) > 1) {
            $lines[] = '* RELIABILITY only uses students who got every question. With random questions, use the files for R.';
            $lines[] = 'RELIABILITY';
            $lines[] = '  /VARIABLES=' . $this->variables();
            $lines[] = "  /SCALE('All questions') ALL";
            $lines[] = '  /MODEL=ALPHA';
            $lines[] = '  /SUMMARY=TOTAL.';
        }
        $this->write(self::SYNTAX, implode("\r\n", $lines) . "\r\n");
    }

    /**
     * All questions in lines that are short enough for the syntax.
     *
     * @return string
     */
    private function variables(): string {
        return implode("\r\n    ", array_map(fn($part) => implode(' ', $part), array_chunk($this->codes, 8)));
    }

    /**
     * Text for the syntax. An apostrophe ends it, unless it is written twice.
     *
     * @param string $text
     * @return string
     */
    private static function quoted(string $text): string {
        $text = trim(preg_replace('~[[:cntrl:]\s]+~u', ' ', $text) ?? '');
        return "'" . str_replace("'", "''", \core_text::substr($text, 0, 100)) . "'";
    }

    #[\Override]
    public function add(array $row): void {
        $marks = array_map(fn($x) => $x === null ? self::MISSING : (float) $x, $row['x']);
        $this->write_csv(self::DATA, array_merge([$row['id']], $marks));
    }
}
