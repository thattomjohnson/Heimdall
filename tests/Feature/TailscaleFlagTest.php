<?php

namespace Tests\Feature;

use App\Item;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * heimdall-gusgato: the "Needs Tailscale" tile flag (a badge, nothing more).
 */
class TailscaleFlagTest extends TestCase
{
    use RefreshDatabase;

    private function tile(array $extra = []): array
    {
        return $extra + [
            'pinned' => 1,
            'appid' => 'null',
            'website' => null,
            'title' => 'Kavita',
            'colour' => '#00f',
            'url' => 'http://10.0.1.1',
            'tags' => [0],
        ];
    }

    public function test_the_form_sets_and_clears_the_flag(): void
    {
        $this->seed();

        $this->get('/items/create')->assertOk()->assertSee('name="tailscale"', false);

        $this->post('/items', $this->tile(['tailscale' => 1]))->assertStatus(302);
        $item = Item::where('title', 'Kavita')->first();
        $this->assertTrue((bool) $item->tailscale);
        $this->get('/items/'.$item->id.'/edit')->assertOk()->assertSee('name="tailscale" value="1" checked', false);

        $this->patch('/items/'.$item->id, $this->tile(['tailscale' => 0]))->assertStatus(302);
        $this->assertFalse((bool) $item->fresh()->tailscale);
    }

    public function test_tiles_are_not_flagged_by_default(): void
    {
        $this->seed();

        $this->post('/items', $this->tile())->assertStatus(302);

        $this->assertFalse((bool) Item::where('title', 'Kavita')->first()->tailscale);
    }

    public function test_export_and_import_carry_the_flag(): void
    {
        $this->seed();
        Item::factory()->create(['title' => 'Kavita', 'tailscale' => 1]);
        Item::factory()->create(['title' => 'Plex', 'tailscale' => 0]);

        $exported = collect($this->get('api/item')->assertOk()->json())->keyBy('title');
        $this->assertSame(1, $exported['Kavita']['tailscale']);
        $this->assertSame(0, $exported['Plex']['tailscale']);

        $this->postJson('api/item', $this->tile(['title' => 'Imported', 'tailscale' => 1]))->assertJson(['status' => 'OK']);
        $this->assertTrue((bool) Item::where('title', 'Imported')->first()->tailscale);

        // A file from stock Heimdall has no flag.
        $this->postJson('api/item', $this->tile(['title' => 'Stock']))->assertJson(['status' => 'OK']);
        $this->assertFalse((bool) Item::where('title', 'Stock')->first()->tailscale);
    }

    public function test_both_dashboards_show_the_badge_on_flagged_tiles_only(): void
    {
        $this->seed();
        config(['gusgato.dash' => 'glass']);
        $this->post('/items', $this->tile(['title' => 'Kavita', 'tailscale' => 1]));
        $this->post('/items', $this->tile(['title' => 'Plex', 'tailscale' => 0]));

        // The Apps widget is drawn once on the grid and once in the Add widget template.
        $glass = $this->get('/glass')->assertOk()->getContent();
        $this->assertSame(substr_count($glass, 'data-title="kavita"'), substr_count($glass, 'class="tile-ts"'));
        $this->assertGreaterThan(0, substr_count($glass, 'class="tile-ts"'));
        $this->assertMatchesRegularExpression('/data-title="plex">(?:(?!<\/li>).)*<\/li>/s', $glass);
        $this->assertDoesNotMatchRegularExpression('/data-title="plex">(?:(?!<\/li>).)*tile-ts/s', $glass);

        $classic = $this->get('/classic')->assertOk()->getContent();
        $this->assertSame(1, substr_count($classic, 'class="item-ts"'));
    }
}
