<?php

namespace App\Feeds;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * heimdall-gusgato 0.11.0: free space on DAS 1, from the Beszel hub.
 *
 * The Beszel agent on barad-dûr reports the disk as an extra filesystem
 * (EXTRA_FILESYSTEMS=/Volumes/DAS 1__DAS 1). The hub is PocketBase: sign in as a
 * read-only Beszel user, find the system, read its newest stats record and the
 * oldest long-interval record from the last 14 days to work out how fast it fills.
 * Sizes from Beszel are in GiB.
 */
class DasSource extends Source
{
    private const TOKEN_CACHE = 'gusgato.beszel.token';

    private const TREND_DAYS = 14;

    public function interval(): int
    {
        return 300;
    }

    public function configured(): bool
    {
        return filled($this->config('das.url'))
            && filled($this->config('das.email'))
            && filled($this->config('das.password'));
    }

    public function fetch(?array $previous): array
    {
        $systemName = (string) $this->config('das.system', 'barad-dur');
        $system = $this->records('systems', '(name='.$this->quote($systemName).')', '', 1, 'id,name,status')[0] ?? null;
        if ($system === null) {
            throw new FeedError('Beszel has no system called "'.$systemName.'" that this user can see. Share it with the user in Beszel, or set BESZEL_SYSTEM.');
        }

        $latest = $this->latest((string) $system['id']);
        if ($latest === null) {
            throw new FeedError('Beszel has no recent stats for "'.$systemName.'" yet.');
        }

        [$name, $disk] = $this->pick($latest['stats']['efs'] ?? null);
        $total = (float) ($disk['d'] ?? 0);
        $used = (float) ($disk['du'] ?? 0);
        if ($total <= 0) {
            throw new FeedError('Beszel reports no size for "'.$name.'". Is the disk mounted?');
        }
        $free = max(0.0, $total - $used);

        [$fullInDays, $trendDays] = $this->trend((string) $system['id'], $name, $used, $free, (string) ($latest['created'] ?? ''));

        return [
            'name' => mb_substr($name, 0, 40),
            'total_gib' => round($total, 1),
            'used_gib' => round($used, 1),
            'free_gib' => round($free, 1),
            'percent' => round($used / $total * 100, 1),
            'full_in_days' => $fullInDays,
            'trend_days' => $trendDays,
            'host_up' => ($system['status'] ?? 'up') === 'up',
            'measured_at' => $this->time((string) ($latest['created'] ?? '')),
        ];
    }

    /** Newest stats record: the 1-minute one, or the 10-minute one when 1-minute records are off. */
    private function latest(string $systemId): ?array
    {
        foreach (['1m', '10m'] as $type) {
            $filter = '(system='.$this->quote($systemId).' && type='.$this->quote($type).')';
            $record = $this->records('system_stats', $filter, '-created', 1, 'stats,created')[0] ?? null;
            if ($record !== null && is_array($record['stats'] ?? null)) {
                return $record;
            }
        }

        return null;
    }

    /**
     * The extra filesystem named in BESZEL_FILESYSTEM, or the only one there is.
     *
     * @return array{0: string, 1: array}
     */
    private function pick(mixed $efs): array
    {
        if (! is_array($efs) || $efs === []) {
            throw new FeedError('Beszel reports no extra disks for this system. Add EXTRA_FILESYSTEMS=/Volumes/DAS 1__DAS 1 to the Beszel agent.');
        }

        $wanted = (string) $this->config('das.filesystem', 'DAS 1');
        foreach ($efs as $key => $disk) {
            if (is_array($disk) && strcasecmp((string) $key, $wanted) === 0) {
                return [(string) $key, $disk];
            }
        }
        if (count($efs) === 1 && is_array(reset($efs))) {
            return [(string) array_key_first($efs), reset($efs)];
        }

        $names = implode(', ', array_map(fn ($k) => '"'.mb_substr((string) $k, 0, 30).'"', array_keys($efs)));
        throw new FeedError('Beszel has no disk called "'.$wanted.'" (it has '.$names.'). Set BESZEL_FILESYSTEM.');
    }

    /**
     * Days until full at the rate of the last two weeks (null when it isn't filling or there is
     * under a day of history), and how many days of history that rate is based on.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function trend(string $systemId, string $name, float $used, float $free, string $latestCreated): array
    {
        $since = now()->subDays(self::TREND_DAYS)->utc()->format('Y-m-d H:i:s');
        $filter = '(system='.$this->quote($systemId).' && type="480m" && created>='.$this->quote($since).')';
        $old = $this->records('system_stats', $filter, 'created', 1, 'stats,created')[0] ?? null;
        $oldUsed = $old['stats']['efs'][$name]['du'] ?? null;
        if (! is_numeric($oldUsed)) {
            return [null, null];
        }

        $then = strtotime((string) ($old['created'] ?? ''));
        $now = strtotime($latestCreated) ?: time();
        $days = $then ? ($now - $then) / 86400 : 0;
        if ($days < 1) {
            return [null, null];
        }

        $perDay = ($used - (float) $oldUsed) / $days;
        $fullIn = $perDay > 0.05 ? (int) ceil($free / $perDay) : null;

        return [$fullIn, (int) round($days)];
    }

    private function records(string $collection, string $filter, string $sort, int $perPage, string $fields): array
    {
        $query = array_filter([
            'filter' => $filter,
            'sort' => $sort,
            'perPage' => $perPage,
            'page' => 1,
            'fields' => $fields,
            'skipTotal' => 1,
        ], fn ($v) => $v !== '');
        $path = '/api/collections/'.$collection.'/records';

        $response = $this->get($path, $query, $this->token());
        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget(self::TOKEN_CACHE);
            $response = $this->get($path, $query, $this->token());
        }
        if (! $response->successful()) {
            throw new FeedError('Beszel answered '.$response->status().'.');
        }

        $items = $response->json('items');
        if (! is_array($items)) {
            throw new FeedError('Beszel sent something unexpected.');
        }

        return $items;
    }

    /** Sign in as the read-only user, reusing the token for up to an hour. */
    private function token(): string
    {
        $cached = Cache::get(self::TOKEN_CACHE);
        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (Throwable) {
                Cache::forget(self::TOKEN_CACHE);
            }
        }

        try {
            $response = $this->client()->post($this->url('/api/collections/users/auth-with-password'), [
                'identity' => (string) $this->config('das.email'),
                'password' => (string) $this->config('das.password'),
            ]);
        } catch (ConnectionException) {
            throw new FeedError('Could not reach Beszel.');
        }
        if (! $response->successful()) {
            throw new FeedError('Beszel refused the sign-in ('.$response->status().'). Check BESZEL_EMAIL and BESZEL_PASSWORD.');
        }

        $token = $response->json('token');
        if (! is_string($token) || $token === '') {
            throw new FeedError('Beszel sign-in returned no token.');
        }
        Cache::put(self::TOKEN_CACHE, Crypt::encryptString($token), 3600);

        return $token;
    }

    private function get(string $path, array $query, string $token): Response
    {
        try {
            return $this->client()->withHeaders(['Authorization' => $token])->get($this->url($path), $query);
        } catch (ConnectionException) {
            throw new FeedError('Could not reach Beszel.');
        }
    }

    private function client(): PendingRequest
    {
        return Http::timeout(8)->acceptJson();
    }

    private function url(string $path): string
    {
        return rtrim((string) $this->config('das.url'), '/').$path;
    }

    /** A PocketBase filter string literal. */
    private function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    private function time(string $value): ?string
    {
        $ts = strtotime($value);

        return $ts ? date(DATE_ATOM, $ts) : null;
    }
}
