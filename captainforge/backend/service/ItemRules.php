<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\Modules\CaptainForge\Config\CustomFileRenderer;

/** Checks what a person typed for a script or a dialplan piece. */
final class ItemRules
{
    public const WAYS = ['agi' => ['web', 'digits', 'code', 'remote'], 'dialplan' => ['dialplan']];
    public const LANGUAGES = ['python', 'php', 'shell', 'perl', 'node'];
    public const SOUNDS = ['beep', 'vm-password', 'vm-enter-num-to-call', 'vm-extension'];
    public const MAX_CODE = 60000;
    private const RESULT = '/^[A-Za-z0-9_-]{1,24}$/';

    /**
     * @param array<string, mixed> $payload
     * @return array{name: string, way: string, language: ?string, contents: string, settings: array<string, mixed>, results: list<string>, time_limit: int}
     */
    public static function clean(string $kind, array $payload): array
    {
        $errors = [];
        $text = static fn (string $key): string => is_scalar($payload[$key] ?? null) ? trim((string) $payload[$key]) : '';
        $name = $text('name');
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1f]/', $name) === 1) {
            $errors['name'] = ['Give it a name of up to 80 characters.'];
        }
        $way = $kind === 'dialplan' ? 'dialplan' : $text('way');
        if (!in_array($way, self::WAYS[$kind], true)) {
            throw new ValidationException(['way' => ['Choose what the script should do.']]);
        }
        $raw = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
        $settings = [];
        $language = null;
        $contents = '';
        if ($way === 'web') {
            $settings = self::web($raw, $errors);
        } elseif ($way === 'digits') {
            $settings = self::digits($raw, $errors);
        } elseif ($way === 'remote') {
            $settings = ['url' => self::string($raw, 'url')];
            if (preg_match('~^agi://([A-Za-z0-9.-]{1,253}|\[[0-9A-Fa-f:]+\])(?::\d{1,5})?(?:/[A-Za-z0-9._\~!$&\'()*+,;=:@%/?-]{0,300})?$~', $settings['url'], $m) !== 1) {
                $errors['url'] = ['Write the address like agi://10.0.0.5/lookup.'];
            } elseif (self::isThisServer($m[1])) {
                $errors['url'] = ['Addresses on this server itself are not allowed. Upload the script instead.'];
            }
        } else {
            $contents = rtrim(str_replace(["\r\n", "\r"], "\n", is_string($payload['contents'] ?? null) ? $payload['contents'] : ''));
            $most = $way === 'code' ? self::MAX_CODE : CustomFileRenderer::MAX_BYTES;
            if (trim($contents) === '') {
                $errors['contents'] = [$way === 'code' ? 'Write or upload a script.' : 'Write your dialplan.'];
            } elseif (strlen($contents) > $most) {
                $errors['contents'] = ['The text is too long. The limit is ' . number_format($most) . ' characters.'];
            } elseif (!mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
                $errors['contents'] = ['This is not a text file. Only scripts in plain text can be used.'];
            }
            if ($way === 'code') {
                $language = $text('language');
                if (!in_array($language, self::LANGUAGES, true)) {
                    $errors['language'] = ['Choose the language of the script.'];
                }
            }
        }
        $results = self::results($payload['results'] ?? [], $errors);
        $limit = (int) ($payload['time_limit'] ?? 10);
        if ($limit < 1 || $limit > 60) {
            $errors['time_limit'] = ['Choose 1 to 60 seconds.'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return ['name' => $name, 'way' => $way, 'language' => $language, 'contents' => $contents, 'settings' => $settings, 'results' => $results, 'time_limit' => $limit];
    }

    /**
     * @param array<string, list<string>> $errors
     * @return list<string>
     */
    private static function results(mixed $raw, array &$errors): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $one) {
            $one = is_scalar($one) ? trim((string) $one) : '';
            if (preg_match(self::RESULT, $one) !== 1) {
                $errors['results'] = ['An answer is one word of letters, numbers, - and _, up to 24 characters.'];
            } elseif (strtolower($one) === 'failed') {
                $errors['results'] = ['Failed is added for you.'];
            } else {
                $out[strtolower($one)] ??= $one;
            }
        }
        if (count($out) > 30) {
            $errors['results'] = ['Use up to 30 answers.'];
        }

        return array_values(array_map(strval(...), $out));
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function web(array $raw, array &$errors): array
    {
        $out = ['url' => self::address($raw, $errors), 'answer_field' => self::string($raw, 'answer_field'), 'key_name' => self::string($raw, 'key_name')];
        if (preg_match('/^[A-Za-z0-9_.-]{0,80}$/', $out['answer_field']) !== 1) {
            $errors['answer_field'] = ['Use the name of the field, such as status or customer.level.'];
        }
        if ($out['key_name'] !== '' && (preg_match('/^[A-Za-z][A-Za-z0-9-]{0,59}$/', $out['key_name']) !== 1 || in_array(strtolower($out['key_name']), ['host', 'content-length', 'connection', 'transfer-encoding'], true))) {
            $errors['key_name'] = ['Use a header name, such as Authorization or X-Api-Key.'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>
     */
    private static function digits(array $raw, array &$errors): array
    {
        $int = static function (string $key, int $default, int $least, int $most) use ($raw, &$errors): int {
            $value = $raw[$key] ?? $default;
            if (!is_numeric($value) || (int) $value < $least || (int) $value > $most) {
                $errors[$key] = ["Choose {$least} to {$most}."];

                return $default;
            }

            return (int) $value;
        };
        $out = [
            'sound' => self::string($raw, 'sound') ?: 'beep',
            'min' => $int('min', 1, 1, 20),
            'max' => $int('max', 10, 1, 20),
            'tries' => $int('tries', 3, 1, 9),
            'wait' => $int('wait', 8, 2, 30),
            'check' => self::string($raw, 'check') ?: 'none',
        ];
        if (!in_array($out['sound'], self::SOUNDS, true)) {
            $errors['sound'] = ['Choose one of the listed sounds.'];
        }
        if ($out['min'] > $out['max']) {
            $errors['max'] = ['This must not be smaller than the fewest digits.'];
        }
        if ($out['check'] === 'list') {
            $codes = is_array($raw['codes'] ?? null) ? $raw['codes'] : [];
            $out['codes'] = array_values(array_unique(array_filter(array_map(static fn (mixed $c): string => is_scalar($c) ? trim((string) $c) : '', $codes), static fn (string $c): bool => $c !== '')));
            if ($out['codes'] === [] || count($out['codes']) > 1000) {
                $errors['codes'] = ['Write 1 to 1,000 numbers.'];
            }
            foreach ($out['codes'] as $code) {
                if (preg_match('/^\d{1,20}$/', $code) !== 1 || strlen($code) < $out['min'] || strlen($code) > $out['max']) {
                    $errors['codes'] = ['Each number needs ' . $out['min'] . ' to ' . $out['max'] . ' digits, as set above.'];
                    break;
                }
            }
        } elseif ($out['check'] === 'web') {
            $out += self::web($raw, $errors);
        } elseif ($out['check'] !== 'none') {
            $errors['check'] = ['Choose how the number is checked.'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, list<string>> $errors
     */
    private static function address(array $raw, array &$errors): string
    {
        $url = self::string($raw, 'url');
        $parts = parse_url((string) preg_replace('/\{[a-z][A-Za-z0-9_]{0,39}\}/', '1', $url));
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if (strlen($url) > 1000 || preg_match('/[\s"<>\\\\^`\x00-\x1f]/', $url) === 1 || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || $host === '') {
            $errors['url'] = ['Write a full web address, such as https://crm.example.com/find?phone={caller}.'];
        } elseif (preg_match('~^https?://[^/?#]*[{}@]~', $url) === 1) {
            $errors['url'] = ['The server name must be fixed. Put values such as {caller} after it. A password belongs in the key field.'];
        } elseif (preg_match('/[{}]/', (string) preg_replace('/\{[a-z][A-Za-z0-9_]{0,39}\}/', '', $url)) === 1) {
            $errors['url'] = ['Write values like {caller}: small first letter, no spaces.'];
        } elseif (self::isThisServer($host)) {
            $errors['url'] = ['Addresses on this server itself are not allowed.'];
        }

        return $url;
    }

    private static function isThisServer(string $host): bool
    {
        $host = strtolower(trim($host, '[].'));

        return $host === 'localhost' || str_ends_with($host, '.localhost') || str_starts_with($host, '127.') || in_array($host, ['0.0.0.0', '::1', '::', '0'], true);
    }

    /** @param array<string, mixed> $raw */
    private static function string(array $raw, string $key): string
    {
        return is_scalar($raw[$key] ?? null) ? trim((string) $raw[$key]) : '';
    }
}
