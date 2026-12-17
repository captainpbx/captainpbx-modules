<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

/** What an agent may do during a call: name, description and JSON schema, the same for every vendor. */
final class AgentActions
{
    private const PROBLEMS = ['off_topic', 'abuse', 'trick', 'threat', 'spam'];

    /**
     * The actions of one call.
     *
     * @param list<array{key: string, name: string, when: string}> $transfers
     * @param array<string, mixed> $protection as the bridge gets it
     * @return list<array{name: string, description: string, parameters: array<string, mixed>, final?: bool}> final: must wait until the caller has finished speaking
     */
    public static function forCall(array $transfers, array $protection): array
    {
        $choices = implode('; ', array_map(static fn (array $t): string => $t['key'] . ' = ' . $t['name'] . ($t['when'] !== '' ? ' (' . $t['when'] . ')' : ''), $transfers));
        $problems = array_values(array_filter(self::PROBLEMS, static fn (string $k): bool => !in_array($k, ['threat', 'spam'], true) || !empty($protection[$k])));

        return self::make($problems, $transfers === [] ? null : 'Choices: ' . $choices, array_column($transfers, 'key'));
    }

    /** Every action an agent can have, for vendors that want them before a call. The call names the choices. */
    public static function all(): array
    {
        return self::make(self::PROBLEMS, 'Use only a key listed in your instructions.', []);
    }

    /**
     * @param list<string> $problems
     * @param list<string> $keys
     * @return list<array{name: string, description: string, parameters: array<string, mixed>, final?: bool}>
     */
    private static function make(array $problems, ?string $transfer, array $keys): array
    {
        $about = [
            'summary' => ['type' => 'string', 'description' => 'Short notes for staff: who called, what they need, every detail they gave (numbers, dates, addresses) and what was promised. Only what the caller really said.'],
            'caller_name' => ['type' => 'string', 'description' => 'The caller\'s name if they gave it, else empty.'],
            'topic' => ['type' => 'string', 'description' => 'What the call is about in two to four words.'],
            'urgency' => ['type' => 'string', 'enum' => ['low', 'normal', 'high'], 'description' => 'High only when waiting would harm the caller or the business.'],
        ];
        $out = [
            [
                'name' => 'save_notes',
                'description' => 'Save what you know so far, in silence. Use it once you know why they call, and again when something important is added, because callers may hang up at any time.',
                'parameters' => ['type' => 'object', 'properties' => $about, 'required' => ['summary', 'topic']],
            ],
            [
                'name' => 'end_call',
                'description' => 'End the call. Use "finished" when the caller is done, "blocked" only for abuse, spam, a recorded message, or when your instructions say so.',
                'parameters' => ['type' => 'object', 'properties' => ['result' => ['type' => 'string', 'enum' => ['finished', 'blocked'], 'description' => 'How the call ended.']] + $about, 'required' => ['result', 'summary', 'topic']],
                'final' => true,
            ],
            [
                'name' => 'report_caller',
                'description' => 'Report a problem with the caller, every time it happens. Do what the answer says.',
                'parameters' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => $problems, 'description' => 'The kind of problem, as your instructions explain.']], 'required' => ['kind']],
                'final' => true,
            ],
        ];
        if ($transfer !== null) {
            $out[] = [
                'name' => 'transfer_call',
                'description' => 'Send the caller to a person or team. ' . $transfer,
                'parameters' => ['type' => 'object', 'properties' => ['to' => ['type' => 'string', 'description' => 'The key of the choice.'] + ($keys !== [] ? ['enum' => $keys] : [])] + $about, 'required' => ['to', 'summary', 'topic']],
                'final' => true,
            ];
        }

        return $out;
    }
}
