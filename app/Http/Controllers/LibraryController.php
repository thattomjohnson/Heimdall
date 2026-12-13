<?php

namespace App\Http\Controllers;

use App\Item;
use App\Library\Library;
use App\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * heimdall-gusgato 0.10.0: Settings → Applications. One grid of every library app and tag
 * against every user, plus "Everyone" (which also covers users added later). Admin only
 * (the manage-apps middleware on the routes).
 */
class LibraryController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->middleware('allowed');
    }

    public function index(): View
    {
        return view('settings.applications', [
            'tags' => Library::entries()->where('type', 1)->orderBy('title')->get(),
            'apps' => Library::entries()->where('type', 0)->orderBy('title')->get(),
            'users' => User::orderBy('id')->get(),
            'assigned' => Library::assignments(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'assign' => 'array',
            'assign.*' => 'array',
            'assign.*.*' => 'integer',
            'everyone' => 'array',
        ]);

        $assign = (array) $request->input('assign', []);
        $everyone = (array) $request->input('everyone', []);

        // Tags first, so apps given in the same save land in them.
        foreach (Library::entries()->orderBy('type', 'desc')->get() as $entry) {
            Library::assign(
                $entry,
                array_map('intval', (array) ($assign[$entry->id] ?? [])),
                (bool) ($everyone[$entry->id] ?? false)
            );
        }

        return redirect()->route('settings.applications')->with('success', 'Applications saved.');
    }
}
