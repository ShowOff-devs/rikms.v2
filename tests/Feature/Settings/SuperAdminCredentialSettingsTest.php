<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SuperAdminEmailChange;
use App\Services\PrivilegedCredentialSessions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

test('super admin email changes require the current password and confirmation from the new address', function () {
    Notification::fake();
    $admin = User::factory()->withTwoFactor()->create(['role' => 'super_admin', 'status' => 'active']);
    $oldEmail = $admin->email;
    $newEmail = 'new-admin@example.test';
    $change = ['name' => $admin->name, 'email' => $newEmail];

    $this->actingAs($admin)->patchJson(route('profile.update'), $change)
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');
    $this->patchJson(route('profile.update'), $change + ['current_password' => 'incorrect'])
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');
    Notification::assertNothingSent();

    $this->patch(route('profile.update'), $change + ['current_password' => 'password'])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('status', 'admin-email-confirmation-sent');
    expect($admin->fresh()->email)->toBe($oldEmail);

    Notification::assertSentOnDemand(SuperAdminEmailChange::class, fn ($notice, $channels, AnonymousNotifiable $recipient) => $recipient->routes['mail'] === $oldEmail && $notice->confirmationUrl === null);
    $confirmationUrl = null;
    Notification::assertSentOnDemand(SuperAdminEmailChange::class, function ($notice, $channels, AnonymousNotifiable $recipient) use ($newEmail, &$confirmationUrl): bool {
        if ($recipient->routes['mail'] !== $newEmail || $notice->confirmationUrl === null) {
            return false;
        }

        $confirmationUrl = $notice->confirmationUrl;

        return true;
    });

    $response = $this->get($confirmationUrl)->assertRedirect(route('profile.edit'));

    $updated = $admin->fresh();
    expect($updated->email)->toBe($newEmail)
        ->and($updated->hasVerifiedEmail())->toBeTrue()
        ->and($updated->pending_admin_email_change)->toBeNull()
        ->and($updated->remember_token)->not->toBe($admin->remember_token);
    $response->assertSessionHas(PrivilegedCredentialSessions::SESSION_KEY, $updated->credential_session_version);
    $this->get($confirmationUrl)->assertForbidden();

    $audit = AuditLog::where('event', 'super_admin.email_changed')->sole();
    expect($audit->user_id)->toBe($admin->id)
        ->and($audit->old_values['email'])->toBe($oldEmail)
        ->and($audit->new_values['email'])->toBe($newEmail);
});

test('super admin name changes are audited without asking for a password', function () {
    $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
    $this->actingAs($admin)->patch(route('profile.update'), ['name' => 'Updated Name', 'email' => $admin->email])
        ->assertRedirect(route('profile.edit'))->assertSessionHasNoErrors();

    $audit = AuditLog::where('event', 'super_admin.profile_updated')->sole();
    expect($audit->old_values)->toBe(['name' => $admin->name])
        ->and($audit->new_values)->toBe(['name' => 'Updated Name']);
});

test('super admin password changes preserve the current session and revoke older sessions and recovery credentials', function () {
    $admin = User::factory()->withTwoFactor()->create(['role' => 'super_admin', 'status' => 'active']);
    $resetToken = Password::broker()->createToken($admin);
    $admin->forceFill(['pending_admin_email_change' => ['email' => 'pending@example.test', 'nonce_hash' => 'pending']])->save();

    $response = $this->actingAs($admin)->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $updated = $admin->fresh();
    expect(Hash::check('new-password', $updated->password))->toBeTrue()
        ->and($updated->remember_token)->not->toBe($admin->remember_token)
        ->and($updated->pending_admin_email_change)->toBeNull()
        ->and(Password::broker()->tokenExists($updated, $resetToken))->toBeFalse();
    $response->assertSessionHas(PrivilegedCredentialSessions::SESSION_KEY, $updated->credential_session_version);
    $this->get(route('profile.edit'))->assertOk();

    $audit = AuditLog::where('event', 'super_admin.password_changed')->sole();
    expect($audit->old_values)->toBeNull()->and($audit->new_values)->toBeNull();

    $this->withSession([PrivilegedCredentialSessions::SESSION_KEY => null])
        ->getJson(route('profile.edit'))->assertUnauthorized();
});

test('super admin password recovery revokes old sessions and a fresh sign-in establishes the new session version', function () {
    $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
    $token = Password::broker()->createToken($admin);
    $this->post(route('password.update'), [
        'token' => $token,
        'email' => $admin->email,
        'password' => 'replacement-password',
        'password_confirmation' => 'replacement-password',
    ])->assertRedirect(route('login'))->assertSessionHasNoErrors();

    $updated = $admin->fresh();
    expect($updated->credential_session_version)->not->toBeNull();
    $this->assertDatabaseHas('audit_logs', [
        'event' => 'super_admin.password_reset',
        'auditable_id' => $admin->id,
    ]);

    $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'replacement-password'])
        ->assertRedirect()
        ->assertSessionHas(PrivilegedCredentialSessions::SESSION_KEY, $updated->credential_session_version);
    $this->get(route('profile.edit'))->assertOk();
});
