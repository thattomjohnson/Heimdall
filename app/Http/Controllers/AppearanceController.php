<?php

namespace App\Http\Controllers;

use App\Appearance;
use App\Http\Controllers\Concerns\ChecksRolesAdmin;
use App\Setting;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * heimdall-gusgato: saves the current user's Glass look (Appearance panel),
 * start page and profile photo.
 *
 * The browser shrinks and re-saves photos as JPEG before they get here; the
 * server still only accepts real JPEG/PNG/WebP images up to 10 MB. Replaced
 * images are left on disk (backgrounds/), never deleted.
 */
class AppearanceController extends Controller
{
    use ChecksRolesAdmin;

    // The browser crops profile photos square and shrinks them to 512 px first.
    private const AVATAR_RULES = ['nullable', 'file', 'mimes:jpeg,jpg,png,webp', 'max:2048', 'dimensions:max_width=1024,max_height=1024'];

    private const IMAGE_RULES = ['nullable', 'file', 'mimes:jpeg,jpg,png,webp', 'max:10240', 'dimensions:max_width=4096,max_height=4096'];

    public function __construct()
    {
        $this->middleware('allowed');
    }

    public function update(Request $request): JsonResponse
    {
        if (! $this->mayEdit($request)) {
            abort(403);
        }

        $data = $request->validate([
            'dim' => ['required', 'integer', 'min:0', 'max:80'],
            'blur' => ['required', 'integer', 'min:0', 'max:40'],
            'focus_x' => ['required', 'integer', 'min:0', 'max:100'],
            'focus_y' => ['required', 'integer', 'min:0', 'max:100'],
            'accent' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'desktop' => self::IMAGE_RULES,
            'phone' => self::IMAGE_RULES,
            'remove_desktop' => ['nullable', 'boolean'],
            'remove_phone' => ['nullable', 'boolean'],
            'default_view' => ['nullable', Rule::in(Appearance::VIEWS)],
            'avatar' => self::AVATAR_RULES,
            'remove_avatar' => ['nullable', 'boolean'],
        ]);

        $user = User::currentUser();
        $appearance = Appearance::firstOrNew(['user_id' => $user->getId()]);
        $appearance->fill([
            'dim' => $data['dim'],
            'blur' => $data['blur'],
            'focus_x' => $data['focus_x'],
            'focus_y' => $data['focus_y'],
            'accent' => isset($data['accent']) ? strtoupper($data['accent']) : null,
        ]);

        if (isset($data['default_view'])) {
            $appearance->default_view = $data['default_view'];
        }

        if ($request->hasFile('phone')) {
            $appearance->phone_image = $this->store($request->file('phone'));
        } elseif ($request->boolean('remove_phone')) {
            $appearance->phone_image = null;
        }
        $appearance->save();

        $desktop = Setting::where('key', 'background_image')->first();
        if ($desktop && $request->hasFile('desktop')) {
            $path = $this->store($request->file('desktop'));
            $user->settings()->detach($desktop->id);
            $user->settings()->save($desktop, ['uservalue' => $path]);
        } elseif ($desktop && $request->boolean('remove_desktop')) {
            $user->settings()->detach($desktop->id);
        }

        // Upstream's users.avatar, so /classic, the user picker and the Users page show it too.
        // The old file stays on disk, like replaced backgrounds.
        if ($request->hasFile('avatar') || $request->boolean('remove_avatar')) {
            $user->avatar = $request->hasFile('avatar')
                ? $this->store($request->file('avatar'), 'avatars')
                : null;
            $user->save();
            // The signed-in user is kept in the session; keep that copy current.
            session(['current_user' => $user]);
        }

        $desktop_path = Setting::fetch('background_image');

        return response()->json([
            'desktop' => $desktop_path ? asset('storage/'.$desktop_path) : null,
            'phone' => $appearance->phone_image ? asset('storage/'.$appearance->phone_image) : null,
            'accent' => $appearance->accentColour(),
            'accent_ink' => $appearance->accentInk(),
            'default_view' => $appearance->defaultView(),
            'avatar' => $user->avatar ? asset('storage/'.$user->avatar) : null,
        ]);
    }

    private function store(UploadedFile $file, string $folder = 'backgrounds'): string
    {
        $path = $file->store($folder, 'public');
        if (! $path) {
            abort(500, 'The image could not be stored.');
        }

        return $path;
    }
}
