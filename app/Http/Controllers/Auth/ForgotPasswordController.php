<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\User;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

/**
 * heimdall-gusgato: "Forgot password?" sends a reset link by email.
 *
 * Only offered when mail is set up (MAIL_PASSWORD, see config/gusgato.php).
 * The answer is the same whether or not an account uses the address, and
 * whether or not an email went out, so the form can't be used to find out
 * which addresses have accounts. One email per account per minute (the
 * broker's throttle), and five requests per minute per visitor.
 */
class ForgotPasswordController extends Controller
{
    use SendsPasswordResetEmails;

    public const SENT = 'If an account uses that address, we have emailed it a link to choose a new password. '
        .'The link works for 60 minutes.';

    public function __construct()
    {
        $this->middleware('guest');
        $this->middleware('throttle:5,1')->only('sendResetLinkEmail');
    }

    public function showLinkRequestForm(): View
    {
        abort_unless(config('gusgato.password_reset.enabled'), 404);

        return view('auth.passwords.email');
    }

    public function sendResetLinkEmail(Request $request): RedirectResponse
    {
        abort_unless(config('gusgato.password_reset.enabled'), 404);
        $this->validateEmail($request);

        $email = (string) $request->input('email');
        // Users without a password have nothing to reset: anyone can open them already.
        if (User::where('email', $email)->whereNotNull('password')->exists()) {
            try {
                $this->broker()->sendResetLink(['email' => $email]);
            } catch (Throwable $e) {
                // Never show mail errors to the visitor; the log says what went wrong.
                Log::error('Password reset email could not be sent: '.$e->getMessage());
            }
        }

        return back()->with('status', self::SENT);
    }
}
