<?php

namespace App\Library;

use App\Item;
use App\User;
use Illuminate\Support\Facades\DB;

/**
 * heimdall-gusgato 0.10.0: keeps each user's copies in step with the admin's library.
 *
 * A library entry is an items row owned by Item::LIBRARY_USER. A user who is given it gets their own
 * row with library_id set; the entry's details (name, address, icon, colour, config, tags) are copied
 * onto it, while order and pinned stay the user's.
 */
class Library
{
    /** Columns a user's copy never takes from the entry. */
    private const OWN_COLUMNS = [
        'id', 'user_id', 'library_id', 'for_everyone', 'order', 'pinned',
        'created_at', 'updated_at', 'deleted_at',
    ];

    public static function entries()
    {
        return Item::withoutGlobalScope('user_id')->where('user_id', Item::LIBRARY_USER);
    }

    /**
     * The users each entry is given to: [entry id => [user id, ...]] (live copies only).
     */
    public static function assignments(): array
    {
        $map = [];
        $rows = Item::withoutGlobalScope('user_id')->whereNotNull('library_id')
            ->get(['library_id', 'user_id']);
        foreach ($rows as $row) {
            $map[$row->library_id][] = (int) $row->user_id;
        }

        return $map;
    }

    /**
     * Give the entry to exactly these users (or to everyone, now and later).
     *
     * @param  int[]  $userIds
     */
    public static function assign(Item $entry, array $userIds, bool $everyone): void
    {
        DB::transaction(function () use ($entry, $userIds, $everyone) {
            $entry->for_everyone = $everyone;
            $entry->save();

            $all = User::pluck('id')->map(fn ($id) => (int) $id)->all();
            $wanted = $everyone ? $all : array_values(array_intersect($all, array_map('intval', $userIds)));

            $copies = $entry->copies()->get()->keyBy(fn ($copy) => (int) $copy->user_id);

            foreach ($wanted as $userId) {
                self::giveTo($entry, $userId, $copies->get($userId));
            }

            foreach ($copies as $userId => $copy) {
                if (! in_array($userId, $wanted, true)) {
                    $copy->forceDelete();
                }
            }
        });
    }

    /**
     * A new user gets every entry marked for everyone, tags before apps so tiles land in them.
     */
    public static function welcome(User $user): void
    {
        $entries = self::entries()->where('for_everyone', true)
            ->orderBy('type', 'desc')->orderBy('order')->get();
        foreach ($entries as $entry) {
            self::giveTo($entry, (int) $user->id, null);
        }
    }

    /**
     * After the admin edits an entry: copy its details and tags onto every copy.
     */
    public static function propagate(Item $entry): void
    {
        $fields = self::sharedFields($entry);
        $copies = $entry->copies()->get();

        DB::transaction(function () use ($entry, $fields, $copies) {
            foreach ($copies as $copy) {
                Item::withoutGlobalScope('user_id')->withTrashed()->whereKey($copy->id)->update($fields);
                self::syncTags($entry, $copy);
            }

            // An entry that is a tag: users' copies of apps in it follow too.
            if ((int) $entry->type === 1) {
                $members = DB::table('item_tag')->where('tag_id', $entry->id)->pluck('item_id');
                foreach (self::entries()->withTrashed()->whereIn('id', $members)->get() as $member) {
                    foreach ($member->copies()->get() as $copy) {
                        self::syncTags($member, $copy);
                    }
                }
            }
        });
    }

    /** Trash, restore or remove the copies along with their entry. */
    public static function trash(Item $entry): void
    {
        $entry->copies()->get()->each->delete();
    }

    public static function restore(Item $entry): void
    {
        $entry->copies()->onlyTrashed()->get()->each->restore();
    }

    public static function remove(Item $entry): void
    {
        $entry->copies()->get()->each->forceDelete();
    }

    private static function giveTo(Item $entry, int $userId, ?Item $copy): void
    {
        if ($copy !== null) {
            if ($copy->trashed()) {
                $copy->restore();
            }

            return;
        }

        $order = (int) Item::withoutGlobalScope('user_id')->where('user_id', $userId)
            ->where('type', $entry->type)->max('order') + 1;

        $copy = new Item;
        $copy->forceFill(array_merge(self::sharedFields($entry), [
            'user_id' => $userId,
            'library_id' => $entry->id,
            'for_everyone' => false,
            'order' => $order,
            'pinned' => $entry->pinned,
        ]));
        $copy->save();

        self::syncTags($entry, $copy);

        // A tag given later: the user's copies of the apps in it move into it.
        if ((int) $entry->type === 1) {
            $members = DB::table('item_tag')->where('tag_id', $entry->id)->pluck('item_id');
            $userCopies = Item::withoutGlobalScope('user_id')->withTrashed()
                ->whereIn('library_id', $members)->where('user_id', $userId)->get();
            foreach ($userCopies as $memberCopy) {
                $member = self::entries()->withTrashed()->find($memberCopy->library_id);
                if ($member !== null) {
                    self::syncTags($member, $memberCopy);
                }
            }
        }
    }

    private static function sharedFields(Item $entry): array
    {
        return array_diff_key($entry->getAttributes(), array_flip(self::OWN_COLUMNS));
    }

    /**
     * The copy sits in the owner's copy of each tag the entry is in (the home dashboard stays 0).
     * Tags the owner wasn't given are skipped.
     */
    private static function syncTags(Item $entry, Item $copy): void
    {
        $tagIds = [];
        foreach (DB::table('item_tag')->where('item_id', $entry->id)->pluck('tag_id') as $tag) {
            if ((int) $tag === 0) {
                $tagIds[] = 0;
                continue;
            }
            $userTag = Item::withoutGlobalScope('user_id')->where('library_id', $tag)
                ->where('user_id', $copy->user_id)->value('id');
            if ($userTag !== null) {
                $tagIds[] = (int) $userTag;
            }
        }

        $now = now();
        DB::table('item_tag')->where('item_id', $copy->id)->delete();
        foreach (array_unique($tagIds) as $tagId) {
            DB::table('item_tag')->insert([
                'item_id' => $copy->id, 'tag_id' => $tagId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
}
