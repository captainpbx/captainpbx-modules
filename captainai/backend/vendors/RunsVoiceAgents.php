<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Vendors;

/**
 * A vendor that holds live phone calls. Captain decides what the agent knows and may do (the call spec
 * built by AgentSessions: prompt, greeting, language, voice, actions, limits). The vendor only adds how
 * to reach it. The live audio runs through the bridge adapter portal-events/agent-<id>.js.
 */
interface RunsVoiceAgents extends AiVendor
{
    /**
     * Settings an operator can choose for voice agents on this vendor, shown as fields on the platform screen.
     * label and help are translation keys. type is "select" (with choices) or "text".
     *
     * @return list<array{key: string, label: string, help: string, type: string, default: string, choices?: list<array{value: string, label: string}>, pattern?: string}>
     */
    public function agentSettings(): array;

    /**
     * Voices an agent can use. Null when the vendor could not be reached.
     * sample is the https address of a short recording people can listen to; group is a heading in the list.
     *
     * @return list<array{id: string, label: string, language: string, gender?: string, sample?: string, group?: string}>|null
     */
    public function agentVoices(string $apiKey): ?array;

    /**
     * The voice for a call: the chosen one when it belongs to this vendor, else a good one for the language.
     * Agents keep their voice when the platform changes vendor, so any text can come in. No network here.
     */
    public function agentVoice(string $voice, string $language): string;

    /**
     * What the bridge adapter needs on top of the call spec, for example models or a one-time address.
     * Keys must not clash with the call spec.
     *
     * @param array<string, string> $settings saved values of agentSettings(), defaults filled in
     * @param array<string, mixed> $state what PreparesVoiceAgents::setup() returned
     * @return array<string, mixed>
     */
    public function agentConnection(string $apiKey, array $settings, array $state = []): array;

    /** The model name kept with each call for reports. @param array<string, string> $settings */
    public function agentModel(array $settings): string;
}
