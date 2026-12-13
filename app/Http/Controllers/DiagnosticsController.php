<?php

namespace App\Http\Controllers;

use App\Feed;
use App\Feeds\Feeds;
use App\Item;
use App\ItemStatus;
use App\Status\StatusChecker;
use App\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * heimdall-gusgato 0.9.0: one admin-only page that says whether the background parts
 * are working: version, scheduler, queue, each widget feed and the tile checks.
 * It shows no addresses, keys or upstream messages beyond the stored short errors.
 */
class DiagnosticsController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->middleware('allowed');
    }

    public function __invoke(): View|RedirectResponse
    {
        if (! User::currentIsAdmin()) {
            return redirect()->route('dash');
        }

        $lastRun = Cache::get(StatusChecker::LAST_RUN_KEY);
        $lastRun = $lastRun ? Carbon::parse($lastRun) : null;

        $feedRows = Schema::hasTable('feeds') ? Feed::all()->keyBy('key') : collect();
        $feeds = [];
        foreach (Feeds::sources() as $key => $source) {
            $row = $feedRows->get($key);
            $feeds[$key] = [
                'configured' => $source->configured(),
                'ok' => (bool) $row?->ok,
                'error' => $row?->error,
                'fetched_at' => $row?->fetched_at,
                'attempted_at' => $row?->attempted_at,
                'interval' => $source->interval(),
            ];
        }

        $statuses = Schema::hasTable('item_statuses') ? ItemStatus::all() : collect();
        $tiles = Item::withoutGlobalScope('user_id')->where('type', 0)->whereNull('deleted_at')
            ->where('user_id', '!=', Item::LIBRARY_USER)
            ->get(['id', 'title', 'url', 'status_url']);
        $down = $statuses->where('state', 'down')
            ->map(fn (ItemStatus $s) => ['title' => $tiles->firstWhere('id', $s->item_id)?->title, 'status' => $s])
            ->filter(fn ($row) => $row['title'] !== null)
            // Each user has their own copy of a shared app: list it once.
            ->unique('title')
            ->values();

        return view('settings.diagnostics', [
            'version' => self::version(),
            'php' => PHP_VERSION,
            'scheduler_ok' => $lastRun !== null && $lastRun->gt(now()->subMinutes(3)),
            'last_status_run' => $lastRun,
            'jobs_waiting' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : null,
            'oldest_job' => Schema::hasTable('jobs') ? DB::table('jobs')->min('created_at') : null,
            'jobs_failed' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null,
            'feeds' => $feeds,
            'tiles' => $tiles->count(),
            'checked' => $statuses->filter(fn (ItemStatus $s) => $s->isFresh())->count(),
            'up' => $statuses->where('state', 'up')->count(),
            'down' => $down,
            'unchecked' => $tiles->filter(fn (Item $i) => $i->statusTarget() === null)->count(),
        ]);
    }

    private static function version(): string
    {
        foreach (['/app/gusgato_version', base_path('VERSION')] as $file) {
            if (is_readable($file) && ($v = trim((string) file_get_contents($file))) !== '') {
                return $v;
            }
        }

        return 'unknown';
    }
}
