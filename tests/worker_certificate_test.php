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

namespace quiz_psychometrics;

use quiz_psychometrics\local\worker_client;
use quiz_psychometrics\local\worker_exception;

#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\worker_client::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\quiz_psychometrics\local\worker_exception::class)]
/**
 * A worker whose certificate nobody vouches for. It runs on this computer.
 *
 * @package    quiz_psychometrics
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quiz_psychometrics\local\worker_client
 * @covers     \quiz_psychometrics\local\worker_exception
 */
final class worker_certificate_test extends \advanced_testcase {
    /** @var resource|null The server. */
    private $process = null;
    /** @var array Its input and output. */
    private array $pipes = [];

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->libdir . '/filelib.php');
        // Moodle blocks addresses of the own computer unless an administrator allows them.
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
    }

    #[\Override]
    protected function tearDown(): void {
        global $CFG;
        @unlink("$CFG->dataroot/moodleorgca.crt");
        if ($this->process) {
            array_map('fclose', $this->pipes);
            proc_close($this->process);
            $this->process = null;
        }
        parent::tearDown();
    }

    /**
     * Start a server with a certificate that it has signed itself.
     *
     * @param string $answer What it answers. PORT stands for its port.
     * @return string Host and port.
     */
    private function start(string $answer): string {
        $file = $this->certificate_file();
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => '127.0.0.1'], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 2), $certificate);
        openssl_pkey_export($key, $private);
        file_put_contents($file, $certificate . $private);
        $command = [PHP_BINARY, __DIR__ . '/fixtures/stub_server.php', $file, $answer];
        $this->process = proc_open($command, [['pipe', 'r'], ['pipe', 'w']], $this->pipes);
        return '127.0.0.1:' . trim(fgets($this->pipes[1]));
    }

    /**
     * File with the certificate of the server.
     *
     * @return string
     */
    private function certificate_file(): string {
        return make_temp_directory('quiz_psychometrics') . '/server.pem';
    }

    /**
     * Make the certificate known to Moodle, which looks for more authorities in this file.
     */
    private function trust(): void {
        global $CFG;
        copy($this->certificate_file(), "$CFG->dataroot/moodleorgca.crt");
    }

    /**
     * Token and answers go only to a worker with a certificate that the server trusts. The administrator reads the reason.
     */
    public function test_unknown_certificate(): void {
        $host = $this->start('{"version": "1.4", "summary": {"n": 12}, "items": [{}, {}]}');
        set_config('workermode', 'http', 'quiz_psychometrics');
        set_config('workerurl', "https://$host", 'quiz_psychometrics');
        set_config('workertoken', 'very-secret', 'quiz_psychometrics');
        try {
            (new worker_client())->test();
            $this->fail('The certificate was not checked.');
        } catch (worker_exception $e) {
            $this->assertSame('workerunreachable', $e->errorcode);
            $this->assertStringStartsWith(get_string('workerunreachable', 'quiz_psychometrics') . ' (', $e->with_reason());
            $this->assertStringContainsString('certificate', $e->with_reason());
            $this->assertStringNotContainsString('very-secret', $e->with_reason());
        }
        $this->trust();
        $this->assertSame('1.4', (new worker_client())->test());
    }
}
