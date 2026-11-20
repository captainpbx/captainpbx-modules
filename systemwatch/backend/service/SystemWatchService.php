<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Service;

use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\SystemWatch\WidgetProvider;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use Traversable;

final class SystemWatchService
{
    /** @var list<WidgetProvider> */
    private readonly array $widgets;

    /**
     * @param iterable<WidgetProvider> $widgets
     */
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly CurrentTenant $current,
        iterable $widgets,
    ) {
        $list = [];
        foreach ($widgets instanceof Traversable ? iterator_to_array($widgets) : $widgets as $widget) {
            if ($widget instanceof WidgetProvider) {
                $list[] = $widget;
            }
        }
        $this->widgets = $list;
    }

    /**
     * Authenticated SystemWatch payload. Always pulls live widget data.
     *
     * @return array{generated_at: string, widgets: list<array<string, mixed>>}
     */
    public function snapshot(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'systemwatch.read');

        return $this->pull();
    }

    /**
     * Widget shells only - no live probes. The UI paints tiles from this, then loads each widget.
     *
     * @return array{workspace: string, widgets: list<array<string, mixed>>}
     */
    public function catalog(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'systemwatch.read');
        $workspace = $this->workspace();
        $tiles = [];
        foreach ($this->forWorkspace($workspace) as $widget) {
            $tiles[] = $this->meta($widget);
        }
        usort($tiles, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return [
            'workspace' => $workspace,
            'widgets' => $tiles,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function widget(string $id): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'systemwatch.read');
        $workspace = $this->workspace();
        foreach ($this->forWorkspace($workspace) as $widget) {
            if ($widget->id() === $id) {
                return $this->tile($widget) + ['generated_at' => gmdate('c')];
            }
        }

        throw new NotFoundException('Widget not found');
    }

    /**
     * Pull widget data now (CLI collector; HTTP must call snapshot()).
     *
     * @return array{generated_at: string, widgets: list<array<string, mixed>>}
     */
    public function pull(): array
    {
        $workspace = $this->workspace();
        $tiles = [];
        foreach ($this->forWorkspace($workspace) as $widget) {
            $tiles[] = $this->tile($widget);
        }
        usort($tiles, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        $payload = [
            'generated_at' => gmdate('c'),
            'workspace' => $workspace,
            'widgets' => $tiles,
        ];
        $this->persist($payload);

        return $payload;
    }

    /**
     * @return list<WidgetProvider>
     */
    private function forWorkspace(string $workspace): array
    {
        $out = [];
        foreach ($this->widgets as $widget) {
            if (in_array($workspace, $widget->workspaces(), true)) {
                $out[] = $widget;
            }
        }

        return $out;
    }

    private function workspace(): string
    {
        return $this->current->context()->isTenant() ? 'tenant' : 'system';
    }

    /**
     * @return array{id: string, title: string, order: int, w: int, h: int}
     */
    private function meta(WidgetProvider $widget): array
    {
        $layout = $widget->defaultLayout();

        return [
            'id' => $widget->id(),
            'title' => $widget->title(),
            'order' => (int) ($layout['order'] ?? 100),
            'w' => (int) ($layout['w'] ?? 6),
            'h' => (int) ($layout['h'] ?? 3),
        ];
    }

    /**
     * @return array{id: string, title: string, order: int, w: int, h: int, data: array<string, mixed>}
     */
    private function tile(WidgetProvider $widget): array
    {
        try {
            $data = $widget->data();
        } catch (\Throwable) {
            $data = ['error' => 'unavailable'];
        }

        return $this->meta($widget) + ['data' => $data];
    }

    /**
     * @param array{generated_at: string, widgets: list<array<string, mixed>>} $payload
     */
    private function persist(array $payload): void
    {
        $path = $this->storePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        @file_put_contents($path, $json, LOCK_EX);
    }

    private function storePath(): string
    {
        $dir = getenv('CAPTAIN_DATADIR');
        if (!is_string($dir) || $dir === '') {
            return sys_get_temp_dir() . '/captain-systemwatch-last.json';
        }
        $dirPath = rtrim($dir, '/') . '/systemwatch';
        if (!is_dir($dirPath) && @mkdir($dirPath, 0750, true) === false) {
            return sys_get_temp_dir() . '/captain-systemwatch-last.json';
        }
        if (!is_writable($dirPath)) {
            return sys_get_temp_dir() . '/captain-systemwatch-last.json';
        }

        return $dirPath . '/last.json';
    }
}
