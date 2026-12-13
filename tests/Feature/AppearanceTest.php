<?php

namespace Tests\Feature;

use App\Appearance;
use App\Setting;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * heimdall-gusgato: the Appearance panel (POST /appearance) and how the Glass
 * dashboard draws a user's look.
 */
class AppearanceTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES_SERVER_KEY = 'HTTP_X_ROLES';

    protected function setUp(): void
    {
        parent::setUp();
        config(['gusgato.dash' => 'glass']);
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::ROLES_SERVER_KEY]);

        parent::tearDown();
    }

    private function actAs(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['password' => null], $attributes));
        $this->withSession(['current_user' => $user]);

        return $user;
    }

    private function fields(array $extra = []): array
    {
        return $extra + ['dim' => 40, 'blur' => 12, 'focus_x' => 30, 'focus_y' => 70, 'accent' => '#86efac'];
    }

    private function backgroundFor(User $user): ?string
    {
        $setting = Setting::where('key', 'background_image')->first();

        return $user->settings()->where('settings.id', $setting->id)->first()?->pivot->uservalue;
    }

    public function test_saves_the_look_for_the_current_user(): void
    {
        $this->seed();
        $user = $this->actAs();

        $this->postJson('/appearance', $this->fields())
            ->assertOk()
            ->assertJson(['accent' => '#86EFAC', 'accent_ink' => '#0B0F14']);

        $saved = Appearance::where('user_id', $user->id)->first();
        $this->assertSame([40, 12, 30, 70, '#86EFAC'], [$saved->dim, $saved->blur, $saved->focus_x, $saved->focus_y, $saved->accent]);
    }

    public function test_desktop_picture_goes_into_the_upstream_background_setting(): void
    {
        $this->seed();
        $user = $this->actAs();

        $response = $this->post('/appearance', $this->fields([
            'desktop' => UploadedFile::fake()->image('bg.jpg', 1920, 1080),
            'phone' => UploadedFile::fake()->image('phone.jpg', 1170, 2532),
        ]), ['Accept' => 'application/json']);

        $response->assertOk();
        $desktop = $this->backgroundFor($user);
        $this->assertStringStartsWith('backgrounds/', $desktop);
        Storage::disk('public')->assertExists($desktop);
        $phone = Appearance::where('user_id', $user->id)->first()->phone_image;
        Storage::disk('public')->assertExists($phone);
    }

    public function test_removing_pictures_keeps_the_files(): void
    {
        $this->seed();
        $user = $this->actAs();
        $this->post('/appearance', $this->fields([
            'desktop' => UploadedFile::fake()->image('bg.jpg', 800, 600),
            'phone' => UploadedFile::fake()->image('phone.jpg', 600, 800),
        ]), ['Accept' => 'application/json'])->assertOk();
        $desktop = $this->backgroundFor($user);
        $phone = Appearance::where('user_id', $user->id)->first()->phone_image;

        $this->postJson('/appearance', $this->fields(['remove_desktop' => '1', 'remove_phone' => '1']))
            ->assertOk()
            ->assertJson(['desktop' => null, 'phone' => null]);

        $this->assertNull($this->backgroundFor($user));
        $this->assertNull(Appearance::where('user_id', $user->id)->first()->phone_image);
        Storage::disk('public')->assertExists($desktop);
        Storage::disk('public')->assertExists($phone);
    }

    public function test_rejects_files_that_are_not_images(): void
    {
        $this->seed();
        $this->actAs();

        $this->post('/appearance', $this->fields([
            'desktop' => UploadedFile::fake()->create('evil.svg', 10, 'image/svg+xml'),
        ]), ['Accept' => 'application/json'])->assertStatus(422);

        $this->post('/appearance', $this->fields([
            'phone' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ]), ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_rejects_pictures_over_10_mb(): void
    {
        $this->seed();
        $this->actAs();

        $this->post('/appearance', $this->fields([
            'desktop' => UploadedFile::fake()->image('big.jpg', 1000, 1000)->size(10241),
        ]), ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_rejects_out_of_range_values(): void
    {
        $this->seed();
        $this->actAs();

        $this->postJson('/appearance', $this->fields(['dim' => 95]))->assertStatus(422);
        $this->postJson('/appearance', $this->fields(['blur' => -1]))->assertStatus(422);
        $this->postJson('/appearance', $this->fields(['focus_x' => 101]))->assertStatus(422);
        $this->postJson('/appearance', $this->fields(['accent' => 'red; background:url(x)']))->assertStatus(422);
    }

    public function test_one_users_look_does_not_touch_anothers(): void
    {
        $this->seed();
        $other = User::factory()->create();
        Appearance::create(['user_id' => $other->id, 'dim' => 10, 'blur' => 5, 'accent' => '#C4B5FD']);
        $this->actAs();

        $this->postJson('/appearance', $this->fields())->assertOk();

        $theirs = Appearance::where('user_id', $other->id)->first();
        $this->assertSame([10, 5, '#C4B5FD'], [$theirs->dim, $theirs->blur, $theirs->accent]);
    }

    public function test_a_user_with_a_password_who_is_not_logged_in_cannot_save(): void
    {
        $this->seed();
        $user = User::find(1);
        $user->update(['password' => bcrypt('secret')]);
        $this->withSession(['current_user' => $user->fresh()]);

        $this->postJson('/appearance', $this->fields())->assertStatus(401);
        $this->assertSame(0, Appearance::count());
    }

    public function test_roles_mode_needs_the_admin_role(): void
    {
        $this->seed();
        config([
            'app.auth_roles_enable' => true,
            'app.auth_roles_header' => 'X-Roles',
            'app.auth_roles_http_header' => self::ROLES_SERVER_KEY,
            'app.auth_roles_admin' => 'admin',
            'app.auth_roles_delimiter' => ',',
        ]);
        $_SERVER[self::ROLES_SERVER_KEY] = 'family';

        $this->postJson('/appearance', $this->fields(), ['X-Roles' => 'family'])->assertStatus(403);
    }

    public function test_dash_draws_the_saved_look(): void
    {
        $this->seed();
        $user = $this->actAs();
        Appearance::create([
            'user_id' => $user->id, 'dim' => 40, 'blur' => 12, 'focus_x' => 30, 'focus_y' => 70,
            'accent' => '#1E3A8A', 'phone_image' => 'backgrounds/phone.jpg',
        ]);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('--accent: #1E3A8A', false);
        $response->assertSee('--accent-ink: #FFFFFF', false);
        $response->assertSee('--dim: 0.4', false);
        $response->assertSee('--blur: 12px', false);
        $response->assertSee('--focus: 30% 70%', false);
        $response->assertSee('has-phone-bg', false);
        $response->assertSee('id="glass-appearance"', false);
    }

    public function test_dash_uses_the_defaults_without_a_saved_look(): void
    {
        $this->seed();

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('--accent: #7DD3FC', false);
        $response->assertSee('--dim: 0.25', false);
        $response->assertDontSee('has-phone-bg', false);
    }

    public function test_saves_the_start_page_and_keeps_it_when_left_out(): void
    {
        $this->seed();
        $user = $this->actAs();

        $this->postJson('/appearance', $this->fields(['default_view' => 'classic']))
            ->assertOk()
            ->assertJson(['default_view' => 'classic']);
        $this->assertSame('classic', Appearance::where('user_id', $user->id)->first()->default_view);

        $this->postJson('/appearance', $this->fields())->assertOk()->assertJson(['default_view' => 'classic']);
        $this->assertSame('classic', Appearance::where('user_id', $user->id)->first()->default_view);
    }

    public function test_rejects_an_unknown_start_page(): void
    {
        $this->seed();
        $this->actAs();

        $this->postJson('/appearance', $this->fields(['default_view' => 'retro']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('default_view');
    }

    public function test_home_shows_the_users_start_page_and_both_stay_reachable(): void
    {
        $this->seed();
        $user = $this->actAs();

        $this->get('/')->assertOk()->assertSee('class="glass-body', false);

        Appearance::create(['user_id' => $user->id, 'default_view' => 'classic']);

        $this->get('/')->assertOk()->assertSee('id="sortable"', false)->assertDontSee('class="glass-body', false);
        $this->get('/glass')->assertOk()->assertSee('class="glass-body', false);
        $this->get('/classic')->assertOk()->assertSee('id="sortable"', false);
    }

    public function test_without_a_choice_home_follows_the_instance_default(): void
    {
        $this->seed();
        $this->actAs();
        config(['gusgato.dash' => 'classic']);

        $this->get('/')->assertOk()->assertSee('id="sortable"', false);
    }

    public function test_a_public_front_visitor_gets_the_shown_users_start_page(): void
    {
        $this->seed();
        $user = User::find(1);
        $user->forceFill(['password' => bcrypt('secret'), 'public_front' => 1])->save();
        Appearance::create(['user_id' => 1, 'default_view' => 'classic']);
        $this->withSession(['current_user' => $user->fresh()]);

        $this->get('/')->assertOk()->assertSee('id="sortable"', false);
    }

    public function test_the_panel_offers_the_start_page_and_classic_links_to_it(): void
    {
        $this->seed();
        $user = $this->actAs();
        Appearance::create(['user_id' => $user->id, 'default_view' => 'classic']);

        $this->get('/glass')->assertOk()
            ->assertSee('data-view="classic"', false)
            ->assertSee('name="default_view" value="classic"', false);
        $this->get('/classic')->assertOk()->assertSee('/glass#appearance', false);
    }

    /**
     * A PNG header of the given size: enough for the mimes and dimensions rules, no GD needed.
     */
    private function png(int $width, int $height): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\0\0\0", $width), $height)))
            .$chunk('IEND', '');
    }

    public function test_sets_and_removes_the_profile_photo(): void
    {
        $this->seed();
        $user = $this->actAs();

        $this->post('/appearance', $this->fields([
            'avatar' => UploadedFile::fake()->createWithContent('avatar.png', $this->png(8, 8)),
        ]), ['Accept' => 'application/json'])->assertOk()->assertJsonPath('avatar', fn ($url) => str_contains($url, '/storage/avatars/'));

        $path = $user->fresh()->avatar;
        $this->assertStringStartsWith('avatars/', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame($path, session('current_user')->avatar);

        $this->postJson('/appearance', $this->fields(['remove_avatar' => true]))
            ->assertOk()->assertJson(['avatar' => null]);
        $this->assertNull($user->fresh()->avatar);
        Storage::disk('public')->assertExists($path);
    }

    public function test_saving_the_look_leaves_the_profile_photo_alone(): void
    {
        $this->seed();
        $user = $this->actAs(['avatar' => 'avatars/me.jpg']);

        $this->postJson('/appearance', $this->fields())->assertOk()->assertJsonPath('avatar', fn ($url) => str_ends_with($url, 'avatars/me.jpg'));
        $this->assertSame('avatars/me.jpg', $user->fresh()->avatar);
    }

    public function test_rejects_a_profile_photo_that_is_too_big_or_not_an_image(): void
    {
        $this->seed();
        $user = $this->actAs();

        $this->post('/appearance', $this->fields([
            'avatar' => UploadedFile::fake()->createWithContent('avatar.png', $this->png(1200, 1200)),
        ]), ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('avatar');

        $this->post('/appearance', $this->fields([
            'avatar' => UploadedFile::fake()->createWithContent('avatar.jpg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
        ]), ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('avatar');

        $this->assertNull($user->fresh()->avatar);
    }

    public function test_the_panel_shows_the_profile_photo(): void
    {
        $this->seed();
        $this->actAs(['avatar' => 'avatars/me.jpg', 'username' => 'eva']);

        $this->get('/glass')->assertOk()
            ->assertSee('data-avatar="http', false)
            ->assertSee('data-initial="E"', false)
            ->assertSee('id="appearance-avatar"', false);
    }

    public function test_a_failed_upload_changes_nothing(): void
    {
        $this->seed();
        $user = $this->actAs();
        Appearance::create(['user_id' => $user->id, 'dim' => 25, 'blur' => 18, 'default_view' => 'glass']);

        // The avatar is the last file stored; make storing it fail.
        $disk = Storage::disk('public');
        $failing = \Mockery::mock($disk)->makePartial();
        $failing->shouldReceive('putFileAs')->andReturnUsing(
            fn ($path, ...$rest) => str_starts_with((string) $path, 'avatars') ? false : $disk->putFileAs($path, ...$rest)
        );
        Storage::set('public', $failing);

        $this->post('/appearance', $this->fields([
            'default_view' => 'classic',
            'phone' => UploadedFile::fake()->createWithContent('phone.png', $this->png(8, 8)),
            'avatar' => UploadedFile::fake()->createWithContent('avatar.png', $this->png(8, 8)),
        ]), ['Accept' => 'application/json'])->assertStatus(500);

        $saved = Appearance::where('user_id', $user->id)->first();
        $this->assertSame([25, 18, 'glass', null], [$saved->dim, $saved->blur, $saved->default_view, $saved->phone_image]);
        $this->assertNull($user->fresh()->avatar);
    }
}
