<?php

use App\Http\Controllers\Auth\{
    AuthenticatedSessionController,
    ConfirmablePasswordController,
    EmailVerificationNotificationController,
    EmailVerificationPromptController,
    ForcedPasswordChangeController,
    NewPasswordController,
    PasswordController,
    PasswordResetLinkController,
    RegisteredUserController,
    TwoFactorController,
    VerifyEmailController          // ← this one controller handles both link & OTP
};
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Guest Routes (unauthenticated)
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function () {
    // Offline identity-verified recovery (public initiate + redeem; non-enumerating)
    Route::post('password/offline-recovery', [OfflinePasswordRecoveryController::class, 'initiate'])
        ->middleware('throttle:6,1')
        ->name('password.offline.initiate');
    Route::get('password/offline-recovery/redeem', [OfflinePasswordRecoveryController::class, 'redeemForm'])
        ->name('password.offline.redeem.form');
    Route::post('password/offline-recovery/redeem', [OfflinePasswordRecoveryController::class, 'redeem'])
        ->middleware('throttle:6,1')
        ->name('password.offline.redeem');


    // Register
    Route::get('register', [RegisteredUserController::class, 'create'])
        ->name('register');
    Route::post('register', [RegisteredUserController::class, 'store']);

    // Login
    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');
    Route::post('login', [AuthenticatedSessionController::class, 'store']);

    // Forgot Password – Request OTP (email / SMS)
    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');
    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email'); // kept name for Laravel Fortify compatibility

    // Reset Password – Enter OTP + new password
    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');
    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});
Route::middleware('auth')->group(function () {
});
/*
|--------------------------------------------------------------------------
| Authenticated Routes
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function () {

    // ── Email Verification (OTP version) ─────────────────────────────────
    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');                    // /verify-email → VerifyEmail.vue

    // Resend OTP
    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    // Submit OTP (new route – this was missing!)
    Route::post('verify-email', [VerifyEmailController::class, '__invoke'])
        ->middleware('throttle:10,1')
        ->name('verification.verify');                    // POST /verify-email → OTP submit

    // Old signed URL fallback (still supported by Laravel)
    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify.link');

    // ── Password Confirmation (for sensitive actions) ─────────────────────
    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');
    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    // ── Change Password (from profile/settings) ───────────────────────────
    Route::put('password', [PasswordController::class, 'update'])
        ->name('password.update');

    // Restricted forced password change (no role/school required)
    Route::get('password/force', [ForcedPasswordChangeController::class, 'edit'])
        ->name('password.force.edit');
    Route::put('password/force', [ForcedPasswordChangeController::class, 'update'])
        ->name('password.force.update');
    Route::post('password/force/otp/send', [ForcedPasswordChangeController::class, 'sendEmailOtp'])
        ->middleware('throttle:6,1')
        ->name('password.force.otp.send');
    Route::post('password/force/otp/verify', [ForcedPasswordChangeController::class, 'verifyEmailOtp'])
        ->middleware('throttle:10,1')
        ->name('password.force.otp.verify');

    // MFA challenge requires an authenticated session (including force-password state).
    Route::get('/2fa/challenge', [TwoFactorController::class, 'challenge'])->name('2fa.challenge');
    Route::post('/2fa/verify', [TwoFactorController::class, 'verify'])->middleware('throttle:10,1')->name('2fa.verify');


    // ── Logout ────────────────────────────────────────────────────────────────
    
    Route::get('password/offline-recovery/requests', [OfflinePasswordRecoveryController::class, 'index'])
        ->name('password.offline.index');
    Route::post('password/offline-recovery/{passwordRecoveryRequest}/approve', [OfflinePasswordRecoveryController::class, 'approve'])
        ->name('password.offline.approve');
    Route::post('password/offline-recovery/{passwordRecoveryRequest}/reject', [OfflinePasswordRecoveryController::class, 'reject'])
        ->name('password.offline.reject');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');                     // POST is safer & matches Inertia default

    // Two-Factor Authentication Challenge
    Route::get('/2fa/enable', [TwoFactorController::class, 'enable'])->name('2fa.enable');
    Route::post('/2fa/confirm', [TwoFactorController::class, 'confirm'])->name('2fa.confirm');
    Route::post('/2fa/disable', [TwoFactorController::class, 'disable'])->name('2fa.disable');
});


