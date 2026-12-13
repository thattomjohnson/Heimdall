<?php

namespace App\Status;

use App\Item;
use App\ItemStatus;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Pool;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * heimdall-gusgato: checks every tile's address from the server and stores up or down.
 *
 * Up means any 2xx or 3xx answer within TIMEOUT seconds. Redirects are not followed,
 * and the body is never read: the request is cut off as soon as the status line
 * arrives. Only the state, code, time and a short reason are kept, so a check can't
 * be used to read a page.
 *
 * Unlike SafeUrlFetcher this has to reach LAN apps, so private addresses (RFC 1918,
 * Tailscale's 100.64/10, IPv6 ULA) are allowed. Loopback, link-local (which includes
 * cloud metadata at 169.254.169.254), unspecified, multicast and broadcast addresses
 * are refused, and the address that was checked is the one connected to.
 */
class StatusChecker
{
    public const TIMEOUT = 5;

    public const CONCURRENCY = 8;

    public const LAST_RUN_KEY = 'gusgato:status:last_run';

    private ?HandlerStack $handler;

    public function __construct(?HandlerStack $handler = null)
    {
        $this->handler = $handler;
    }

    /**
     * Check every tile and store the results. Returns counts for the console.
     *
     * @return array{up: int, down: int, skipped: int}
     */
    public function run(): array
    {
        // Library entries (0.10.0) are never shown; only users' tiles are checked.
        $items = Item::withoutGlobalScope('user_id')
            ->where('type', 0)
            ->where('user_id', '!=', Item::LIBRARY_USER)
            ->whereNull('deleted_at')
            ->get(['id', 'url', 'status_url']);

        // Several tiles can point at the same address: check it once.
        $targets = [];
        $skip = [];
        foreach ($items as $item) {
            $target = $item->statusTarget();
            if ($target === null) {
                $skip[] = $item->id;
            } else {
                $targets[$target][] = $item->id;
            }
        }

        $results = $this->checkAll(array_keys($targets));
        $now = now();
        $counts = ['up' => 0, 'down' => 0, 'skipped' => count($skip)];

        foreach ($targets as $url => $ids) {
            $result = $results[$url];
            foreach ($ids as $id) {
                ItemStatus::updateOrCreate(['item_id' => $id], $result + ['checked_at' => $now]);
                $counts[$result['state']]++;
            }
        }

        // Tiles with nothing to check, and tiles that are gone, keep no old result.
        ItemStatus::whereIn('item_id', $skip)
            ->orWhereNotIn('item_id', $items->pluck('id'))
            ->delete();

        Cache::forever(self::LAST_RUN_KEY, $now->toIso8601String());

        return $counts;
    }

    /**
     * @param  string[]  $urls
     * @return array<string, array{state: string, http_code: int|null, latency_ms: int|null, error: string|null}>
     */
    public function checkAll(array $urls): array
    {
        $results = [];
        $codes = [];
        $started = [];
        $client = new Client(array_filter([
            'handler' => $this->handler,
            'http_errors' => false,
            'allow_redirects' => false,
            'verify' => false, // LAN apps often have self-signed certificates
            'timeout' => self::TIMEOUT,
            'connect_timeout' => self::TIMEOUT,
            // Always connect directly: a proxy from the environment would neither reach
            // LAN apps nor respect the pinned address.
            'proxy' => '',
            'headers' => ['User-Agent' => 'Heimdall status check'],
        ], fn ($v) => $v !== null));

        $requests = function () use ($urls, $client, &$results, &$codes, &$started) {
            foreach ($urls as $url) {
                try {
                    $pin = $this->pin($url);
                } catch (BlockedTarget $e) {
                    $results[$url] = self::down($e->getMessage());

                    continue;
                }

                yield $url => function () use ($url, $pin, $client, &$codes, &$started) {
                    $started[$url] = microtime(true);
                    $options = [
                        // Stop at the status line; the page itself is never downloaded.
                        'on_headers' => function (ResponseInterface $response) use ($url, &$codes, &$started) {
                            $codes[$url] = [$response->getStatusCode(), self::ms($started[$url])];
                            throw new RuntimeException('status line received');
                        },
                    ];
                    if ($pin !== null) {
                        $options['curl'] = [CURLOPT_RESOLVE => [$pin]];
                    }

                    return $client->getAsync($url, $options);
                };
            }
        };

        $settle = function ($outcome, string $url) use (&$results, &$codes, &$started) {
            if (! isset($codes[$url]) && $outcome instanceof ResponseInterface) {
                // A handler that skips on_headers still hands over the status.
                $codes[$url] = [$outcome->getStatusCode(), self::ms($started[$url] ?? microtime(true))];
            }
            $results[$url] = isset($codes[$url])
                ? self::fromCode(...$codes[$url])
                : self::down(self::reason($outcome));
        };

        (new Pool($client, $requests(), [
            'concurrency' => self::CONCURRENCY,
            'fulfilled' => $settle,
            'rejected' => $settle,
        ]))->promise()->wait();

        return $results;
    }

