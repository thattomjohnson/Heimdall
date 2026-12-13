<?php

namespace Tests\Feature;

use App\Item;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * heimdall-gusgato 0.10.0: apps belong to the admin's library; each user only has copies.
 */
class ItemOwnershipTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create a passwordless user (so the "allowed" middleware lets the
     * request through) and make it the current session user.
     */
    private function actAsCurrentUser(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'password' => null,
            'public_front' => 1,
        ], $attributes));

        $this->withSession(['current_user' => $user]);

        return $user;
    }

    private function tile(array $extra = []): array
    {
        return $extra + [
            'pinned' => 1,
            'appid' => 'null',
            'website' => null,
            'title' => 'Owned Item',
            'colour' => '#00f',
            'url' => 'http://10.0.1.1',
            'tags' => [0],
        ];
    }

    public function test_an_admin_adds_apps_to_the_library_and_gets_a_copy(): void
    {
        $this->seed();
        $admin = $this->actAsCurrentUser(['is_admin' => true]);

        $this->post('/items', $this->tile())->assertRedirect(route('settings.applications'));

        $entry = Item::withoutGlobalScopes()->where('title', 'Owned Item')->where('user_id', Item::LIBRARY_USER)->first();
        $this->assertNotNull($entry);
        $copy = Item::withoutGlobalScopes()->where('library_id', $entry->id)->sole();
        $this->assertSame($admin->id, (int) $copy->user_id);
    }

    public function test_creating_an_item_ignores_a_crafted_user_id(): void
    {
        $this->seed();
        $this->actAsCurrentUser(['is_admin' => true]);
        $other = User::factory()->create();

        $this->post('/items', $this->tile(['title' => 'Crafted', 'user_id' => $other->id]))->assertStatus(302);

        $this->assertSame(0, Item::withoutGlobalScopes()->where('title', 'Crafted')->where('user_id', $other->id)->count());
        $this->assertSame(1, Item::withoutGlobalScopes()->where('title', 'Crafted')->where('user_id', Item::LIBRARY_USER)->count());
    }

    public function test_a_user_who_is_not_an_admin_cannot_add_or_change_apps(): void
    {
        $this->seed();
        $user = $this->actAsCurrentUser();
        $copy = Item::factory()->create(['title' => 'Given App', 'user_id' => $user->id]);

        $this->get('/items/create')->assertRedirect(route('dash'));
        $this->post('/items', $this->tile(['title' => 'Sneaky']))->assertRedirect(route('dash'));
        $this->patch('/items/'.$copy->id, $this->tile(['title' => 'Renamed']))->assertRedirect(route('dash'));
        $this->post('/items/'.$copy->id, ['_method' => 'DELETE'])->assertRedirect(route('dash'));
        $this->get('/tags/create')->assertRedirect(route('dash'));
        $this->postJson('api/item', $this->tile(['title' => 'Imported']))->assertForbidden();

        $this->assertSame(0, Item::withoutGlobalScopes()->whereIn('title', ['Sneaky', 'Imported'])->count());
        $this->assertSame('Given App', $copy->fresh()->title);
        $this->assertNull($copy->fresh()->deleted_at);
    }

    public function test_an_admin_editing_a_dashboard_tile_edits_its_library_entry(): void
    {
        $this->seed();
        $admin = $this->actAsCurrentUser(['is_admin' => true]);
        $this->post('/items', $this->tile());
        $copy = Item::withoutGlobalScopes()->where('title', 'Owned Item')->where('user_id', $admin->id)->sole();

        $this->get('/items/'.$copy->id.'/edit')->assertOk()->assertSee('Owned Item');
        $this->patch('/items/'.$copy->id, $this->tile(['title' => 'Edited', 'user_id' => 999]))
            ->assertRedirect(route('settings.applications'));

        $copy->refresh();
        $this->assertSame('Edited', $copy->title);
        $this->assertSame($admin->id, (int) $copy->user_id);
        $entry = Item::withoutGlobalScopes()->find($copy->library_id);
        $this->assertSame('Edited', $entry->title);
        $this->assertSame(Item::LIBRARY_USER, (int) $entry->user_id);
    }
}
