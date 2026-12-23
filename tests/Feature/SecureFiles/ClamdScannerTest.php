<?php

namespace Tests\Feature\SecureFiles;

use App\Modules\SecureFiles\Models\StoredFile;
use App\Modules\SecureFiles\Scanners\ClamdScanner;
use App\Modules\SecureFiles\Scanners\Scanner;
use Illuminate\Support\Facades\Storage;

/**
 * The clamd driver against a fake clamd on a real local TCP socket (no ClamAV here): the INSTREAM framing and
 * chunking, OK / FOUND / ERROR answers, the size limit, and every failure (refused, timeout, no answer, missing
 * unix socket) is an error, so the file is marked failed and never clean.
 */
class ClamdScannerTest extends SecureFilesTestCase
{
    /** @var list<resource> */
    private array $sockets = [];

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
        parent::tearDown();
    }

    /** A listening socket on a free local port: [listener, port] */
    private function listener(): array
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertIsResource($listener, "Could not listen: {$error}");
        $this->sockets[] = $listener;
        $name = (string) stream_socket_get_name($listener, false);

        return [$listener, (int) substr($name, strrpos($name, ':') + 1)];
    }

    /**
     * A scanner whose connection is answered by a fake clamd: it accepts the real TCP connection and writes
     * $reply before the scanner sends (one process, so the answer waits in the socket). $peer is clamd's end.
     */
    private function scanner(?string $reply, array $config = [], &$peer = null): ClamdScanner
    {
        [$listener, $port] = $this->listener();
        $config += ['host' => '127.0.0.1', 'port' => $port, 'socket' => '', 'timeout' => 2, 'chunk_bytes' => 1024, 'max_bytes' => 1048576];

        return new ClamdScanner($config, function (string $uri, int $timeout) use ($listener, $port, $reply, &$peer) {
            $this->assertSame('tcp://127.0.0.1:'.$port, $uri);
            $client = stream_socket_client($uri, $errno, $error, $timeout);
            $peer = stream_socket_accept($listener, 2);
            $this->sockets[] = $client;
            $this->sockets[] = $peer;
            if ($reply === null) {
                fclose($peer); // clamd hangs up without a word
            } else {
                fwrite($peer, $reply);
            }

            return $client;
        });
    }

    /** @return resource */
    private function stream(string $bytes)
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    public function test_a_clean_file_is_sent_in_chunks_with_the_instream_framing(): void
    {
        $payload = str_repeat('A', 1024).str_repeat('B', 1024).str_repeat('C', 452);
        $scanner = $this->scanner("stream: OK\0", [], $peer);

        $result = $scanner->scan($this->stream($payload), strlen($payload));

        $this->assertTrue($result->isClean());
        $this->assertSame('OK', $result->detail);
        stream_set_timeout($peer, 2);
        $received = stream_get_contents($peer);
        $expected = "zINSTREAM\0"
            .pack('N', 1024).str_repeat('A', 1024)
            .pack('N', 1024).str_repeat('B', 1024)
            .pack('N', 452).str_repeat('C', 452)
            .pack('N', 0);
        $this->assertSame(bin2hex($expected), bin2hex($received));
    }

    public function test_found_is_infected_with_the_signature_name(): void
    {
        $result = $this->scanner("stream: Win.Test.EICAR_HDB-1 FOUND\0")->scan($this->stream('x'), 1);

        $this->assertTrue($result->isInfected());
        $this->assertSame('Win.Test.EICAR_HDB-1', $result->detail);
    }

    public function test_error_and_unknown_answers_are_errors(): void
    {
        $result = $this->scanner("INSTREAM size limit exceeded. ERROR\0")->scan($this->stream('x'), 1);
        $this->assertTrue($result->isError());
        $this->assertSame('clamd: INSTREAM size limit exceeded. ERROR', $result->detail);

        $this->assertTrue($this->scanner("stream: something odd\0")->scan($this->stream('x'), 1)->isError());
        $this->assertTrue($this->scanner(null)->scan($this->stream('x'), 1)->isError());
    }

    public function test_a_file_over_the_scanners_limit_is_an_error_before_connecting(): void
    {
        $called = false;
        $scanner = new ClamdScanner(['max_bytes' => 10, 'timeout' => 1], function () use (&$called) {
            $called = true;

            return false;
        });

        $this->assertTrue($scanner->scan($this->stream(str_repeat('x', 20)), 20)->isError());
        $this->assertFalse($called);
        // A size that lies is caught while streaming
        $this->assertTrue($this->scanner("stream: OK\0", ['max_bytes' => 1500])->scan($this->stream(str_repeat('x', 3000)), 100)->isError());
    }

    public function test_a_refused_connection_a_timeout_and_a_missing_socket_are_errors(): void
    {
        [$listener, $port] = $this->listener();
        fclose($listener);
        $refused = new ClamdScanner(['host' => '127.0.0.1', 'port' => $port, 'timeout' => 1]);
        $this->assertTrue($refused->scan($this->stream('x'), 1)->isError());

        // clamd takes the connection but never answers
        [, $silentPort] = $this->listener();
        $silent = new ClamdScanner(['host' => '127.0.0.1', 'port' => $silentPort, 'timeout' => 1]);
        $started = microtime(true);
        $result = $silent->scan($this->stream('x'), 1);
        $this->assertTrue($result->isError());
        $this->assertSame('The virus scanner timed out', $result->detail);
        $this->assertLessThan(10, microtime(true) - $started);

        $missing = new ClamdScanner(['socket' => '/nonexistent/clamav/clamd.ctl', 'timeout' => 1]);
        $this->assertSame('unix:///nonexistent/clamav/clamd.ctl', $missing->uri());
        $this->assertTrue($missing->scan($this->stream('x'), 1)->isError());
        $this->assertSame('tcp://127.0.0.1:3310', (new ClamdScanner([]))->uri());
    }

    public function test_ping_and_parsing(): void
    {
        $this->assertTrue($this->scanner("PONG\0")->ping());
        $this->assertFalse($this->scanner("NOPE\0")->ping());

        $scanner = new ClamdScanner([]);
        $this->assertTrue($scanner->parse('stream: OK')->isClean());
        $this->assertTrue($scanner->parse('1: stream: OK')->isClean());
        $this->assertSame('Eicar-Signature', $scanner->parse('stream: Eicar-Signature FOUND')->detail);
        $this->assertTrue($scanner->parse('')->isError());
    }

    public function test_an_upload_scanned_by_clamd_follows_its_answer(): void
    {
        $this->app->instance(Scanner::class, $this->scanner("stream: Win.Test.EICAR_HDB-1 FOUND\0"));
        $file = $this->store($this->pdf());
        $this->assertSame(StoredFile::INFECTED, $file->status);
        $this->assertSame('FOUND Win.Test.EICAR_HDB-1', $file->scan_result);
        Storage::disk('s3')->assertMissing($file->path);

        $this->app->instance(Scanner::class, $this->scanner(null));
        $this->assertSame(StoredFile::FAILED, $this->store($this->pdf())->status);

        [$listener, $port] = $this->listener();
        fclose($listener);
        $this->app->instance(Scanner::class, new ClamdScanner(['host' => '127.0.0.1', 'port' => $port, 'timeout' => 1, 'max_bytes' => 1048576]));
        $failed = $this->store($this->pdf());
        $this->assertSame(StoredFile::FAILED, $failed->status);
        $this->assertSame('The virus scanner could not be reached', $failed->scan_result);

        $this->app->instance(Scanner::class, $this->scanner("stream: OK\0"));
        $this->assertSame(StoredFile::CLEAN, $this->store($this->pdf())->status);
    }
}
