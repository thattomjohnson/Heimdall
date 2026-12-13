<?php

namespace Tests\Feature;

use App\Feed;
use App\User;
use App\Widget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * heimdall-gusgato: the widget strip above the classic tiles. It shares the
 * Glass layout but leaves out (and never overwrites) the Apps widgets.
 */
class ClassicWidgetsTest extends TestCase
{
    use RefreshDatabase;

    private function actAs(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['password' => null], $attributes));
        $this->withSession(['current_user' => $user]);

        return $user;
    }

    private function saveClassic(array $widgets)
    {
        return $this->putJson('/widgets', ['widgets' => $widgets, 'scope' => 'classic']);
    }

    public function test_classic_shows_the_shared_widgets_but_not_the_apps_widgets(): void
    {
        $this->seed();
        $user = $this->actAs();
        Widget::create(['user_id' => $user->id, 'type' => 'weather', 'x' => 4, 'y' => 0, 'w' => 4, 'h' => 5, 'config' => []]);
        Widget::create(['user_id' => $user->id, 'type' => 'apps', 'x' => 0, 'y' => 5, 'w' => 12, 'h' => 4, 'config' => ['tag' => 'all']]);

        $html = $this->get('/classic')->assertOk()->getContent();

        $this->assertStringContainsString('class="classic-widgets"', $html);
        $this->assertStringContainsString('data-save-scope="classic"', $html);
        // glass.js sends the CSRF token from this meta tag when saving.
        $this->assertStringContainsString('<meta name="csrf-token"', $html);
        $this->assertStringContainsString('data-type="weather"', $html);
        $this->assertStringNotContainsString('data-type="apps"', $html);
        $this->assertStringContainsString('id="sortable"', $html);
        // No Apps choices in Add widget.
        $this->assertStringNotContainsString('tpl-apps', $html);
    }

    public function test_the_default_layout_gives_classic_the_clock(): void
    {
        $this->seed();
        $this->actAs();

        $html = $this->get('/classic')->assertOk()->getContent();

        $this->assertStringContainsString('data-type="clock"', $html);
        $this->assertStringContainsString('Edit widgets', $html);
    }

    public function test_saving_from_classic_keeps_the_apps_widgets(): void
    {
        $this->seed();
        $user = $this->actAs();
        Widget::create(['user_id' => $user->id, 'type' => 'clock', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 3, 'config' => []]);
        Widget::create(['user_id' => $user->id, 'type' => 'apps', 'x' => 0, 'y' => 3, 'w' => 6, 'h' => 4, 'config' => ['tag' => 'all']]);

        $this->saveClassic([
            ['type' => 'calendar', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 6, 'config' => []],
        ])->assertOk()->assertJson(['saved' => 1]);

        $types = Widget::where('user_id', $user->id)->orderBy('type')->pluck('type')->all();
        $this->assertSame(['apps', 'calendar'], $types);
        $apps = Widget::where('user_id', $user->id)->where('type', 'apps')->first();
        $this->assertSame([0, 3, 6, 4, ['tag' => 'all']], [$apps->x, $apps->y, $apps->w, $apps->h, $apps->config]);
    }

    public function test_saving_from_classic_with_no_saved_layout_keeps_the_default_apps_widget(): void
    {
        $this->seed();
        $user = $this->actAs();

        $this->saveClassic([])->assertOk()->assertJson(['saved' => 0]);

        $this->assertSame(['apps'], Widget::where('user_id', $user->id)->pluck('type')->all());
        $this->get('/glass')->assertOk()->assertSee('data-type="apps"', false);
    }

    public function test_classic_cannot_save_apps_widgets(): void
    {
        $this->seed();
        $this->actAs();

        $this->saveClassic([
            ['type' => 'apps', 'x' => 0, 'y' => 0, 'w' => 12, 'h' => 4, 'config' => ['tag' => 'all']],
        ])->assertStatus(422);
    }

    public function test_an_empty_strip_offers_add_widgets_and_hides_for_visitors_who_cannot_edit(): void
    {
        $this->seed();
        $user = $this->actAs();
        Widget::create(['user_id' => $user->id, 'type' => 'apps', 'x' => 0, 'y' => 0, 'w' => 12, 'h' => 4, 'config' => ['tag' => 'all']]);

        $html = $this->get('/classic')->assertOk()->getContent();
        $this->assertStringContainsString('classic-widgets is-empty', $html);
        $this->assertStringContainsString('Add widgets', $html);
    }

    public function test_a_public_front_visitor_gets_no_feed_data_on_classic(): void
    {
        $this->seed();
        config(['gusgato.feeds.calendar.ics_url' => 'https://calendar.example/secret.ics']);
        $user = User::find(1);
        $user->forceFill(['password' => bcrypt('secret'), 'public_front' => 1])->save();
        \App\Appearance::create(['user_id' => 1, 'default_view' => 'classic']);
        Widget::create(['user_id' => 1, 'type' => 'calendar', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 6, 'config' => []]);
        $this->withSession(['current_user' => $user->fresh()]);
        Feed::create(['key' => 'calendar', 'ok' => true, 'data' => ['days' => [['date' => '2026-12-08', 'events' => [['title' => 'Private dentist visit', 'all_day' => true, 'time' => null, 'end' => null]]]]], 'fetched_at' => now(), 'attempted_at' => now()]);

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-type="calendar"', $html);
        $this->assertStringNotContainsString('Private dentist visit', $html);
        $this->assertStringContainsString('data-live-url=""', $html);
    }
}
