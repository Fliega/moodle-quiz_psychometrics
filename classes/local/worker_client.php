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
 * Hands the answers to the statistics worker and returns its results.
 *
 * The worker is optional. It runs as a web service on another machine or as a Python program on this server. It never gets the
 * codes of the students, because it has no use for them.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class worker_client {
    /** @var int Largest answer that is accepted, in bytes. */
    private const MAX_RESPONSE = 100000000;

    /** @var int Smallest number of students for an item response model. */
    public const MIN_IRT = 100;

    /**
     * Whether an administrator has set up a worker.
     *
     * @return bool
     */
    public static function is_available(): bool {
        global $CFG;
        return match (settings::get('workermode')) {
            'http' => trim((string) settings::get('workerurl')) !== '',
            'cli' => !empty($CFG->pathtopython),
            default => false,
        };
    }

    /**
     * Calculates with the worker.
     *
     * @param spool $spool
     * @return array Same structure as ctt_calculator::run(), and the key irt.
     * @throws worker_exception When the worker cannot be reached or answers nonsense.
     */
    public function analyse(spool $spool): array {
        $file = $this->write_request($spool);
        $json = settings::get('workermode') === 'http' ? $this->send($file) : $this->execute($file);
        $result = json_decode($json, true);
        if (!is_array($result) || !isset($result['summary'], $result['items']) || !is_array($result['items'])) {
            throw new worker_exception('workerbadanswer', shorten_text(clean_param($json, PARAM_NOTAGS), 200));
        }
        if (count($result['items']) !== count($spool->items) && $result['items']) {
            throw new worker_exception('workerbadanswer', 'items');
        }
        return $result;
    }

    /**
     * Asks the worker for its version, for the connection test of the administrator.
     *
     * @return string
     * @throws worker_exception
     */
    public function test(): string {
        $spool = new spool([item::from_array(['maxmark' => 1.0]), item::from_array(['maxmark' => 1.0])]);
        for ($i = 0; $i < 12; $i++) {
            $spool->add(['id' => '', 'g' => null, 't' => 0, 'x' => [$i % 2, (int) ($i > 5)], 'o' => [null, null]]);
        }
        $spool->close();
        $result = $this->analyse($spool);
        if (($result['summary']['n'] ?? 0) !== 12) {
            throw new worker_exception('workerbadanswer', 'n');
        }
        return clean_param((string) ($result['version'] ?? '?'), PARAM_NOTAGS);
    }

    /**
     * Writes the compressed request: a line about the questions, then one line per student.
     *
     * @param spool $spool
     * @return string Path.
     */
    private function write_request(spool $spool): string {
        $file = make_request_directory() . '/request.ndjson.gz';
        $handle = gzopen($file, 'wb6');
        $items = array_map(
            fn($item) => [
                'max' => $item->maxmark,
                'fractions' => array_column($item->options, 'fraction'),
                'single' => $item->single,
            ],
            $spool->items
        );
        gzwrite($handle, json_encode(['format' => 1, 'items' => $items], JSON_THROW_ON_ERROR) . "\n");
        foreach ($spool->rows() as $row) {
            gzwrite($handle, json_encode(['g' => $row['g'], 'x' => $row['x'], 'o' => $row['o']], JSON_THROW_ON_ERROR) . "\n");
        }
        gzclose($handle);
        return $file;
    }

    /**
     * Sends the request to the web service.
     *
     * Moodle refuses requests into the own network unless an administrator allows the host. An address that is fixed in
     * config.php comes from somebody with access to the server, so this check is skipped for it and plain http is possible.
     *
     * @param string $file
     * @return string Body of the answer.
     */
    private function send(string $file): string {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $url = rtrim(trim((string) settings::get('workerurl')), '/') . '/analyze';
        $trusted = isset($CFG->forced_plugin_settings['quiz_psychometrics']['workerurl']);
        if (!preg_match($trusted ? '~^https?://~i' : '~^https://~i', $url)) {
            throw new worker_exception('workerneedshttps');
        }
        $curl = new \curl(['ignoresecurity' => $trusted]);
        $curl->setHeader([
            'Content-Type: application/x-ndjson',
            'Content-Encoding: gzip',
            'Accept: application/json',
            'Authorization: Bearer ' . settings::get('workertoken'),
        ]);
        $body = $curl->post($url, file_get_contents($file), [
            'CURLOPT_TIMEOUT' => max(10, (int) settings::get('workertimeout')),
            'CURLOPT_CONNECTTIMEOUT' => 10,
            'CURLOPT_FOLLOWLOCATION' => 0,
            // Moodle does not check certificates by itself, and this request carries the access token.
            'CURLOPT_SSL_VERIFYPEER' => 1,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_NOPROGRESS' => false,
            'CURLOPT_PROGRESSFUNCTION' => fn($handle, $expected, $loaded) => $loaded > self::MAX_RESPONSE ? 1 : 0,
        ]);
        $code = (int) ($curl->get_info()['http_code'] ?? 0);
        if ($curl->get_errno() || $code !== 200) {
            $reason = $curl->get_errno() ? $curl->error : 'HTTP ' . $code;
            throw new worker_exception($code === 401 ? 'workerrefused' : 'workerunreachable', $reason);
        }
        return (string) $body;
    }

    /**
     * Runs the worker on this server with the Python that is set in "System paths".
     *
     * @param string $file
     * @return string Output of the program.
     */
    private function execute(string $file): string {
        global $CFG;
        if (!is_executable($CFG->pathtopython)) {
            throw new worker_exception('workerunreachable', 'pathtopython');
        }
        $output = make_request_directory() . '/result.json';
        $errors = make_request_directory() . '/errors.txt';
        // An array instead of a command line, so that no shell reads the paths.
        $process = proc_open(
            [$CFG->pathtopython, dirname(__DIR__, 2) . '/worker/analyze.py', $file, $output],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $errors, 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new worker_exception('workerunreachable', 'proc_open');
        }
        $end = microtime(true) + max(10, (int) settings::get('workertimeout'));
        do {
            usleep(50000);
            $status = proc_get_status($process);
        } while ($status['running'] && microtime(true) < $end);
        if ($status['running']) {
            proc_terminate($process, 9);
            proc_close($process);
            throw new worker_exception('workertimeouterror');
        }
        proc_close($process);
        if ($status['exitcode'] !== 0 || !is_readable($output)) {
            $lines = array_filter(explode("\n", (string) file_get_contents($errors)));
            throw new worker_exception('workerunreachable', clean_param((string) end($lines), PARAM_NOTAGS));
        }
        return (string) file_get_contents($output);
    }
}
