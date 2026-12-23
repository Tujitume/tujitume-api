<?php

namespace App\Modules\SecureFiles\Scanners;

/**
 * ClamAV's daemon (clamd) over its INSTREAM protocol: "zINSTREAM\0", then chunks of <4-byte big-endian length><bytes>,
 * then a zero length; clamd answers "stream: OK", "stream: <signature> FOUND" or "... ERROR". Connects to a unix
 * socket (config clamd.socket) or to host:port. Every problem (no daemon, timeout, a file over clamd's
 * StreamMaxLength, an answer it does not know) is an error, so the file is marked failed and never clean.
 */
final class ClamdScanner implements Scanner
{
    /** @var \Closure(string $uri, int $timeout): (resource|false) */
    private \Closure $connector;

    public function __construct(private array $config, ?\Closure $connector = null)
    {
        $this->connector = $connector ?? static function (string $uri, int $timeout) {
            $errno = 0;
            $error = '';

            return @stream_socket_client($uri, $errno, $error, $timeout);
        };
    }

    public function name(): string
    {
        return 'clamd';
    }

    public function ready(): bool
    {
        return true;
    }

    public function maxBytes(): ?int
    {
        $max = (int) ($this->config['max_bytes'] ?? 0);

        return $max > 0 ? $max : null;
    }

    /** Where clamd listens: unix:///path or tcp://host:port */
    public function uri(): string
    {
        $socket = trim((string) ($this->config['socket'] ?? ''));
        if ($socket !== '') {
            return 'unix://'.$socket;
        }

        return 'tcp://'.((string) ($this->config['host'] ?? '127.0.0.1') ?: '127.0.0.1').':'.((int) ($this->config['port'] ?? 3310) ?: 3310);
    }

    /** clamd answers PING with PONG (secure-files:check) */
    public function ping(): bool
    {
        try {
            $connection = $this->open();
            if (! $connection) {
                return false;
            }
            $ok = $this->writeAll($connection, "zPING\0") && $this->readReply($connection) === 'PONG';
            fclose($connection);

            return $ok;
        } catch (\Throwable) {
            return false;
        }
    }

    public function scan($stream, int $size): ScanResult
    {
        if (! is_resource($stream)) {
            return ScanResult::error('The file could not be read');
        }
        $max = $this->maxBytes();
        if ($max !== null && $size > $max) {
            return ScanResult::error('The file is larger than the scanner accepts');
        }

        $connection = null;
        try {
            $connection = $this->open();
            if (! $connection) {
                return ScanResult::error('The virus scanner could not be reached');
            }
            if (! $this->writeAll($connection, "zINSTREAM\0")) {
                return ScanResult::error($this->timedOut($connection) ? 'The virus scanner timed out' : 'The virus scanner closed the connection');
            }

            $chunkBytes = max(1024, (int) ($this->config['chunk_bytes'] ?? 65536));
            $sent = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, $chunkBytes);
                if ($chunk === false) {
                    return ScanResult::error('The file could not be read');
                }
                if ($chunk === '') {
                    continue;
                }
                $sent += strlen($chunk);
                if ($max !== null && $sent > $max) {
                    return ScanResult::error('The file is larger than the scanner accepts');
                }
                if (! $this->writeAll($connection, pack('N', strlen($chunk)).$chunk)) {
                    // clamd stops reading when a limit is passed and says why before closing
                    $reply = $this->readReply($connection);

                    return ScanResult::error($reply !== null && $reply !== '' ? $this->errorText($reply) : 'The virus scanner closed the connection');
                }
            }
            if (! $this->writeAll($connection, pack('N', 0))) {
                return ScanResult::error('The virus scanner closed the connection');
            }

            $reply = $this->readReply($connection);
            if ($reply === null) {
                return ScanResult::error($this->timedOut($connection) ? 'The virus scanner timed out' : 'The virus scanner gave no answer');
            }

            return $this->parse($reply);
        } catch (\Throwable $e) {
            return ScanResult::error('The virus scanner failed');
        } finally {
            if (is_resource($connection)) {
                @fclose($connection);
            }
        }
    }

    /** "stream: OK" | "stream: Eicar-Signature FOUND" | anything else (ERROR replies, unknown text) */
    public function parse(string $reply): ScanResult
    {
        $reply = trim($reply);
        if (preg_match('/^(?:\d+: )?stream: OK$/', $reply)) {
            return ScanResult::clean('OK');
        }
        if (preg_match('/^(?:\d+: )?stream: (.+) FOUND$/', $reply, $match)) {
            return ScanResult::infected(trim($match[1]));
        }

        return ScanResult::error($this->errorText($reply));
    }

    /** @return resource|false */
    private function open()
    {
        $timeout = $this->timeout();
        $connection = ($this->connector)($this->uri(), $timeout);
        if (! is_resource($connection)) {
            return false;
        }
        stream_set_timeout($connection, $timeout);

        return $connection;
    }

    private function timeout(): int
    {
        return max(1, (int) ($this->config['timeout'] ?? 30));
    }

    /** @param resource $connection */
    private function writeAll($connection, string $data): bool
    {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $bytes = @fwrite($connection, substr($data, $written));
            if ($bytes === false || $bytes === 0) {
                return false;
            }
            $written += $bytes;
        }

        return true;
    }

    /**
     * The reply up to its NUL terminator (or the end of the connection); null when nothing came in time.
     *
     * @param resource $connection
     */
    private function readReply($connection): ?string
    {
        $reply = '';
        while (! feof($connection) && strlen($reply) < 4096) {
            $piece = @fread($connection, 1024);
            if ($piece === false) {
                break;
            }
            if ($piece === '') {
                if ($this->timedOut($connection)) {
                    break;
                }
                continue;
            }
            $reply .= $piece;
            $end = strpos($reply, "\0");
            if ($end !== false) {
                return trim(substr($reply, 0, $end));
            }
        }

        return $reply === '' ? null : trim($reply);
    }

    /** @param resource $connection */
    private function timedOut($connection): bool
    {
        return (bool) (stream_get_meta_data($connection)['timed_out'] ?? false);
    }

    private function errorText(string $reply): string
    {
        $reply = trim((string) preg_replace('/^(?:\d+: )?stream: /', '', trim($reply)));

        return 'clamd: '.($reply !== '' ? $reply : 'unknown answer');
    }
}
