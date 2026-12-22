<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\Modules\CaptainForge\Config\CustomFileRenderer;

/** Loads a change in a private Asterisk before it goes near the live one. */
final class ConfigCheckService
{
    public function __construct(
        private readonly ConfigurationManager $config,
        private readonly SystemAgent $agent,
    ) {
    }

    /**
     * @param list<ConfigFragment> $base
     * @param list<ConfigFragment> $next
     * @param int $above lines above the person's own text in the file
     * @return array{ok: bool, problems: list<array{code: string, line: int, name: string, text: string}>, warnings: list<array{code: string, line: int, name: string, text: string}>, applications: list<string>}
     */
    public function check(string $file, array $base, array $next, int $above = CustomFileRenderer::HEADER_LINES): array
    {
        $dir = rtrim($this->config->outputDirectory(), '/') . '-check';
        $this->config->write($dir . '/base', $base);
        $this->config->write($dir . '/next', $next);
        try {
            $result = $this->agent->call('asterisk.custom.check');
        } finally {
            // The copies hold phone passwords. Keep them only while the test runs.
            foreach (['base' => $base, 'next' => $next] as $sub => $fragments) {
                foreach ($fragments as $fragment) {
                    @unlink($dir . '/' . $sub . '/' . $fragment->filename);
                }
            }
        }
        if (!$result->ok) {
            return self::failed('check_unavailable', $result->error ?? '');
        }
        $data = $result->data;
        if (($data['base_started'] ?? true) !== true) {
            return self::failed('base_broken');
        }
        if (($data['started'] ?? false) !== true) {
            return self::failed('will_not_start');
        }
        $problems = [];
        foreach ((array) ($data['errors'] ?? []) as $text) {
            $problems[] = self::explain($file, (string) $text, $above);
        }
        // "Could not create an object" only repeats the line before it.
        $exact = array_values(array_filter($problems, static fn (array $p): bool => $p['code'] !== 'object_failed'));
        $problems = $exact !== [] ? $exact : $problems;
        foreach ((array) ($data['lost'] ?? []) as $id) {
            $problems[] = ['code' => 'phone_lost', 'line' => 0, 'name' => (string) $id, 'text' => ''];
        }

        return [
            'ok' => $problems === [],
            'problems' => $problems,
            'warnings' => array_map(static fn (mixed $text): array => self::explain($file, (string) $text, $above), array_values((array) ($data['warnings'] ?? []))),
            'applications' => array_values(array_map(strval(...), (array) ($data['applications'] ?? []))),
        ];
    }

    /** @return array{ok: bool, problems: list<array{code: string, line: int, name: string, text: string}>, warnings: array{}, applications: array{}} */
    private static function failed(string $code, string $text = ''): array
    {
        return ['ok' => false, 'problems' => [['code' => $code, 'line' => 0, 'name' => '', 'text' => $text]], 'warnings' => [], 'applications' => []];
    }

    /** @return array{code: string, line: int, name: string, text: string} */
    public static function explain(string $file, string $text, int $above = CustomFileRenderer::HEADER_LINES): array
    {
        $line = 0;
        if (preg_match('/line (\d+) of ' . preg_quote($file, '/') . '_custom(?:_general)?\.conf/', $text, $m) === 1) {
            $line = max(0, (int) $m[1] - $above);
        }
        if (preg_match("/^Could not find option suitable for category '.*' named '([^']*)'/", $text, $m) === 1) {
            return ['code' => 'unknown_option', 'line' => $line, 'name' => $m[1], 'text' => $text];
        }
        if (preg_match('/^Error parsing (.+?) at line \d+/', $text, $m) === 1) {
            return ['code' => 'bad_value', 'line' => $line, 'name' => $m[1], 'text' => $text];
        }
        if (preg_match("/^Could not create an object of type '.*' with id '([^']*)'/", $text, $m) === 1) {
            return ['code' => 'object_failed', 'line' => $line, 'name' => $m[1], 'text' => $text];
        }

        return ['code' => 'asterisk', 'line' => $line, 'name' => '', 'text' => $text];
    }
}
