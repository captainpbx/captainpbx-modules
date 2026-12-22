<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

/** Talks to the script service on its own local socket, which only the web app may open. */
final class SocketScriptRunner implements ScriptRunner
{
    private const SOCKET = 'unix:///run/captain-scripts.sock';

    public function ask(array $request, int $seconds = 5): ?array
    {
        $socket = @stream_socket_client(self::SOCKET, $code, $message, 2);
        if ($socket === false) {
            return null;
        }
        try {
            stream_set_timeout($socket, $seconds);
            $body = json_encode($request, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            for ($sent = 0; $sent < strlen($body); $sent += $n) {
                $n = @fwrite($socket, substr($body, $sent));
                if ($n === false || $n === 0) {
                    return null;
                }
            }
            $reply = json_decode((string) stream_get_contents($socket), true);
        } finally {
            fclose($socket);
        }

        return is_array($reply) && ($reply['ok'] ?? false) === true ? $reply : null;
    }
}
