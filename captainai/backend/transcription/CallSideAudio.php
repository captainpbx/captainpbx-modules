<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Transcription;

/**
 * Builds one stereo WAV from the caller and callee files MixMonitor writes
 * beside the mixed recording. Left is the caller (-in), right is the callee (-out).
 */
final class CallSideAudio
{
    public static function stereoBeside(string $mixedPath): ?string
    {
        if (!str_ends_with(strtolower($mixedPath), '.wav')) {
            return null;
        }
        $base = substr($mixedPath, 0, -4);
        $caller = $base . '-in.wav';
        $callee = $base . '-out.wav';
        if (!is_file($caller) || !is_file($callee)) {
            return null;
        }
        $dest = sys_get_temp_dir() . '/captain-stereo-' . bin2hex(random_bytes(6)) . '.wav';
        try {
            self::writeStereo($caller, $callee, $dest);
        } catch (\Throwable) {
            if (is_file($dest)) {
                @unlink($dest);
            }

            return null;
        }

        return $dest;
    }

    public static function writeStereo(string $leftPath, string $rightPath, string $dest): void
    {
        $left = self::pcmMono($leftPath);
        $right = self::pcmMono($rightPath);
        if ($left['rate'] !== $right['rate']) {
            throw new \RuntimeException('Caller and callee recordings use different sample rates');
        }
        $leftPcm = $left['pcm'];
        $rightPcm = $right['pcm'];
        $samples = max(intdiv(strlen($leftPcm), 2), intdiv(strlen($rightPcm), 2));
        if ($samples < 1) {
            throw new \RuntimeException('Caller and callee recordings are empty');
        }
        $stereo = '';
        $batch = 4096;
        for ($at = 0; $at < $samples; $at += $batch) {
            $count = min($batch, $samples - $at);
            $pairs = [];
            $off = $at * 2;
            for ($i = 0; $i < $count; $i++) {
                $byte = $off + ($i * 2);
                $pairs[] = strlen($leftPcm) >= $byte + 2 ? unpack('v', substr($leftPcm, $byte, 2))[1] : 0;
                $pairs[] = strlen($rightPcm) >= $byte + 2 ? unpack('v', substr($rightPcm, $byte, 2))[1] : 0;
            }
            $stereo .= pack('v*', ...$pairs);
        }
        $dataLen = strlen($stereo);
        $rate = $left['rate'];
        $header = 'RIFF'
            . pack('V', 36 + $dataLen)
            . 'WAVE'
            . 'fmt '
            . pack('VvvVVvv', 16, 1, 2, $rate, $rate * 4, 4, 16)
            . 'data'
            . pack('V', $dataLen);
        if (file_put_contents($dest, $header . $stereo) === false) {
            throw new \RuntimeException('Could not write stereo recording');
        }
    }

    /** @return array{rate: int, pcm: string} */
    public static function pcmMono(string $path): array
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('Cannot read recording');
        }
        try {
            $riff = fread($fh, 12);
            if (!is_string($riff) || strlen($riff) < 12 || substr($riff, 0, 4) !== 'RIFF' || substr($riff, 8, 4) !== 'WAVE') {
                throw new \RuntimeException('Recording is not a WAV file');
            }
            $format = 0;
            $channels = 0;
            $rate = 0;
            $bits = 0;
            $data = '';
            while (!feof($fh)) {
                $chunk = fread($fh, 8);
                if (!is_string($chunk) || strlen($chunk) < 8) {
                    break;
                }
                $id = substr($chunk, 0, 4);
                $size = unpack('V', substr($chunk, 4, 4))[1];
                $body = $size > 0 ? fread($fh, $size) : '';
                if (!is_string($body)) {
                    throw new \RuntimeException('Truncated WAV file');
                }
                if ($size % 2 === 1) {
                    fread($fh, 1);
                }
                if ($id === 'fmt ') {
                    if (strlen($body) < 16) {
                        throw new \RuntimeException('Recording format is incomplete');
                    }
                    $format = unpack('v', substr($body, 0, 2))[1];
                    $channels = unpack('v', substr($body, 2, 2))[1];
                    $rate = unpack('V', substr($body, 4, 4))[1];
                    $bits = unpack('v', substr($body, 14, 2))[1];
                } elseif ($id === 'data') {
                    $data = $body;
                    break;
                }
            }
        } finally {
            fclose($fh);
        }
        if ($format !== 1 || $channels !== 1 || $bits !== 16 || $rate < 8000) {
            throw new \RuntimeException('Recording is not 16-bit mono PCM');
        }

        return ['rate' => $rate, 'pcm' => $data];
    }
}
