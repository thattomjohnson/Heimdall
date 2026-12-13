<?php

namespace Tests\Feature;

use App\Item;
use App\ItemStatus;
use App\Status\StatusChecker;
use App\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * heimdall-gusgato 0.9.0: tile status dots, checked by the server every minute.
 */
class TileStatusTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{url: string, options: array}> */
    private array $requests = [];

    /**
     * A fake network: address => status code, or null for "no answer".
     */
    private function fakeNetwork(array $answers): void
    {
        $stack = HandlerStack::create(function (RequestInterface $request, array $options) use ($answers) {
            $url = (string) $request->getUri();
            $this->requests[] = ['url' => $url, 'options' => $options];
            $code = $answers[$url] ?? null;

            return $code === null
                ? Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out', $request))
                : Create::promiseFor(new Response($code));
        });
        $this->app->instance(StatusChecker::class, new StatusChecker($stack));
    }

    private function tile(array $attributes): Item
    {
        return Item::factory()->create($attributes + ['type' => 0, 'user_id' => 1, 'pinned' => 1]);
    }

    private function actAs(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['password' => null], $attributes));
        $this->withSession(['current_user' => $user]);

        return $user;
    }

    public function test_addresses_the_checker_may_and_may_not_call(): void
    {
        foreach (['192.168.1.10', '10.200.3.4', '100.87.232.49', '8.8.8.8', 'fd00::1', '2606:4700::1'] as $ip) {
            $this->assertTrue(StatusChecker::allowedIp($ip), $ip);
        }
        foreach (['127.0.0.1', '127.8.8.8', '169.254.169.254', '0.0.0.0', '224.0.0.1', '255.255.255.255',
            '::1', '::', 'fe80::1', 'ff02::1', '::ffff:127.0.0.1', '::ffff:169.254.169.254', 'nonsense'] as $ip) {
            $this->assertFalse(StatusChecker::allowedIp($ip), $ip);
        }
    }

    public function test_the_check_stores_up_and_down_for_every_tile(): void
    {
        $this->seed();
        $ok = $this->tile(['title' => 'Sonarr', 'url' => 'http://192.168.1.10:8989']);
        $moved = $this->tile(['title' => 'Radarr', 'url' => 'http://192.168.1.10:7878']);
        $broken = $this->tile(['title' => 'Lidarr', 'url' => 'http://192.168.1.10:8686']);
        $silent = $this->tile(['title' => 'Bazarr', 'url' => 'http://192.168.1.10:6767']);
        $behindAccess = $this->tile([
            'title' => 'Kavita', 'url' => 'https://kavita.example.com', 'status_url' => 'http://192.168.1.10:5005',
        ]);
        $noLink = $this->tile(['title' => 'Notes', 'url' => 'not a link']);
        $local = $this->tile(['title' => 'Sneaky', 'url' => 'http://127.0.0.1:8000']);
        $twin = $this->tile(['title' => 'Sonarr again', 'url' => 'http://192.168.1.10:8989', 'user_id' => 2]);
        ItemStatus::create(['item_id' => $noLink->id, 'state' => 'up', 'checked_at' => now()]);

        $this->fakeNetwork([
            'http://192.168.1.10:8989' => 200,
            'http://192.168.1.10:7878' => 302,
            'http://192.168.1.10:8686' => 503,
            'http://192.168.1.10:5005' => 200,
        ]);

        Artisan::call('gusgato:status');
        $this->assertStringContainsString('up 4  down 3  not checked 1', Artisan::output());

        $state = fn (Item $i) => ItemStatus::find($i->id);
        $this->assertSame('up', $state($ok)->state);
        $this->assertSame(200, $state($ok)->http_code);
        $this->assertSame('up', $state($moved)->state, 'a redirect counts as up');
        $this->assertSame('down', $state($broken)->state);
        $this->assertSame('HTTP 503', $state($broken)->error);
        $this->assertSame('down', $state($silent)->state);
        $this->assertSame('No answer in 5 s', $state($silent)->error);
        $this->assertSame('up', $state($behindAccess)->state);
        $this->assertSame('up', $state($twin)->state, 'every user\'s tiles are checked');
        $this->assertNull($state($noLink), 'a tile without a web address keeps no old result');
        $this->assertSame('Address not allowed', $state($local)->error);

        $called = array_column($this->requests, 'url');
        $this->assertContains('http://192.168.1.10:5005', $called, 'the check URL is used');
        $this->assertNotContains('https://kavita.example.com', $called);
        $this->assertNotContains('http://127.0.0.1:8000', $called, 'a refused address is never called');
        $this->assertSame(1, count(array_keys($called, 'http://192.168.1.10:8989')), 'the same address is checked once');

        foreach ($this->requests as $request) {
            $this->assertFalse($request['options']['allow_redirects']);
            $this->assertSame(5, $request['options']['timeout']);
            $this->assertArrayHasKey('on_headers', $request['options'], 'the body is cut off after the status line');
        }
    }

    public function test_a_tile_that_is_gone_keeps_no_result(): void
    {
        $this->seed();
        $tile = $this->tile(['title' => 'Old', 'url' => 'http://192.168.1.10:1']);
        ItemStatus::create(['item_id' => $tile->id, 'state' => 'up', 'checked_at' => now()]);
        $tile->forceDelete();
        $this->fakeNetwork([]);

        Artisan::call('gusgato:status');

        $this->assertNull(ItemStatus::find($tile->id));
    }

    public function test_what_the_dot_says(): void
    {
        $tile = new Item(['url' => 'http://192.168.1.10:8989']);
        $tile->setRelation('status', null);
        $this->assertSame('unknown', $tile->statusView()['state']);

        $tile->setRelation('status', new ItemStatus(['state' => 'up', 'latency_ms' => 42, 'checked_at' => now()]));
        $this->assertSame(['state' => 'up', 'label' => 'Up · 42 ms'], $tile->statusView());

        $tile->setRelation('status', new ItemStatus(['state' => 'down', 'error' => 'HTTP 502', 'checked_at' => now()]));
        $this->assertSame(['state' => 'down', 'label' => 'Down · HTTP 502'], $tile->statusView());

        $tile->setRelation('status', new ItemStatus(['state' => 'up', 'latency_ms' => 42, 'checked_at' => now()->subMinutes(10)]));
        $this->assertSame('unknown', $tile->statusView()['state'], 'an old result is grey');

        $noLink = new Item(['url' => '#']);
        $noLink->setRelation('status', null);
        $this->assertSame('Not checked: no web address', $noLink->statusView()['label']);
    }

    public function test_glass_and_classic_show_the_dots(): void
    {
        $this->seed();
        $user = $this->actAs();
        $tile = Item::factory()->create(['title' => 'Sonarr', 'url' => 'http://192.168.1.10:8989', 'type' => 0, 'user_id' => $user->id, 'pinned' => 1]);
        $tile->parents()->sync([0]);
        ItemStatus::create(['item_id' => $tile->id, 'state' => 'up', 'http_code' => 200, 'latency_ms' => 87, 'checked_at' => now()]);

        $glass = $this->get('/glass')->assertOk()->getContent();
        $this->assertStringContainsString('class="tile-status is-up" data-status-id="'.$tile->id.'" title="Up · 87 ms"', $glass);

        $classic = $this->get('/classic')->assertOk()->getContent();
        $this->assertStringContainsString('class="item-status is-up" data-status-id="'.$tile->id.'" title="Up · 87 ms"', $classic);
    }

    public function test_public_visitors_get_no_dots(): void
    {
        $this->seed();
        $owner = User::factory()->create(['password' => bcrypt('secret'), 'public_front' => true]);
        $tile = Item::factory()->create(['title' => 'Sonarr', 'url' => 'http://192.168.1.10:8989', 'type' => 0, 'user_id' => $owner->id, 'pinned' => 1]);
        $tile->parents()->sync([0]);
        ItemStatus::create(['item_id' => $tile->id, 'state' => 'up', 'latency_ms' => 87, 'checked_at' => now()]);
        $this->withSession(['current_user' => $owner]);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('Sonarr', $html);
        $this->assertStringNotContainsString('data-status-id', $html);
        $this->get('/status')->assertRedirect();
    }

    public function test_the_status_endpoint_lists_only_the_users_own_tiles(): void
    {
        $this->seed();
        $user = $this->actAs();
        $mine = $this->tile(['title' => 'Mine', 'url' => 'http://192.168.1.10:1', 'user_id' => $user->id]);
        $theirs = $this->tile(['title' => 'Theirs', 'url' => 'http://192.168.1.10:2', 'user_id' => 1]);
        ItemStatus::create(['item_id' => $mine->id, 'state' => 'down', 'error' => 'HTTP 500', 'checked_at' => now()]);
        ItemStatus::create(['item_id' => $theirs->id, 'state' => 'up', 'latency_ms' => 5, 'checked_at' => now()]);

        $response = $this->getJson('/status')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(['state' => 'down', 'label' => 'Down · HTTP 500'], $response->json('statuses.'.$mine->id));
        $this->assertNull($response->json('statuses.'.$theirs->id));
    }

    public function test_the_form_saves_and_clears_the_check_url(): void
    {
        $this->seed();
        $tile = [
            'pinned' => 1, 'appid' => 'null', 'website' => null, 'title' => 'Kavita', 'colour' => '#00f',
            'url' => 'https://kavita.example.com', 'tags' => [0],
        ];

        $this->get('/items/create')->assertOk()->assertSee('name="status_url"', false);

        $this->post('/items', $tile + ['status_url' => ' http://192.168.1.10:5005 '])->assertStatus(302);
        $item = Item::where('title', 'Kavita')->firstOrFail();
        $this->assertSame('http://192.168.1.10:5005', $item->status_url);

        $this->patch('/items/'.$item->id, $tile + ['status_url' => ''])->assertStatus(302);
        $this->assertNull($item->fresh()->status_url);

        $this->patch('/items/'.$item->id, $tile + ['status_url' => 'ftp://192.168.1.10'])->assertSessionHasErrors('status_url');
    }

    public function test_the_check_url_goes_through_export_and_import(): void
    {
        $this->seed();
        $this->tile(['title' => 'Kavita', 'url' => 'https://kavita.example.com', 'status_url' => 'http://192.168.1.10:5005']);

        $exported = collect($this->getJson('api/item')->json())->keyBy('title');
        $this->assertSame('http://192.168.1.10:5005', $exported['Kavita']['status_url']);

        $this->postJson('api/item', [
            'pinned' => 1, 'appid' => 'null', 'website' => null, 'title' => 'Imported', 'colour' => '#00f',
            'url' => 'https://x.example.com', 'tags' => [0], 'status_url' => 'http://192.168.1.10:9000',
        ])->assertJson(['status' => 'OK']);
        $this->assertSame('http://192.168.1.10:9000', Item::where('title', 'Imported')->first()->status_url);
    }

    public function test_the_checks_are_scheduled_every_minute(): void
    {
        Artisan::call('schedule:list');

        $this->assertMatchesRegularExpression('/\* \* \* \* \*\s+php artisan gusgato:status/', Artisan::output());
    }

    public function test_diagnostics_is_for_the_admin_only(): void
    {
        $this->seed();
        $down = $this->tile(['title' => 'Lidarr', 'url' => 'http://192.168.1.10:8686']);
        ItemStatus::create(['item_id' => $down->id, 'state' => 'down', 'error' => 'HTTP 503', 'checked_at' => now()]);

        $this->withSession(['current_user' => User::find(1)]);
        $html = $this->get('/settings/diagnostics')->assertOk()->getContent();
        $this->assertStringContainsString('Diagnostics', $html);
        $this->assertStringContainsString('heimdall-gusgato', $html);
        $this->assertStringContainsString('Lidarr', $html);
        $this->assertStringContainsString('HTTP 503', $html);
        $this->assertStringContainsString('Weather', $html);
        $this->assertStringContainsString('Not set up', $html);
        $this->assertStringContainsString('Last tile check never', $html);
        $this->get('/settings')->assertOk()->assertSee(route('settings.diagnostics'), false);

        $this->actAs();
        $this->get('/settings/diagnostics')->assertRedirect(route('dash'));
        $this->get('/settings')->assertOk()->assertDontSee(route('settings.diagnostics'), false);
    }
}
