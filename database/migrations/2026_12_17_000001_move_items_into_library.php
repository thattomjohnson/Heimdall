<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * heimdall-gusgato 0.10.0: put every existing app and tag into the library, so nobody loses a tile.
 *
 * - A tile someone owns gets a library entry and stays theirs as their copy (same row, same id, so
 *   its order, pinned state, tags and status are kept).
 * - A shared tile (user_id 0) gets an entry marked for everyone. Its row becomes the first user's
 *   copy, and every other user gets a copy with the same order and pinned state.
 * - Tag membership is carried over to the entries, and to the new copies where the user has the tag.
 * Trashed rows and the home dashboard (id 0) are left as they are.
 */
return new class extends Migration
{
    private const LIBRARY_USER = -1;

    public function up(): void
    {
        DB::transaction(function () {
            $users = DB::table('users')->orderBy('id')->pluck('id')->all();

            // Tags first, so their entries exist before the apps that sit in them.
            $rows = DB::table('items')
                ->where('id', '!=', 0)
                ->whereNull('deleted_at')
                ->whereNull('library_id')
                ->where('user_id', '>=', 0)
                ->orderBy('type', 'desc')->orderBy('id')
                ->get();

            $entryOf = [];   // existing row id => library entry id
            $copies = [];    // entry id => [user id => copy row id]
            $newCopies = []; // [entry id, user id, copy row id] for rows made here

            foreach ($rows as $row) {
                $fields = (array) $row;
                unset($fields['id']);

                $entryId = DB::table('items')->insertGetId(array_merge($fields, [
                    'user_id' => self::LIBRARY_USER,
                    'library_id' => null,
                    'for_everyone' => (int) $row->user_id === 0,
                ]));
                $entryOf[$row->id] = $entryId;

                if ((int) $row->user_id !== 0) {
                    DB::table('items')->where('id', $row->id)->update(['library_id' => $entryId]);
                    $copies[$entryId][(int) $row->user_id] = $row->id;
                    continue;
                }

                if ($users === []) {
                    continue;
                }

                $first = array_shift($users);
                DB::table('items')->where('id', $row->id)->update(['user_id' => $first, 'library_id' => $entryId]);
                $copies[$entryId][$first] = $row->id;

                foreach ($users as $userId) {
                    $copyId = DB::table('items')->insertGetId(array_merge($fields, [
                        'user_id' => $userId,
                        'library_id' => $entryId,
                        'for_everyone' => false,
                    ]));
                    $copies[$entryId][$userId] = $copyId;
                    $newCopies[] = [$entryId, $userId, $copyId];
                }

                array_unshift($users, $first);
            }

            // Tag membership of the entries: the union of what their rows had.
            $now = now();
            $entryTags = [];
            foreach (DB::table('item_tag')->whereIn('item_id', array_keys($entryOf))->get() as $pivot) {
                $tag = (int) $pivot->tag_id === 0 ? 0 : ($entryOf[$pivot->tag_id] ?? null);
                if ($tag === null) {
                    continue;
                }
                $entryTags[$entryOf[$pivot->item_id]][$tag] = true;
            }
            foreach ($entryTags as $entryId => $tags) {
                foreach (array_keys($tags) as $tag) {
                    DB::table('item_tag')->insert([
                        'item_id' => $entryId, 'tag_id' => $tag, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            // New copies sit in the user's copy of each tag the entry is in.
            foreach ($newCopies as [$entryId, $userId, $copyId]) {
                foreach (array_keys($entryTags[$entryId] ?? []) as $tag) {
                    $userTag = $tag === 0 ? 0 : ($copies[$tag][$userId] ?? null);
                    if ($userTag === null) {
                        continue;
                    }
                    DB::table('item_tag')->insert([
                        'item_id' => $copyId, 'tag_id' => $userTag, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Older images ignore library entries (user_id -1) and show each user's copies, so going
        // back needs no data change.
    }
};
