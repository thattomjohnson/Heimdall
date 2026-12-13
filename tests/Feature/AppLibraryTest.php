<?php

namespace Tests\Feature;

use App\Item;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * heimdall-gusgato 0.10.0: admins keep apps and tags in a library and give them to users,
 * who arrange (order, pin) their own copies.
 */
class AppLibraryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::findOrFail(1);
    }

    private function actAs(User $user): void
    {
        $this->withSession(['current_user' => $user]);
    }

    private function user(string $name, array $extra = []): User
    {
        return User::factory()->create(array_merge(['username' => $name, 'password' => null, 'public_front' => 0], $extra));
    }

    private function entry(string $title, array $extra = []): Item
    {
        $entry = Item::factory()->library()->create(array_merge(['title' => $title, 'pinned' => 1], $extra));
        if ((int) $entry->type === 0) {
            DB::table('item_tag')->insert(['item_id' => $entry->id, 'tag_id' => 0]); // on the home dashboard
        }

        return $entry;
    }

    private function copyOf(Item $entry, User $user): ?Item
    {
        return Item::withoutGlobalScope('user_id')->where('library_id', $entry->id)->where('user_id', $user->id)->first();
    }

    private function save(array $assign, array $everyone = []): void
    {
        $this->actAs($this->admin);
        $this->post('/settings/applications', ['assign' => $assign, 'everyone' => $everyone])
            ->assertRedirect(route('settings.applications'));
    }

    public function test_the_grid_is_for_admins_only(): void
    {
        $plex = $this->entry('Plex');
        $eva = $this->user('eva');

        $this->actAs($this->admin);
        $this->get('/settings/applications')->assertOk()->assertSee('Plex')->assertSee('eva')
            ->assertSee('name="assign['.$plex->id.'][]"', false);

        $this->actAs($eva);
        $this->get('/settings/applications')->assertRedirect(route('dash'));
        $this->post('/settings/applications', ['assign' => [$plex->id => [$eva->id]]])->assertRedirect(route('dash'));
        $this->assertNull($this->copyOf($plex, $eva));
    }

    public function test_ticking_a_user_gives_them_the_tile_and_unticking_removes_it(): void
    {
        $plex = $this->entry('Plex', ['url' => 'http://plex.test']);
        $eva = $this->user('eva');

        $this->save([$plex->id => [$eva->id]]);
        $copy = $this->copyOf($plex, $eva);
        $this->assertNotNull($copy);
        $this->assertSame('http://plex.test', $copy->url);
        $this->assertNull($this->copyOf($plex, $this->admin));

        $this->actAs($eva);
        $this->get('/classic')->assertOk()->assertSee('Plex');

        $this->save([]);
        $this->assertSame(0, Item::withoutGlobalScopes()->withTrashed()->where('library_id', $plex->id)->count());
    }

    public function test_everyone_covers_users_added_later(): void
    {
        $plex = $this->entry('Plex');
        $eva = $this->user('eva');

        $this->save([], [$plex->id => 1]);
        $this->assertNotNull($this->copyOf($plex, $eva));
        $this->assertNotNull($this->copyOf($plex, $this->admin));
        $this->assertTrue((bool) $plex->fresh()->for_everyone);

        $this->actAs($this->admin);
        $this->post('/users', ['username' => 'sam', 'email' => 'sam@example.test', 'public_front' => 0])->assertStatus(302);
        $this->assertNotNull($this->copyOf($plex, User::where('username', 'sam')->sole()));
    }

    public function test_users_keep_their_own_order_and_pins_when_the_admin_edits_the_app(): void
    {
        $plex = $this->entry('Plex');
        $eva = $this->user('eva');
        $this->save([$plex->id => [$eva->id, $this->admin->id]]);

        $evaCopy = $this->copyOf($plex, $eva);
        $this->actAs($eva);
        $this->get('/items/unpin/'.$evaCopy->id)->assertRedirect(route('dash'));
        $this->post('/order', ['order' => ['x', $evaCopy->id]]);

        $this->actAs($this->admin);
        $this->patch('/items/'.$plex->id, [
            'appid' => 'null', 'title' => 'Plex Media', 'url' => 'http://plex.test', 'pinned' => 1, 'tags' => [0],
        ])->assertStatus(302);

        $evaCopy->refresh();
        $this->assertSame('Plex Media', $evaCopy->title);
        $this->assertFalse((bool) $evaCopy->pinned);
        $this->assertSame(1, (int) $evaCopy->order);
        $this->assertTrue((bool) $this->copyOf($plex, $this->admin)->pinned);
    }

    public function test_copies_sit_in_the_users_copy_of_each_tag(): void
    {
        $media = $this->entry('Media', ['type' => 1, 'url' => 'media']);
        $plex = $this->entry('Plex');
        DB::table('item_tag')->where('item_id', $plex->id)->delete();
        DB::table('item_tag')->insert(['item_id' => $plex->id, 'tag_id' => $media->id]);
        $eva = $this->user('eva');

        // The app first, then the tag: the tile moves into the tag once it is given.
        $this->save([$plex->id => [$eva->id]]);
        $this->assertSame([], DB::table('item_tag')->where('item_id', $this->copyOf($plex, $eva)->id)->pluck('tag_id')->all());

        $this->save([$plex->id => [$eva->id], $media->id => [$eva->id]]);
        $this->assertSame(
            [(int) $this->copyOf($media, $eva)->id],
            DB::table('item_tag')->where('item_id', $this->copyOf($plex, $eva)->id)->pluck('tag_id')->map(fn ($id) => (int) $id)->all()
        );
    }

    public function test_trashing_and_restoring_an_app_takes_the_copies_along(): void
    {
        $plex = $this->entry('Plex');
        $eva = $this->user('eva');
        $this->save([$plex->id => [$eva->id]]);

        $this->post('/items/'.$plex->id, ['_method' => 'DELETE'])->assertRedirect(route('items.index'));
        $this->assertNull($this->copyOf($plex, $eva));
        $this->get('/items/restore/'.$plex->id)->assertRedirect(route('items.index'));
        $this->assertNotNull($this->copyOf($plex, $eva));
    }

    public function test_admin_flag_is_set_by_admins_and_user_one_stays_admin(): void
    {
        $eva = $this->user('eva');
        $this->actAs($this->admin);
        $this->patch('/users/'.$eva->id, ['username' => 'eva', 'email' => 'eva@example.test', 'public_front' => 0, 'is_admin' => 1])->assertStatus(302);
        $this->assertTrue($eva->fresh()->isAdmin());

        $this->patch('/users/1', ['username' => $this->admin->username, 'email' => $this->admin->email ?: 'a@example.test', 'public_front' => 1])->assertStatus(302);
        $this->assertTrue(User::find(1)->isAdmin());

        // A second admin can use the admin pages, and can't take their own admin away.
        $this->actAs($eva->fresh());
        $this->get('/settings/applications')->assertOk();
        $this->patch('/users/'.$eva->id, ['username' => 'eva', 'email' => 'eva@example.test', 'public_front' => 0])->assertStatus(302);
        $this->assertTrue($eva->fresh()->isAdmin());
    }

    public function test_users_who_are_not_admins_cannot_reach_the_users_pages(): void
    {
        $eva = $this->user('eva');
        $this->actAs($eva);
        $this->get('/users')->assertRedirect(route('dash'));
        $this->patch('/users/'.$eva->id, ['username' => 'eva', 'email' => 'eva@example.test', 'is_admin' => 1])
            ->assertRedirect(route('dash'));
        $this->assertFalse($eva->fresh()->isAdmin());
    }

    public function test_existing_tiles_move_into_the_library_without_losing_anyone_s_tiles(): void
    {
        $eva = $this->user('eva');
        // As left by 0.9.x: a tile Eva owns, a shared tile in a shared tag.
        $own = Item::factory()->create(['title' => 'Eva Notes', 'user_id' => $eva->id, 'order' => 4, 'pinned' => 0]);
        $tag = Item::factory()->create(['title' => 'Media', 'type' => 1, 'url' => 'media', 'user_id' => 0]);
        $shared = Item::factory()->create(['title' => 'Plex', 'user_id' => 0, 'order' => 2, 'pinned' => 1]);
        DB::table('item_tag')->insert(['item_id' => $shared->id, 'tag_id' => $tag->id]);

        (require database_path('migrations/2026_12_17_000001_move_items_into_library.php'))->up();

        // Eva's own tile is still the same row, now with a library entry given only to her.
        $own->refresh();
        $this->assertNotNull($own->library_id);
        $this->assertSame([$eva->id], Item::withoutGlobalScopes()->where('library_id', $own->library_id)->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(4, (int) $own->order);

        // The shared tile is for everyone: user 1 keeps the row, Eva gets a copy in her copy of the tag.
        $plexEntry = Item::withoutGlobalScopes()->where('title', 'Plex')->where('user_id', Item::LIBRARY_USER)->sole();
        $this->assertTrue((bool) $plexEntry->for_everyone);
        $this->assertSame(1, (int) $shared->fresh()->user_id);
        $evaPlex = $this->copyOf($plexEntry, $eva);
        $this->assertSame(2, (int) $evaPlex->order);
        $mediaEntry = Item::withoutGlobalScopes()->where('title', 'Media')->where('user_id', Item::LIBRARY_USER)->sole();
        $this->assertSame(
            [(int) $this->copyOf($mediaEntry, $eva)->id],
            DB::table('item_tag')->where('item_id', $evaPlex->id)->pluck('tag_id')->map(fn ($id) => (int) $id)->all()
        );
        $this->assertTrue(DB::table('item_tag')->where('item_id', $plexEntry->id)->where('tag_id', $mediaEntry->id)->exists());

        // Nobody sees a library entry: each user's queries find only their own copy.
        session(['current_user' => $eva]);
        $this->assertSame([$evaPlex->id], Item::where('title', 'Plex')->pluck('id')->all());
        session(['current_user' => $this->admin]);
        $this->assertSame([$shared->id], Item::where('title', 'Plex')->pluck('id')->all());
    }
}
