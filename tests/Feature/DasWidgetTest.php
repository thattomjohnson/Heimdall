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
 * heimdall-gusgato 0.11.0: DAS 1 free space from the Beszel hub (PocketBase API).
 */
class DasWidgetTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'http://192.168.1.11:8090';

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
            'gusgato.feeds.das.url' => self::HUB,
            'gusgato.feeds.das.email' => 'heimdall@example.test',
            'gusgato.feeds.das.password' => 'beszel-secret-pw',
            'gusgato.feeds.das.system' => 'barad-dur',
            'gusgato.feeds.das.filesystem' => 'DAS 1',
        ]);
    }

    private function actAs(): User
    {
        $user = User::factory()->create(['password' => null, 'public_front' => 0]);
        $this->withSession(['current_user' => $user]);

        return $user;
    }

    private array $scenario = [];

    private bool $faked = false;

    /** A fake hub: $latest and $old are the efs maps of the newest and the 14-day-old record. */
    private function hub(array $latest, ?array $old, string $status = 'up', bool $system = true): void
    {
        $this->scenario = compact('latest', 'old', 'status', 'system');
        if ($this->faked) {
            return;
        }
        $this->faked = true;

        Http::fake(function (Request $r) {
            ['latest' => $latest, 'old' => $old, 'status' => $status, 'system' => $system] = $this->scenario;
            $url = urldecode($r->url());
            if (str_contains($url, '/auth-with-password')) {
                return $r['password'] === 'beszel-secret-pw'
                    ? Http::response(['token' => 'tok-123', 'record' => ['id' => 'u1']])
                    : Http::response(['message' => 'Failed to authenticate.'], 400);
            }
            if ($r->header('Authorization') !== ['tok-123']) {
                return Http::response([], 401);
            }
            if (str_contains($url, '/collections/systems/')) {
                return Http::response(['items' => $system ? [['id' => 'sys1', 'name' => 'barad-dur', 'status' => $status]] : []]);
            }
            if (str_contains($url, 'type="1m"')) {
                return Http::response(['items' => [['created' => now()->utc()->format('Y-m-d H:i:s.v\Z'), 'stats' => ['efs' => $latest]]]]);
            }
            if (str_contains($url, 'type="480m"')) {
                return Http::response(['items' => $old === null ? [] : [[
                    'created' => now()->subDays(10)->utc()->format('Y-m-d H:i:s.v\Z'), 'stats' => ['efs' => $old],
                ]]]);
            }

            return Http::response(['items' => []]);
        });
    }

    public function test_free_space_and_days_to_full_come_from_beszel(): void
    {
        // 7.3 TiB disk, 5.5 TiB used now, 10 days ago 100 GiB less: 10 GiB a day, ~184 days left.
        $this->hub(['DAS 1' => ['d' => 7475.2, 'du' => 5632.0]], ['DAS 1' => ['d' => 7475.2, 'du' => 5532.0]]);
        $this->actAs();

        $this->artisan('gusgato:feeds', ['--only' => 'das'])->assertSuccessful();

        $json = $this->getJson('/widgets/data')->assertOk()
            ->assertJsonPath('feeds.das.ok', true)
            ->assertJsonPath('feeds.das.data.name', 'DAS 1')
            ->assertJsonPath('feeds.das.data.free_gib', 1843.2)
            ->assertJsonPath('feeds.das.data.percent', 75.3)
            ->assertJsonPath('feeds.das.data.full_in_days', 185)
            ->assertJsonPath('feeds.das.data.trend_days', 10)
            ->assertJsonPath('feeds.das.data.host_up', true)
            ->getContent();
        $this->assertStringNotContainsString('192.168.1.11', $json);
        $this->assertStringNotContainsString('beszel-secret-pw', $json);
        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), '(name="barad-dur")'));
    }

    public function test_a_disk_that_is_not_filling_or_has_no_history_says_so(): void
    {
        $this->hub(['DAS 1' => ['d' => 1000, 'du' => 400]], ['DAS 1' => ['d' => 1000, 'du' => 450]], 'down');
        $this->artisan('gusgato:feeds', ['--only' => 'das'])->assertSuccessful();
        $data = Feed::find('das')->data;
        $this->assertNull($data['full_in_days']);
        $this->assertSame(10, $data['trend_days']);
        $this->assertFalse($data['host_up']);

        Cache::flush();
        Feed::query()->delete();
        $this->hub(['DAS 1' => ['d' => 1000, 'du' => 400]], null);
        $this->artisan('gusgato:feeds', ['--only' => 'das', '--force' => true])->assertSuccessful();
        $this->assertNull(Feed::find('das')->data['trend_days']);
    }

    public function test_the_only_extra_disk_is_used_when_the_name_differs(): void
    {
        $this->hub(['disk4s1' => ['d' => 1000, 'du' => 900]], null);
        $this->artisan('gusgato:feeds', ['--only' => 'das'])->assertSuccessful();
        $this->assertSame('disk4s1', Feed::find('das')->data['name']);
        $this->assertSame(90.0, (float) Feed::find('das')->data['percent']);
    }

    public function test_problems_give_a_message_that_says_what_to_fix(): void
    {
        $this->hub(['a' => ['d' => 1, 'du' => 1], 'b' => ['d' => 1, 'du' => 1]], null);
        $this->artisan('gusgato:feeds', ['--only' => 'das'])->assertSuccessful();
        $this->assertStringContainsString('BESZEL_FILESYSTEM', Feed::find('das')->error);

        $this->hub([], null);
        $this->artisan('gusgato:feeds', ['--only' => 'das', '--force' => true])->assertSuccessful();
        $this->assertStringContainsString('EXTRA_FILESYSTEMS', Feed::find('das')->error);

        $this->hub(['DAS 1' => ['d' => 1, 'du' => 1]], null, 'up', false);
        $this->artisan('gusgato:feeds', ['--only' => 'das', '--force' => true])->assertSuccessful();
        $this->assertStringContainsString('BESZEL_SYSTEM', Feed::find('das')->error);

        Cache::flush();
        config(['gusgato.feeds.das.password' => 'wrong']);
        $this->artisan('gusgato:feeds', ['--only' => 'das', '--force' => true])->assertSuccessful();
        $this->assertStringContainsString('BESZEL_PASSWORD', Feed::find('das')->error);
        $this->assertStringNotContainsString('wrong', Feed::find('das')->error);
    }

    public function test_not_set_up_without_the_hub_details_and_the_widget_can_be_added(): void
    {
        config(['gusgato.feeds.das.url' => null]);
        $this->seed();
        $this->actAs();
        $this->artisan('gusgato:feeds')->assertSuccessful();
        $this->getJson('/widgets/data')->assertJsonPath('feeds.das.configured', false);
        Http::assertNothingSent();

        $this->putJson('/widgets', ['widgets' => [['type' => 'das', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 4]]])->assertOk();
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-live="das"', $html);
        $this->assertStringContainsString('data-add="tpl-das"', $html);
    }
}
