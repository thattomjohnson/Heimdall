<?php

namespace App\Http\Controllers;

use App\Appearance;
use App\Http\Controllers\Concerns\ChecksRolesAdmin;
use App\Feed;
use App\Item;
use App\User;
use App\Widget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * heimdall-gusgato: saves the current user's widget layout (Glass dashboard,
 * and the widget strip on the classic one).
 */
class WidgetController extends Controller
{
    use ChecksRolesAdmin;

    public function __construct()
    {
        $this->middleware('allowed');
    }

    /**
     * The cached data behind live widgets (weather, internet, calendar).
     * Read-only and the same for every user; nothing here is fetched live.
     */
    public function data(): JsonResponse
    {
        return response()->json(['feeds' => Feed::snapshot(), 'now' => now()->toIso8601String()])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Replace the current user's widgets with the posted layout. With scope
     * "classic" (the classic dashboard, which has no Apps widgets) the user's
     * Apps widgets are kept as they are and only the others are replaced.
     */
    public function update(Request $request): JsonResponse
    {
        if (! $this->mayEdit($request)) {
            abort(403);
        }

        $cols = Widget::COLUMNS;
        $data = $request->validate([
            'widgets' => ['present', 'array', 'max:'.Widget::MAX_WIDGETS],
            'widgets.*.type' => ['required', 'string', Rule::in(array_keys(Widget::TYPES))],
            'widgets.*.x' => ['required', 'integer', 'min:0', 'max:'.($cols - 1)],
            'widgets.*.y' => ['required', 'integer', 'min:0', 'max:1000'],
            'widgets.*.w' => ['required', 'integer', 'min:1', 'max:'.$cols],
            'widgets.*.h' => ['required', 'integer', 'min:1', 'max:60'],
            'widgets.*.config' => ['nullable', 'array'],
            'widgets.*.config.tag' => ['nullable', 'string', 'max:20'],
            'scope' => ['nullable', Rule::in(['all', 'classic'])],
        ]);

        $user = User::currentUser();
        $kept = [];
        if (($data['scope'] ?? 'all') === 'classic') {
            if (collect($data['widgets'])->contains('type', 'apps')) {
                return response()->json(['message' => 'The classic dashboard has no Apps widgets.'], 422);
            }
            // forUser() gives the defaults when nothing is saved yet, so the
            // default Apps widget is saved here rather than lost.
            $kept = Widget::forUser($user)->where('type', 'apps')
                ->map(fn (Widget $widget) => $widget->only(['type', 'x', 'y', 'w', 'h', 'config']))
                ->values()->all();
            if (count($kept) + count($data['widgets']) > Widget::MAX_WIDGETS) {
                return response()->json(['message' => 'That is more than '.Widget::MAX_WIDGETS.' widgets.'], 422);
            }
        }

        $rows = $kept;
        foreach ($data['widgets'] as $i => $widget) {
            // Check the edge with the final width, after raising it to the type's minimum.
            $w = max($widget['w'], Widget::TYPES[$widget['type']]['minW']);
            if ($widget['x'] + $w > $cols) {
                return response()->json([
                    'message' => "Widget $i runs past the right edge of the grid.",
                ], 422);
            }
            $rows[] = [
                'type' => $widget['type'],
                'x' => $widget['x'],
                'y' => $widget['y'],
                'w' => $w,
                'h' => max($widget['h'], Widget::TYPES[$widget['type']]['minH']),
                'config' => $this->config($widget),
            ];
        }

        DB::transaction(function () use ($user, $rows) {
            Widget::where('user_id', $user->getId())->delete();
            foreach ($rows as $row) {
                Widget::create($row + ['user_id' => $user->getId()]);
            }
            // From now on an empty layout means "empty", not "first visit".
            Appearance::updateOrCreate(['user_id' => $user->getId()], ['layout_saved' => true]);
        });

        return response()->json([
            'saved' => count($rows) - count($kept),
        ]);
    }

    /**
     * Keep only the options a widget type understands. An apps widget shows
     * "all" or one tag; a tag the user can't see falls back to "all".
     */
    private function config(array $widget): array
    {
        if ($widget['type'] !== 'apps') {
            return [];
        }

        $tag = (string) ($widget['config']['tag'] ?? 'all');
        if ($tag !== 'all') {
            // Item's global scope limits this to the current user's tags.
            $exists = ctype_digit($tag)
                && Item::where('type', 1)->where('id', (int) $tag)->exists();
            if (! $exists) {
                $tag = 'all';
            }
        }

        return ['tag' => $tag];
    }
}
