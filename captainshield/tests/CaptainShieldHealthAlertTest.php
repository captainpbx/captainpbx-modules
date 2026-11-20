<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Tests;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Schema\Blueprint;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Mail\NullMailer;
use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Ops\SystemAgentResult;
use CaptainPbx\Modules\CaptainShield\Service\CaptainShieldHealthAlert;
use CaptainPbx\Tests\Database\Support\Harness;
use CaptainPbx\Tests\Database\Support\RecordingAuditHook;
use PHPUnit\Framework\TestCase;

final class CaptainShieldHealthAlertTest extends TestCase
{
    public function testSipChainPublishesWatchAlertWithShieldLink(): void
    {
        $center = $this->center();
        $alert = new CaptainShieldHealthAlert($this->agent('drop_before_allow'), $center, 'prod');
        $alert->sync();

        $rows = $center->listForWorkspace(null, null, 20);
        self::assertCount(1, $rows);
        self::assertSame('SIP firewall is blocking phones', $rows[0]['title'] ?? null);
        self::assertSame('critical', $rows[0]['severity'] ?? null);
        self::assertSame(CaptainShieldHealthAlert::DEDUPE_SIP, $rows[0]['dedupe_key'] ?? null);
        self::assertSame('/captain-shield', $rows[0]['href'] ?? null);
        self::assertSame('Open Captain Shield', $rows[0]['action'] ?? null);
        self::assertStringContainsString('Re-apply live firewall', (string) ($rows[0]['body'] ?? ''));

        $alert->sync();
        self::assertCount(1, $center->listForWorkspace(null, null, 20));
    }

    public function testMissingChainPublishesNftAlert(): void
    {
        $center = $this->center();
        $alert = new CaptainShieldHealthAlert($this->agent('missing'), $center, 'prod');
        $alert->sync();

        $rows = $center->listForWorkspace(null, null, 20);
        self::assertCount(1, $rows);
        self::assertSame('Host firewall is not running', $rows[0]['title'] ?? null);
        self::assertSame(CaptainShieldHealthAlert::DEDUPE_NFT, $rows[0]['dedupe_key'] ?? null);
        self::assertSame('/captain-shield', $rows[0]['href'] ?? null);
    }

    public function testHealthyChainDismissesAlerts(): void
    {
        $center = $this->center();
        $down = new CaptainShieldHealthAlert($this->agent('drop_only'), $center, 'prod');
        $down->sync();
        self::assertCount(1, $center->listForWorkspace(null, null, 20));

        $up = new CaptainShieldHealthAlert($this->agent('ok'), $center, 'prod');
        $up->sync();
        self::assertCount(0, $center->listForWorkspace(null, null, 20));
    }

    public function testGeoLoadFailurePublishesDashboardAlertAndClearsWhenReady(): void
    {
        $center = $this->center();
        $loading = new CaptainShieldHealthAlert($this->agent('ok', 'loading'), $center, 'prod');
        $loading->sync();
        self::assertCount(0, $center->listForWorkspace(null, null, 20));

        $failed = new CaptainShieldHealthAlert($this->agent('ok', 'failed'), $center, 'prod');
        $failed->sync();
        $rows = $center->listForWorkspace(null, null, 20);
        self::assertCount(1, $rows);
        self::assertSame('Country filter did not finish', $rows[0]['title'] ?? null);
        self::assertSame('warning', $rows[0]['severity'] ?? null);
        self::assertSame(CaptainShieldHealthAlert::DEDUPE_GEO, $rows[0]['dedupe_key'] ?? null);
        self::assertSame('/captain-shield', $rows[0]['href'] ?? null);
        self::assertStringContainsString('allow list is already active', (string) ($rows[0]['body'] ?? ''));

        $ready = new CaptainShieldHealthAlert($this->agent('ok', 'ok'), $center, 'prod');
        $ready->sync();
        self::assertCount(0, $center->listForWorkspace(null, null, 20));
    }

    public function testTestEnvironmentDoesNotPublish(): void
    {
        $center = $this->center();
        $alert = new CaptainShieldHealthAlert($this->agent('missing'), $center, 'test');
        $alert->sync();
        self::assertCount(0, $center->listForWorkspace(null, null, 20));
    }

    private function center(): NotificationCenter
    {
        $harness = Harness::sqlite(false);
        $harness->schema->create('captaincore_notifications', TableKind::SYSTEM, function (Blueprint $table): void {
            $table->ulid('recipient_user_id')->nullable();
            $table->ulid('subject_tenant_id')->nullable();
            $table->string('severity', 16);
            $table->string('category', 64);
            $table->string('title', 200);
            $table->text('body');
            $table->string('source_module', 64)->nullable();
            $table->string('dedupe_key', 190)->nullable();
            $table->datetime('read_at')->nullable();
            $table->datetime('dismissed_at')->nullable();
            $table->datetime('email_sent_at')->nullable();
            $table->json('meta_json')->nullable();
        });

        $factory = new RecordsFactory($harness->connection, new RecordingAuditHook(), $harness->clock);

        return new NotificationCenter($factory, $harness->clock, new NullMailer());
    }

    private function agent(string $chain, string $geoLoad = 'off'): SystemAgent
    {
        return new class ($chain, $geoLoad) implements SystemAgent {
            public function __construct(
                private readonly string $chain,
                private readonly string $geoLoad,
            ) {
            }

            public function available(): bool
            {
                return true;
            }

            public function call(string $verb, array $args = []): SystemAgentResult
            {
                $ok = $this->chain === 'ok';

                return new SystemAgentResult(
                    $ok,
                    'sip-check',
                    $ok ? null : 'sip unhealthy',
                    [
                        'sip_chain' => $this->chain,
                        'sip_allow_accept' => $ok ? 'yes' : 'no',
                        'sip_drop_packets' => 4,
                        'geo_load' => $this->geoLoad,
                        'geo_load_message' => $this->geoLoad === 'failed'
                            ? 'Country filter did not finish. The allow list is still active. Open Captain Shield and apply again.'
                            : '',
                    ],
                );
            }
        };
    }
}
