<?php

namespace Tests\Feature;

use App\Appearance;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * heimdall-gusgato 0.8.0: installs to the home screen. One icon for everyone, the bar
 * tint follows the user's accent, and offline shows a page with a retry button.
 */
class PwaTest extends TestCase
{
    use RefreshDatabase;

    private function actAs(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['password' => null], $attributes));
        $this->withSession(['current_user' => $user]);

        return $user;
    }

    public function test_glass_links_the_manifest_and_tints_the_bar_with_the_accent(): void
    {
        $this->seed();
        $user = $this->actAs();
        Appearance::create(['user_id' => $user->id, 'accent' => '#86EFAC']);

        $html = $this->get('/glass')->assertOk()->getContent();

        $this->assertStringContainsString('rel="manifest"', $html);
        $this->assertStringContainsString('manifest.webmanifest', $html);
        $this->assertStringContainsString('<meta name="theme-color" content="#86EFAC">', $html);
        $this->assertStringContainsString('apple-mobile-web-app-status-bar-style" content="black-translucent"', $html);
        $this->assertStringContainsString('img/pwa/icon-180.png', $html);
        $this->assertStringContainsString('apple-mobile-web-app-title" content="Heimdall"', $html);
        $this->assertStringContainsString('sw.js', $html);
        $this->assertSame(1, substr_count($html, 'name="theme-color"'));
    }

    public function test_classic_links_the_manifest_with_a_plain_status_bar(): void
    {
        $this->seed();
        $this->actAs();

        $html = $this->get('/classic')->assertOk()->getContent();

        $this->assertStringContainsString('manifest.webmanifest', $html);
        $this->assertStringContainsString('<meta name="theme-color" content="'.Appearance::DEFAULT_ACCENT.'">', $html);
        $this->assertStringContainsString('apple-mobile-web-app-status-bar-style" content="black"', $html);
        $this->assertSame(1, substr_count($html, 'name="theme-color"'));
    }

    public function test_the_sign_in_page_is_installable_too(): void
    {
        $this->seed();
        $user = User::factory()->create(['password' => bcrypt('secret')]);
        $this->withSession(['current_user' => $user]);

        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('manifest.webmanifest', $html);
        $this->assertSame(1, substr_count($html, 'name="theme-color"'));
    }

    public function test_the_manifest_opens_the_start_page_full_screen(): void
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('Heimdall', $manifest['name']);
        $this->assertSame('Heimdall', $manifest['short_name']);
        // "/" shows each user's own start page (Glass or Classic).
        $this->assertSame('./', $manifest['start_url']);
        $this->assertSame('standalone', $manifest['display']);
        $purposes = [];
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path($icon['src']));
            [$w, $h] = getimagesize(public_path($icon['src']));
            $this->assertSame($icon['sizes'], "{$w}x{$h}");
            $purposes[] = $icon['purpose'];
        }
        $this->assertContains('maskable', $purposes);
        $this->assertFileExists(public_path('img/pwa/icon-180.png'));
    }

    public function test_offline_shows_a_retry_page_and_caches_nothing_else(): void
    {
        $sw = file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString("'offline.html'", $sw);
        $this->assertStringContainsString("req.mode !== 'navigate'", $sw);
        // Only the offline page goes into the cache: no dashboard data on the device.
        $this->assertSame(1, substr_count($sw, 'c.add('));
        $this->assertStringNotContainsString('cache.put', $sw);

        $offline = file_get_contents(public_path('offline.html'));
        $this->assertStringContainsString("Can't reach Heimdall", $offline);
        $this->assertStringContainsString('location.reload()', $offline);
        // Self-contained: it may be served for any URL, so nothing relative to load.
        $this->assertDoesNotMatchRegularExpression('/(src|href)="(?!data:)/', $offline);
    }
}
