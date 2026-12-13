<?php

namespace App\Http\Controllers;

use App\Item;
use Illuminate\Http\JsonResponse;

/**
 * heimdall-gusgato: the tile status dots. The dashboard polls this; it only reads what
 * the scheduler stored and never contacts the apps itself.
 */
class StatusController extends Controller
{
    public function __construct()
    {
        $this->middleware('allowed');
    }

    public function __invoke(): JsonResponse
    {
        // The global scope limits this to the shown user's own tiles.
        $statuses = Item::with('status')
            ->where('type', 0)
            ->get(['id', 'url', 'status_url'])
            ->mapWithKeys(fn (Item $item) => [$item->id => $item->statusView()]);

        return response()->json(['statuses' => $statuses, 'now' => now()->toIso8601String()])
            ->header('Cache-Control', 'no-store');
    }
}
