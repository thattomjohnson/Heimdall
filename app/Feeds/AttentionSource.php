<?php

namespace App\Feeds;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * heimdall-gusgato 0.11.1: one list of what needs a look.
 *
 * - Uptime Kuma: monitors whose monitor_status is 0 (down), read from its Prometheus
 *   /metrics page with an API key (basic auth, the key as the password).
 * - Portainer, per host: environments that are down, and containers that report
 *   "(unhealthy)", are restarting or dead, or exited with a non-zero code. A container
 *   that exited with 0 was stopped on purpose and is left out.
 * A source that can't be reached is listed as a problem itself, so silence never looks
 * like "all clear". Links point at the app or the Portainer page for the container.
 */
class AttentionSource extends Source
{
    private const MAX_ITEMS = 50;

    public function interval(): int
    {
        return 60;
    }

    public function configured(): bool
    {
        return $this->kumaConfigured() || $this->portainers() !== [];
    }

    public function fetch(?array $previous): array
    {
        $items = [];
        $checked = ['monitors' => 0, 'containers' => 0];
        $reached = 0;
        $sources = 0;

        if ($this->kumaConfigured()) {
            $sources++;
            try {
                [$down, $count] = $this->kuma();
                $items = array_merge($items, $down);
                $checked['monitors'] = $count;
                $reached++;
            } catch (FeedError $e) {
                $items[] = $this->item('source', 'Uptime Kuma', $e->getMessage(), null, $this->link((string) $this->config('attention.kuma.url')));
            }
        }

        foreach ($this->portainers() as $portainer) {
            $sources++;
            try {
                [$found, $count] = $this->portainer($portainer);
                $items = array_merge($items, $found);
                $checked['containers'] += $count;
                $reached++;
            } catch (FeedError $e) {
                $items[] = $this->item('source', 'Portainer', $e->getMessage(), $portainer['name'], $this->link($portainer['url']));
            }
        }

        if ($reached === 0) {
            throw new FeedError($sources === 1 ? ($items[0]['detail'] ?? 'Could not check anything.') : 'Could not reach Uptime Kuma or any Portainer.');
        }

        return [
            'items' => array_slice($items, 0, self::MAX_ITEMS),
            'more' => max(0, count($items) - self::MAX_ITEMS),
            'checked' => $checked,
        ];
    }

    /** @return array{0: array, 1: int} down monitors, and how many monitors there are */
    private function kuma(): array
    {
        $url = rtrim((string) $this->config('attention.kuma.url'), '/');
        try {
            $response = $this->client()->withBasicAuth('', (string) $this->config('attention.kuma.api_key'))
                ->accept('text/plain')->get($url.'/metrics');
        } catch (ConnectionException) {
            throw new FeedError('Could not reach Uptime Kuma.');
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new FeedError('Uptime Kuma refused the API key. Check KUMA_API_KEY.');
        }
        if (! $response->successful()) {
            throw new FeedError('Uptime Kuma answered '.$response->status().'.');
        }

        $down = [];
        $count = 0;
        foreach (preg_split('/\R/', $response->body()) as $line) {
            if (! preg_match('/^monitor_status\{(.*)\}\s+([0-9.]+)\s*$/', $line, $m)) {
                continue;
            }
            $count++;
            if ((int) $m[2] !== 0) {
                continue;
            }
            $labels = $this->labels($m[1]);
            $target = $labels['monitor_url'] ?? '';
            $down[] = $this->item(
                'monitor',
                $labels['monitor_name'] ?? 'Monitor',
                'Down in Uptime Kuma',
                null,
                $this->link($target) ?? $this->link($url.'/dashboard/'.($labels['monitor_id'] ?? ''))
            );
        }

        return [$down, $count];
    }

