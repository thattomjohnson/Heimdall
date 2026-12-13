<?php

namespace App\Http\Middleware;

use App\Item;
use App\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * heimdall-gusgato 0.10.0: adding, editing and removing apps and tags is for admins, and on those
 * pages item queries see the library instead of the admin's own dashboard.
 * Everyone else can still pin, hide and arrange the tiles they were given.
 */
class ManageApps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! User::currentIsAdmin()) {
            if ($request->expectsJson()) {
                abort(403, 'Apps are managed by an admin.');
            }

            return redirect()->route('dash')->withErrors(['apps' => 'Apps are added and changed by an admin.']);
        }

        Item::$library = true;

        try {
            return $next($request);
        } finally {
            Item::$library = false;
        }
    }
}
