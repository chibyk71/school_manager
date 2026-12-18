<?php

use App\Http\Controllers\Auth\{
    AccountActivationController,
    AuthenticatedSessionController,
    ConfirmablePasswordController,
    EmailVerificationNotificationController,
    EmailVerificationPromptController,
    ForcedPasswordChangeController,
    NewPasswordController,
    OfflinePasswordRecoveryController,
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

    // Password Reset (request + reset)
    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');
    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');
    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');

    // Provisional account activation (purpose-bound single-use credential)
    // Static "resend" routes must be registered before the {token} parameter route.
    Route::get('activate-account/resend', [AccountActivationController::class, 'resendForm'])
        ->name('account.activate.resend.form');
    Route::post('activate-account/resend', [AccountActivationController::class, 'resend'])
        ->middleware('throttle:30,1')
        ->name('account.activate.resend');
    Route::get('activate-account/{token}', [AccountActivationController::class, 'create'])
        ->name('account.activate');
    Route::post('activate-account', [AccountActivationController::class, 'store'])
        ->middleware('throttle:8,30')
        ->name('account.activate.store');
});

/*
|--------------------------------------------------------------------------
| Authenticated Routes
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function () {
    // Email Verification (OTP version)
    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    // Resend OTP
    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    // Submit OTP
    Route::post('verify-email', [VerifyEmailController::class, '__invoke'])
        ->middleware('throttle:10,1')
        ->name('verification.verify');

    // Old signed URL fallback
    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify.link');

    // Password Confirmation
    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');
    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    // Change Password
    Route::put('password', [PasswordController::class, 'update'])
        ->name('password.update');

    // Restricted forced password change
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

    Route::get('password/offline-recovery/requests', [OfflinePasswordRecoveryController::class, 'index'])
        ->name('password.offline.index');
    Route::post('password/offline-recovery/{passwordRecoveryRequest}/approve', [OfflinePasswordRecoveryController::class, 'approve'])
        ->name('password.offline.approve');
    Route::post('password/offline-recovery/{passwordRecoveryRequest}/reject', [OfflinePasswordRecoveryController::class, 'reject'])
        ->name('password.offline.reject');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    // Two-Factor Authentication enrollment/management
    Route::get('/2fa/enable', [TwoFactorController::class, 'enable'])->name('2fa.enable');
    Route::post('/2fa/confirm', [TwoFactorController::class, 'confirm'])->name('2fa.confirm');
    Route::post('/2fa/disable', [TwoFactorController::class, 'disable'])->name('2fa.disable');
});
