<?php

namespace Tests\Feature;

use App\Feed;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * heimdall-gusgato 0.11.1: Needs attention from Uptime Kuma and the Portainers.
 */
class AttentionWidgetTest extends TestCase
{
    use RefreshDatabase;

    private const KUMA = 'http://192.168.1.10:3001';

    private const BARAD = 'https://192.168.1.10:9443';

    private const MINAS = 'https://192.168.1.11:9443';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config([
            'gusgato.dash' => 'glass',
            'gusgato.feeds.weather.lat' => null,
            'gusgato.feeds.internet.api_key' => null,
            'gusgato.feeds.internet.username' => null,
            'gusgato.feeds.calendar.ics_url' => null,
            'gusgato.feeds.das.url' => null,
            'gusgato.feeds.attention.kuma' => ['url' => self::KUMA, 'api_key' => 'kuma-key-secret'],
            'gusgato.feeds.attention.portainers' => [
                ['name' => 'barad-dûr', 'url' => self::BARAD, 'api_key' => 'ptr_barad_secret'],
                ['name' => 'minas-tirith', 'url' => self::MINAS, 'api_key' => 'ptr_minas_secret'],
                ['name' => 'isengard', 'url' => null, 'api_key' => null],
            ],
        ]);
    }

    private function metrics(): string
    {
        return <<<'TXT'
# HELP monitor_status Monitor Status (1 = UP, 0= DOWN, 2= PENDING, 3= MAINTENANCE)
# TYPE monitor_status gauge
monitor_status{monitor_id="1",monitor_name="Plex",monitor_type="http",monitor_url="http://192.168.1.10:32400/web",monitor_hostname="null",monitor_port="null"} 1
monitor_status{monitor_id="2",monitor_name="Sonarr \"TV\"",monitor_type="http",monitor_url="http://192.168.1.10:8989",monitor_hostname="null",monitor_port="null"} 0
monitor_status{monitor_id="3",monitor_name="DNS",monitor_type="dns",monitor_url="https://",monitor_hostname="192.168.1.10",monitor_port="53"} 0
monitor_status{monitor_id="4",monitor_name="Backup",monitor_type="push",monitor_url="",monitor_hostname="null",monitor_port="null"} 3
monitor_response_time{monitor_id="1",monitor_name="Plex",monitor_type="http",monitor_url="http://192.168.1.10:32400/web",monitor_hostname="null",monitor_port="null"} 12
TXT;
    }

    private function containers(): array
    {
        return [
            ['Id' => 'aaa111', 'Names' => ['/radarr'], 'State' => 'running', 'Status' => 'Up 3 hours (unhealthy)'],
            ['Id' => 'bbb222', 'Names' => ['/sonarr'], 'State' => 'running', 'Status' => 'Up 3 hours (healthy)'],
            ['Id' => 'ccc333', 'Names' => ['/spotify-dj'], 'State' => 'exited', 'Status' => 'Exited (3) 2 days ago'],
            ['Id' => 'ddd444', 'Names' => ['/calibre-web'], 'State' => 'exited', 'Status' => 'Exited (0) 5 days ago'],
            ['Id' => 'eee555', 'Names' => ['/tronbyt'], 'State' => 'restarting', 'Status' => 'Restarting (1) 4 seconds ago'],
        ];
    }

    private function fakeAll(int $minasStatus = 200): void
    {
        Http::fake(function (Request $r) use ($minasStatus) {
            $url = $r->url();
            if (str_starts_with($url, self::KUMA.'/metrics')) {
                return $r->header('Authorization') === ['Basic '.base64_encode(':kuma-key-secret')]
                    ? Http::response($this->metrics())
                    : Http::response('Unauthorized', 401);
            }
            if (str_starts_with($url, self::BARAD)) {
                if ($r->header('X-API-Key') !== ['ptr_barad_secret']) {
                    return Http::response([], 401);
                }

                return str_ends_with($url, '/api/endpoints')
                    ? Http::response([['Id' => 3, 'Name' => 'local', 'Status' => 1]])
                    : Http::response($this->containers());
            }
            if (str_starts_with($url, self::MINAS)) {
                if ($minasStatus !== 200) {
                    return Http::response([], $minasStatus);
                }

                return str_ends_with($url, '/api/endpoints')
                    ? Http::response([['Id' => 1, 'Name' => 'local', 'Status' => 2]])
                    : Http::response([]);
            }

            return Http::response('stray', 500);
        });
    }

    public function test_it_lists_down_monitors_and_broken_containers_only(): void
    {
        $this->fakeAll();
        $this->artisan('gusgato:feeds', ['--only' => 'attention'])->assertSuccessful();

        $data = Feed::find('attention')->data;
        $titles = array_column($data['items'], 'title');
        $this->assertSame(['Sonarr "TV"', 'DNS', 'radarr', 'spotify-dj', 'tronbyt', 'local'], $titles);
        $byTitle = collect($data['items'])->keyBy('title');
        $this->assertSame('http://192.168.1.10:8989', $byTitle['Sonarr "TV"']['link']);
        $this->assertSame(self::KUMA.'/dashboard/3', $byTitle['DNS']['link']);
        $this->assertSame('Unhealthy', $byTitle['radarr']['detail']);
        $this->assertSame('barad-dûr', $byTitle['radarr']['where']);
        $this->assertSame(self::BARAD.'/#!/3/docker/containers/aaa111', $byTitle['radarr']['link']);
        $this->assertSame('Stopped with error 3', $byTitle['spotify-dj']['detail']);
        $this->assertSame('Keeps restarting', $byTitle['tronbyt']['detail']);
        $this->assertSame('Portainer environment is down', $byTitle['local']['detail']);
        $this->assertSame(['monitors' => 4, 'containers' => 5], $data['checked']);

        $json = json_encode($data);
        foreach (['kuma-key-secret', 'ptr_barad_secret', 'ptr_minas_secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_a_source_that_fails_is_listed_instead_of_looking_all_clear(): void
    {
        $this->fakeAll(401);
        $this->artisan('gusgato:feeds', ['--only' => 'attention'])->assertSuccessful();

        $row = Feed::find('attention');
        $this->assertTrue($row->ok);
        $minas = collect($row->data['items'])->firstWhere('where', 'minas-tirith');
        $this->assertSame('Portainer', $minas['title']);
        $this->assertStringContainsString('access token', $minas['detail']);
    }

    public function test_all_clear_when_nothing_is_wrong_and_an_error_when_nothing_answers(): void
    {
        config(['gusgato.feeds.attention.portainers' => []]);
        Http::fake([self::KUMA.'/metrics' => Http::response("monitor_status{monitor_id=\"1\",monitor_name=\"Plex\",monitor_url=\"http://x\"} 1\n")]);
        $this->artisan('gusgato:feeds', ['--only' => 'attention'])->assertSuccessful();
        $this->assertSame([], Feed::find('attention')->data['items']);
        $this->assertSame(1, Feed::find('attention')->data['checked']['monitors']);
    }

    public function test_a_refused_kuma_key_alone_is_an_error_that_says_what_to_fix(): void
    {
        config(['gusgato.feeds.attention.portainers' => []]);
        Http::fake([self::KUMA.'/metrics' => Http::response('no', 401)]);
        $this->artisan('gusgato:feeds', ['--only' => 'attention'])->assertSuccessful();
        $row = Feed::find('attention');
        $this->assertFalse($row->ok);
        $this->assertStringContainsString('KUMA_API_KEY', $row->error);
    }

    public function test_not_set_up_by_default_and_the_widget_can_be_added(): void
    {
        config(['gusgato.feeds.attention.kuma' => ['url' => null, 'api_key' => null], 'gusgato.feeds.attention.portainers' => []]);
        $this->seed();
        $user = User::factory()->create(['password' => null, 'public_front' => 0]);
        $this->withSession(['current_user' => $user]);

        $this->artisan('gusgato:feeds')->assertSuccessful();
        $this->getJson('/widgets/data')->assertJsonPath('feeds.attention.configured', false);
        Http::assertNothingSent();

        $this->putJson('/widgets', ['widgets' => [['type' => 'attention', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 5]]])->assertOk();
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-live="attention"', $html);
        $this->assertStringContainsString('data-add="tpl-attention"', $html);
    }
}
