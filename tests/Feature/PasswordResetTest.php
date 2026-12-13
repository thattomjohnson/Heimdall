<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * heimdall-gusgato: "Forgot password?" by email (0.7.0).
 */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const SENT = 'If an account uses that address, we have emailed it';

    private function enable(array $extra = []): void
    {
        config(['gusgato.password_reset.enabled' => true, 'gusgato.password_reset.public_url' => 'https://apps.example.com'] + $extra);
    }

    private function member(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['username' => 'eva', 'email' => 'eva@example.com', 'password' => Hash::make('old-password')]);
    }

    public function test_nothing_is_offered_until_mail_is_set_up(): void
    {
        $this->seed();
        config(['gusgato.password_reset.enabled' => false]);

        $this->get('/login')->assertOk()->assertDontSee('Forgot password?');
        $this->get('/password/reset')->assertNotFound();
        $this->post('/password/email', ['email' => 'eva@example.com'])->assertNotFound();
    }

    public function test_a_known_address_gets_a_link_to_the_public_address(): void
    {
        $this->seed();
        $this->enable();
        Notification::fake();
        $eva = $this->member();

        $this->get('/login')->assertOk()->assertSee('Forgot password?');
        $this->get('/password/reset')->assertOk()->assertSee('Forgot your password?');

        $this->from('/password/reset')->post('/password/email', ['email' => 'eva@example.com'])
            ->assertRedirect('/password/reset')->assertSessionHas('status', fn ($s) => str_starts_with($s, self::SENT));

        Notification::assertSentTo($eva, ResetPassword::class, function (ResetPassword $notification) use ($eva) {
            $mail = $notification->toMail($eva);
            $this->assertSame('Choose a new Heimdall password', $mail->subject);
            $this->assertStringStartsWith('https://apps.example.com/password/reset/'.$notification->token.'?email=eva%40example.com', $mail->actionUrl);

            return true;
        });
    }

    public function test_unknown_and_passwordless_addresses_get_the_same_answer_and_no_email(): void
    {
        $this->seed();
        $this->enable();
        Notification::fake();
        $open = $this->member(['username' => 'kid', 'email' => 'kid@example.com', 'password' => null]);

        foreach (['nobody@example.com', 'kid@example.com'] as $email) {
            $this->from('/password/reset')->post('/password/email', ['email' => $email])
                ->assertRedirect('/password/reset')->assertSessionHas('status', fn ($s) => str_starts_with($s, self::SENT));
        }

        Notification::assertNothingSent();
    }

    public function test_one_email_per_account_per_minute(): void
    {
        $this->seed();
        $this->enable();
        Notification::fake();
        $eva = $this->member();

        $this->post('/password/email', ['email' => 'eva@example.com'])->assertSessionHas('status');
        $this->post('/password/email', ['email' => 'eva@example.com'])->assertSessionHas('status', fn ($s) => str_starts_with($s, self::SENT));

        Notification::assertSentToTimes($eva, ResetPassword::class, 1);
    }

    public function test_a_mail_failure_is_logged_not_shown(): void
    {
        $this->seed();
        $this->enable(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 2]);
        $this->member();

        $this->post('/password/email', ['email' => 'eva@example.com'])
            ->assertRedirect()->assertSessionHas('status', fn ($s) => str_starts_with($s, self::SENT))->assertSessionHasNoErrors();
    }

    public function test_a_good_link_sets_the_password_and_signs_in(): void
    {
        $this->seed();
        $this->enable();
        $eva = $this->member();
        $token = Password::broker()->createToken($eva);

        $this->get('/password/reset/'.$token.'?email=eva@example.com')->assertOk()
            ->assertSee('Choose a new password')->assertSee('value="eva@example.com"', false);

        $this->post('/password/reset', [
            'token' => $token, 'email' => 'eva@example.com',
            'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass',
        ])->assertRedirect('/')->assertSessionHas('success');

        $this->assertTrue(Hash::check('brand-new-pass', $eva->fresh()->password));
        $this->assertAuthenticatedAs($eva->fresh());
        $this->assertSame($eva->id, session('current_user')->id);
    }

    public function test_a_wrong_or_used_link_changes_nothing(): void
    {
        $this->seed();
        $this->enable();
        $eva = $this->member();

        $this->from('/password/reset/bad')->post('/password/reset', [
            'token' => 'not-the-token', 'email' => 'eva@example.com',
            'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass',
        ])->assertRedirect('/password/reset/bad')->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('old-password', $eva->fresh()->password));
        $this->assertGuest();
    }
}
