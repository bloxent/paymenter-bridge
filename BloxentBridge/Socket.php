<?php

namespace Paymenter\Extensions\Servers\BloxentBridge;

/** Reads the last lines of a console. A panel without our half hands them out only over the socket of its node, as the browser of the panel reads them. */
final class Socket
{
    private const int MOST = 80;

    /** @return list<string> */
    public static function lines(string $url, string $token, string $origin, float $seconds = 3.0): array
    {
        $is = parse_url($url);
        $safe = ($is['scheme'] ?? '') === 'wss';
        if (! in_array($is['scheme'] ?? '', ['ws', 'wss'], true) || ! isset($is['host'])) {
            return [];
        }
        $port = $is['port'] ?? ($safe ? 443 : 80);
        $until = microtime(true) + $seconds;
        $wire = @stream_socket_client(($safe ? 'tls' : 'tcp')."://{$is['host']}:$port", $no, $why, 2, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['peer_name' => trim($is['host'], '[]'), 'SNI_enabled' => true]]));
        if ($wire === false) {
            return [];
        }
        try {
            stream_set_timeout($wire, 2);
            $key = base64_encode(random_bytes(16));
            fwrite($wire, 'GET '.($is['path'] ?? '/').(isset($is['query']) ? "?{$is['query']}" : '')." HTTP/1.1\r\nHost: {$is['host']}:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nOrigin: ".preg_replace('~^(https?://[^/]+).*$~', '$1', $origin)."\r\n\r\n");
            $head = '';
            while (! str_contains($head, "\r\n\r\n") && strlen($head) < 8192 && ($one = fgets($wire, 2048)) !== false) {
                $head .= $one;
            }
            if (! preg_match('~^HTTP/1\.1 101 ~', $head) || ! str_contains($head, base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)))) {
                return [];
            }
            self::say($wire, ['event' => 'auth', 'args' => [$token]]);

            return self::listen($wire, $until);
        } finally {
            fclose($wire);
        }
    }

    /** @param resource $wire @return list<string> */
    private static function listen($wire, float $until): array
    {
        stream_set_blocking($wire, false);
        [$in, $text, $lines, $asked] = ['', '', [], false];
        $quiet = null;
        while (($now = microtime(true)) < $until && ($quiet === null || $now < $quiet)) {
            [$read, $write, $odd] = [[$wire], null, null];
            if (! @stream_select($read, $write, $odd, 0, 100_000)) {
                continue;
            }
            $more = fread($wire, 65536);
            if ($more === false || ($more === '' && feof($wire))) {
                break;
            }
            $in .= $more;
            if (strlen($in) > 8_000_000) {
                break;
            }
            while (($frame = self::frame($in)) !== null) {
                [$kind, $end, $body] = $frame;
                if ($kind === 8) {
                    break 2;
                }
                if ($kind === 9) {
                    self::frames($wire, 10, $body);

                    continue;
                }
                if ($kind > 2) {
                    continue;
                }
                $text .= $body;
                if (! $end) {
                    continue;
                }
                $said = json_decode($text, true);
                $text = '';
                $event = $said['event'] ?? '';
                if ($event === 'auth success' && ! $asked) {
                    $asked = true;
                    // A server that is silent answers nothing at all.
                    $quiet = microtime(true) + 0.8;
                    self::say($wire, ['event' => 'send logs', 'args' => [null]]);
                } elseif ($event === 'console output') {
                    foreach ((array) ($said['args'] ?? []) as $one) {
                        is_string($one) && $lines[] = mb_strcut(mb_scrub($one), 0, 2000);
                    }
                    $quiet = microtime(true) + 0.15;
                } elseif (in_array($event, ['jwt error', 'token expired', 'daemon error'], true)) {
                    break 2;
                }
            }
        }

        return array_slice($lines, -self::MOST);
    }

    /** Takes one whole frame from the front. @return array{int, bool, string}|null */
    private static function frame(string &$in): ?array
    {
        if (strlen($in) < 2) {
            return null;
        }
        [$a, $b] = [ord($in[0]), ord($in[1])];
        $long = $b & 127;
        $at = 2;
        if ($long === 126) {
            if (strlen($in) < 4) {
                return null;
            }
            $long = unpack('n', substr($in, 2, 2))[1];
            $at = 4;
        } elseif ($long === 127) {
            if (strlen($in) < 10) {
                return null;
            }
            $long = unpack('J', substr($in, 2, 8))[1];
            $at = 10;
        }
        if ($long < 0 || strlen($in) < $at + $long) {
            return null;
        }
        $body = substr($in, $at, $long);
        $in = substr($in, $at + $long);

        return [$a & 15, ($a & 128) !== 0, $body];
    }

    /** @param resource $wire */
    private static function say($wire, array $what): void
    {
        self::frames($wire, 1, (string) json_encode($what, JSON_UNESCAPED_SLASHES));
    }

    /** What a client sends is always masked. @param resource $wire */
    private static function frames($wire, int $kind, string $body): void
    {
        $long = strlen($body);
        $mask = random_bytes(4);
        $head = chr(128 | $kind).($long < 126 ? chr(128 | $long) : ($long < 65536 ? chr(254).pack('n', $long) : chr(255).pack('J', $long)));
        $out = $head.$mask.($body ^ str_pad('', $long, $mask));
        for ($n = 0; $out !== '' && $n < 200; $n++) {
            $sent = @fwrite($wire, $out);
            if ($sent === false) {
                return;
            }
            $out = substr($out, $sent);
            $sent === 0 && usleep(5000);
        }
    }
}
