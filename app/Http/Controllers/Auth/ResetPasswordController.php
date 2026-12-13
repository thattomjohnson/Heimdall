<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Auth\ResetsPasswords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * heimdall-gusgato: the page the emailed reset link opens. A good token sets
 * the new password and signs the user in the way the login form does.
 */
class ResetPasswordController extends Controller
{
    use ResetsPasswords;

    protected string $redirectTo = '/';

    public function __construct()
    {
        $this->middleware('guest');
    }

    protected function resetPassword($user, $password): void
    {
        $user->password = Hash::make($password);
        $user->setRememberToken(Str::random(60));
        $user->save();

        event(new PasswordReset($user));

        Auth::login($user, true);
        session(['current_user' => $user]);
    }

    protected function sendResetResponse(Request $request, $response): RedirectResponse
    {
        return redirect($this->redirectPath())->with('success', 'Your new password is set.');
    }

    protected function sendResetFailedResponse(Request $request, $response): RedirectResponse
    {
        // Same words for a wrong, used or expired link, or an address that doesn't match it.
        return redirect()->back()
            ->withInput($request->only('email'))
            ->withErrors(['email' => 'This link has expired or does not match that address. Ask for a new one.']);
    }
}