    /** @return array{0: array, 1: int} problems on this Portainer, and how many containers it has */
    private function portainer(array $portainer): array
    {
        $endpoints = $this->portainerGet($portainer, '/api/endpoints');
        $found = [];
        $count = 0;

        foreach ($endpoints as $endpoint) {
            if (! is_array($endpoint) || ! isset($endpoint['Id'])) {
                continue;
            }
            $envName = (string) ($endpoint['Name'] ?? 'environment');
            $where = count($endpoints) > 1 ? $portainer['name'].' · '.$envName : $portainer['name'];
            if ((int) ($endpoint['Status'] ?? 1) !== 1) {
                $found[] = $this->item('host', $envName, 'Portainer environment is down', $portainer['name'], $this->link($portainer['url'].'/#!/home'));

                continue;
            }

            $containers = $this->portainerGet($portainer, '/api/endpoints/'.(int) $endpoint['Id'].'/docker/containers/json?all=1');
            foreach ($containers as $container) {
                if (! is_array($container)) {
                    continue;
                }
                $count++;
                $problem = $this->containerProblem($container);
                if ($problem === null) {
                    continue;
                }
                $name = ltrim((string) (($container['Names'] ?? [])[0] ?? substr((string) ($container['Id'] ?? ''), 0, 12)), '/');
                $found[] = $this->item(
                    'container',
                    $name,
                    $problem,
                    $where,
                    $this->link($portainer['url'].'/#!/'.(int) $endpoint['Id'].'/docker/containers/'.rawurlencode((string) ($container['Id'] ?? '')))
                );
            }
        }

        return [$found, $count];
    }

    private function containerProblem(array $container): ?string
    {
        $state = strtolower((string) ($container['State'] ?? ''));
        $status = (string) ($container['Status'] ?? '');

        if ($state === 'running' && str_contains(strtolower($status), '(unhealthy)')) {
            return 'Unhealthy';
        }
        if ($state === 'restarting') {
            return 'Keeps restarting';
        }
        if ($state === 'dead') {
            return 'Dead';
        }
        if ($state === 'exited' && preg_match('/Exited \((\d+)\)/', $status, $m) && (int) $m[1] !== 0) {
            return 'Stopped with error '.$m[1];
        }

        return null;
    }

    private function portainerGet(array $portainer, string $path): array
    {
        try {
            $response = $this->client()->withHeaders(['X-API-Key' => $portainer['api_key']])
                ->get(rtrim($portainer['url'], '/').$path);
        } catch (ConnectionException) {
            throw new FeedError('Could not reach Portainer.');
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new FeedError('Portainer refused the access token. Check its API key.');
        }
        if (! $response->successful()) {
            throw new FeedError('Portainer answered '.$response->status().'.');
        }
        $data = $response->json();
        if (! is_array($data)) {
            throw new FeedError('Portainer sent something unexpected.');
        }

        return $data;
    }

    /** @return array<int, array{name: string, url: string, api_key: string}> */
    private function portainers(): array
    {
        $list = [];
        foreach ((array) $this->config('attention.portainers', []) as $p) {
            if (is_array($p) && filled($p['url'] ?? null) && filled($p['api_key'] ?? null)) {
                $list[] = ['name' => (string) ($p['name'] ?? 'Portainer'), 'url' => rtrim((string) $p['url'], '/'), 'api_key' => (string) $p['api_key']];
            }
        }

        return $list;
    }

    private function kumaConfigured(): bool
    {
        return filled($this->config('attention.kuma.url')) && filled($this->config('attention.kuma.api_key'));
    }

    /** Prometheus labels: name="value", with \" \\ and \n escapes. */
    private function labels(string $raw): array
    {
        $labels = [];
        preg_match_all('/(\w+)="((?:[^"\\\\]|\\\\.)*)"/', $raw, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $key, $value]) {
            $labels[$key] = stripcslashes($value);
        }

        return $labels;
    }

    private function item(string $kind, string $title, string $detail, ?string $where, ?string $link): array
    {
        return [
            'kind' => $kind,
            'title' => mb_substr($title, 0, 80),
            'detail' => mb_substr($detail, 0, 120),
            'where' => $where,
            'link' => $link,
        ];
    }

    /** Only plain http(s) links go to the browser. */
    private function link(?string $url): ?string
    {
        $url = trim((string) $url);

        return preg_match('#^https?://[^\s"<>]+$#i', $url) ? mb_substr($url, 0, 500) : null;
    }

    private function client(): PendingRequest
    {
        return Http::timeout(8)->acceptJson()
            ->withOptions(['verify' => (bool) $this->config('attention.verify_tls', false)]);
    }
}
