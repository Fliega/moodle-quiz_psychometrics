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
 * The filters of one analysis: whose attempts, which attempt of each student, and what is compared.
 *
 * Two people who choose the same filters share one stored result, because the hash of this object is the key of a run.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class run_config {
    /** @var string[] Which attempt of a student counts. */
    public const ATTEMPTS = ['graded', 'first', 'last', 'highest'];

    /** @var string One of ATTEMPTS. */
    public string $attempts = 'graded';

    /** @var bool Leave out attempts that were clicked through. */
    public bool $rapidfilter = false;

    /** @var float Seconds per question below which an answer counts as a rapid guess. */
    public float $rapidseconds = 3.0;

    /** @var int Percentage of answers that must be slower than the limit. */
    public int $rapidshare = 90;

    /** @var string What the group comparison uses: '', 'groups', 'user:<field>' or 'profile:<shortname>'. */
    public string $dif = '';

    /** @var int 0 for everybody, else the only group that is analysed. */
    public int $groupid = 0;

    /** @var array|null Changes to try: ['drop' => entry ids, 'rekey' => [entry id => option numbers]]. */
    public ?array $scenario = null;

    /**
     * Filters with the limits of the site settings.
     *
     * @param int $groupid 0 for everybody.
     * @param string $attempts One of ATTEMPTS, anything else falls back to the grading method.
     * @param bool $rapidfilter Leave out rapid guessers.
     * @param string $dif Variable of the group comparison, already checked against the allowed ones.
     * @return self
     */
    public static function create(
        int $groupid = 0,
        string $attempts = 'graded',
        bool $rapidfilter = false,
        string $dif = ''
    ): self {
        $config = new self();
        $config->groupid = max(0, $groupid);
        $config->attempts = in_array($attempts, self::ATTEMPTS, true) ? $attempts : 'graded';
        $config->rapidfilter = $rapidfilter;
        $config->rapidseconds = max(0.5, (float) settings::get('rapidseconds'));
        $config->rapidshare = min(100, max(1, (int) settings::get('rapidshare')));
        $config->dif = $dif;
        return $config;
    }

    /**
     * Rebuilds the filters of a stored run.
     *
     * @param string $json Value of the column configjson.
     * @return self
     */
    public static function from_json(string $json): self {
        $data = json_decode($json, true) ?: [];
        $config = new self();
        $config->attempts = in_array($data['attempts'] ?? '', self::ATTEMPTS, true) ? $data['attempts'] : 'graded';
        $config->rapidfilter = !empty($data['rapidfilter']);
        $config->rapidseconds = (float) ($data['rapidseconds'] ?? 3);
        $config->rapidshare = (int) ($data['rapidshare'] ?? 90);
        $config->dif = (string) ($data['dif'] ?? '');
        $config->groupid = (int) ($data['groupid'] ?? 0);
        $config->scenario = $data['scenario'] ?? null;
        return $config;
    }

    /**
     * The filters as stored with a run.
     *
     * The limits for rapid guessing only appear while the filter is on. Otherwise a changed site setting would throw away
     * results it has no influence on.
     *
     * @return string
     */
    public function to_json(): string {
        $data = ['attempts' => $this->attempts, 'groupid' => $this->groupid, 'dif' => $this->dif];
        $data['rapidfilter'] = $this->rapidfilter;
        if ($this->rapidfilter) {
            $data['rapidseconds'] = $this->rapidseconds;
            $data['rapidshare'] = $this->rapidshare;
        }
        if ($this->scenario !== null) {
            $data['scenario'] = $this->scenario;
        }
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    /**
     * Key of the run.
     *
     * @return string
     */
    public function hash(): string {
        return hash('sha256', $this->to_json());
    }

    /**
     * Whether the results describe the quiz as it was graded, so that they may enter the history of the questions.
     *
     * @return bool
     */
    public function is_official(): bool {
        return $this->groupid === 0 && $this->attempts === 'graded' && !$this->rapidfilter && $this->scenario === null;
    }
}