    /**
     * Check the address against the rules above and return a CURLOPT_RESOLVE entry
     * that pins the connection to the checked address (null for an IP literal).
     *
     * @throws BlockedTarget
     */
    public function pin(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = trim($parts['host'] ?? '', '[]');
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new BlockedTarget('Not a web address');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (! self::allowedIp($host)) {
                throw new BlockedTarget('Address not allowed');
            }

            return null;
        }

        $ips = $this->resolve($host);
        if ($ips === []) {
            throw new BlockedTarget('Name not found');
        }
        foreach ($ips as $ip) {
            if (! self::allowedIp($ip)) {
                throw new BlockedTarget('Address not allowed');
            }
        }

        return sprintf('%s:%d:%s', $host, $port, $ips[0]);
    }

    /** @return string[] */
    protected function resolve(string $host): array
    {
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }
        $ips = array_values(array_filter($ips));
        if ($ips === []) {
            $ips = @gethostbynamel($host) ?: [];
        }

        return $ips;
    }

    /**
     * Private LAN and public addresses are allowed; the machine itself, link-local,
     * unspecified, multicast and broadcast addresses are not.
     */
    public static function allowedIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16) {
            // IPv4-mapped (::ffff:a.b.c.d): judge the IPv4 address.
            if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
                return self::allowedIp(inet_ntop(substr($packed, 12)));
            }
            $first = ord($packed[0]);
            $second = ord($packed[1]);

            return ! ($packed === str_repeat("\0", 16)            // ::
                || $packed === str_repeat("\0", 15)."\1"          // ::1
                || ($first === 0xfe && ($second & 0xc0) === 0x80) // fe80::/10
                || $first === 0xff);                              // ff00::/8
        }

        $long = ip2long($ip);
        $in = fn (string $cidr) => (function () use ($long, $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $mask = -1 << (32 - (int) $bits);

            return ($long & $mask) === (ip2long($net) & $mask);
        })();

        foreach (['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', '240.0.0.0/4'] as $cidr) {
            if ($in($cidr)) {
                return false;
            }
        }

        return true;
    }

    private static function ms(float $start): int
    {
        return max(0, (int) round((microtime(true) - $start) * 1000));
    }

    /** @return array{state: string, http_code: int, latency_ms: int, error: string|null} */
    private static function fromCode(int $code, int $ms): array
    {
        return ($code >= 200 && $code < 400)
            ? ['state' => 'up', 'http_code' => $code, 'latency_ms' => $ms, 'error' => null]
            : ['state' => 'down', 'http_code' => $code, 'latency_ms' => $ms, 'error' => 'HTTP '.$code];
    }

    /** @return array{state: string, http_code: null, latency_ms: null, error: string} */
    private static function down(string $reason): array
    {
        return ['state' => 'down', 'http_code' => null, 'latency_ms' => null, 'error' => $reason];
    }

    /**
     * A short reason that never repeats the address (it can hold a token).
     */
    private static function reason(mixed $error): string
    {
        if ($error instanceof ConnectException) {
            $message = $error->getMessage();
            if (stripos($message, 'timed out') !== false || stripos($message, 'timeout') !== false) {
                return 'No answer in '.self::TIMEOUT.' s';
            }
            if (stripos($message, 'refused') !== false || stripos($message, "Couldn't connect") !== false) {
                return 'Connection refused';
            }
            if (stripos($message, 'resolve') !== false) {
                return 'Name not found';
            }
            if (stripos($message, 'SSL') !== false || stripos($message, 'TLS') !== false) {
                return 'TLS error';
            }

            return 'Could not connect';
        }
        if ($error instanceof Throwable && stripos($error->getMessage(), 'timed out') !== false) {
            return 'No answer in '.self::TIMEOUT.' s';
        }

        return 'Could not connect';
    }
}
