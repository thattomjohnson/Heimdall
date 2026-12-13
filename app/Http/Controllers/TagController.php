<?php

namespace App\Http\Controllers;

use App\Item;
use App\Library\Library;
use App\User;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TagController extends Controller
{
    public function __construct()
    {
        $this->middleware('allowed');
    }

    /**
     * Display a listing of the resource.
     *
     * @return Application|Factory|View
     */
    public function index(Request $request): \Illuminate\View\View
    {
        $trash = (bool) $request->input('trash');

        $data['apps'] = Item::ofType('tag')->where('id', '>', 0)->orderBy('title', 'asc')->get();
        $data['trash'] = Item::ofType('tag')->where('id', '>', 0)->onlyTrashed()->get();
        if ($trash) {
            return view('tags.trash', $data);
        } else {
            return view('tags.list', $data);
        }
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Application|Factory|View
     */
    public function create(): \Illuminate\View\View
    {
        $data = [];

        return view('tags.create', $data);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $validatedData = $request->validate([
            'title' => 'required|max:255',
            'file' => 'image'
        ]);

        if ($request->hasFile('file')) {
            $path = $request->file('file')->store('icons', 'public');
            $request->merge([
                'icon' => $path,
            ]);
        }

        $slug = str_slug($request->title, '-', 'en_US');

        // set item type to tag (heimdall-gusgato 0.10.0: new tags go into the library)
        $request->merge([
            'type' => '1',
            'url' => $slug,
            'user_id' => Item::ownerForNew(),
        ]);
        $tag = Item::create($request->all());
        if ($tag->isLibraryEntry()) {
            Library::assign($tag, [(int) User::currentUser()->getId()], false);
        }

        $route = route('settings.applications', []);

        return redirect($route)
            ->with('success', __('app.alert.success.tag_created'));
    }

    /**
     * Display the specified resource.
     *
     * @param $slug
     */
    public function show($slug, Request $request): View
    {
        $item = Item::whereUrl($slug)->first();
        //print_r($item);
        $data['apps'] = $item->children()->forRoles($request)->pinned()->orderBy('order', 'asc')->get();
        $data['tag'] = $item->id;
        $data['all_apps'] = $item->children;

        $data['taglist'] = Item::ofType('tag')->where('id', '>', 0)->orderBy('title', 'asc')->get();

        return view('welcome', $data);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(int $id): View
    {
        // Get the item (a dashboard tag's id opens its library entry)
        $item = Item::findEntry($id);
        abort_if($item === null, 404);

        // show the edit form and pass the nerd
        return view('tags.edit')
            ->with('item', $item);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, int $id): RedirectResponse
    {
        $validatedData = $request->validate([
            'title' => 'required|max:255',
            'file' => 'image'
        ]);

        if ($request->hasFile('file')) {
            $path = $request->file('file')->store('icons', 'public');
            $request->merge([
                'icon' => $path,
            ]);
        }

        $slug = str_slug($request->title, '-', 'en_US');
        // set item type to tag
        $request->merge([
            'url' => $slug,
        ]);

        $entry = Item::findEntry($id);
        abort_if($entry === null, 404);

        // Exclude user_id so an update can never reassign ownership
        $entry->update($request->except(['user_id']));
        if ($entry->isLibraryEntry()) {
            Library::propagate($entry);
        }

        $route = route('settings.applications', []);

        return redirect($route)
        ->with('success', __('app.alert.success.tag_updated'));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, int $id): RedirectResponse
    {
        $force = (bool) $request->input('force');
        $entry = Item::findEntry($id);
        abort_if($entry === null || (int) $entry->id === 0, 404);

        // Users' copies go (or come back) with the library entry.
        if ($force) {
            Library::remove($entry);
            $entry->forceDelete();
        } else {
            Library::trash($entry);
            $entry->delete();
        }

        $route = route('tags.index', []);

        return redirect($route)
            ->with('success', __('app.alert.success.item_deleted'));
    }

    /**
     * Restore the specified resource from soft deletion.
     */
    public function restore(int $id): RedirectResponse
    {
        $entry = Item::withTrashed()->find($id);
        abort_if($entry === null, 404);
        $entry->restore();
        Library::restore($entry);
        $route = route('tags.index', []);

        return redirect($route)
            ->with('success', __('app.alert.success.item_restored'));
    }

    /**
     * Add item to tag
     *
     * @param $tag
     * @param $item
     * @return int 1|0
     */
    public function add($tag, $item): int
    {
        $tag = Item::find($tag);
        $item = Item::find($item);
        if ($tag && $item) {
            // only add items, not cats
            if ((int) $item->type === 0) {
                $tag->children()->attach($item);
                if ($item->isLibraryEntry()) {
                    Library::propagate($item);
                }

                return 1;
            }
        }

        return 0;
    }
}
