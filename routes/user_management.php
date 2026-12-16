<?php


use App\Http\Controllers\GuardianController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\Student\StudentController;
use App\Http\Controllers\UserManagement\ProfileController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes – User Management & Profiles
|--------------------------------------------------------------------------
|
| All routes in this group are protected by:
| - 'auth' middleware (logged-in users only)
| - 'verified' middleware (email verification if enabled)
| - School scoping via GetSchoolModel() (in controllers/services)
| - Laravel Policies (automatic via $this->authorize() in controllers)
|
| Structure:
| 1. Profile Management (self + admin override) – central personal data
| 2. Role-specific CRUD (students, staff, guardians) – role creation flows
| 3. Central User Management (admin-only) – legacy/bulk user actions
|
*/

// TODO: revisit the verified middleware if email verification is not enforced globally
Route::middleware(['auth', 'verified'])->group(function () {

    // =====================================================================
    // 1. PROFILE MANAGEMENT (Self + Admin Override)
    // =====================================================================
    Route::get('/profile', [ProfileController::class, 'edit'])
        ->name('profile.edit');

    Route::put('/profile', [ProfileController::class, 'update'])
        ->name('profile.update');

    Route::post('/profile/avatar', [ProfileController::class, 'uploadAvatar'])
        ->name('profile.avatar');

    Route::middleware('permission:profile.create,')->group(function () {
        Route::get('/profiles/create', [ProfileController::class, 'create'])
            ->name('profiles.create');
        Route::post('/profiles', [ProfileController::class, 'store'])
            ->name('profiles.store');
    });

    Route::middleware('permission:profile.view-any,')->group(function () {
        Route::get('/profiles', [ProfileController::class, 'index'])
            ->name('profiles.index');
        Route::get('/profiles/{profile}', [ProfileController::class, 'show'])
            ->name('profiles.show');
        Route::get('/profiles/{profile}/edit', [ProfileController::class, 'edit'])
            ->name('profiles.edit');
        Route::put('/profiles/{profile}', [ProfileController::class, 'update'])
            ->name('profiles.update');
        Route::post('/profiles/{profile}/avatar', [ProfileController::class, 'uploadAvatar'])
            ->name('profiles.avatar');
        // Permission-only gate (null team). Do NOT pass App\Models\Profile as the can:
        // second argument — Laratrust treats that value as a team id and findOrFail()s it → HTTP 404.
        // Instance authorization remains Gate::authorize('createLogin', $profile) in the controller.
        Route::post('/profiles/{profile}/create-login', [ProfileController::class, 'createLogin'])
            ->name('profiles.create-login')
            ->middleware('permission:profile.create-login,');
        Route::post('/profiles/{profile}/reset-password', [ProfileController::class, 'resetPassword'])
            ->name('profiles.reset-password')
            ->middleware('can:profile.reset-password,App\Models\Profile');
        Route::post('/profiles/toggle-status', [ProfileController::class, 'toggleStatus'])
            ->name('profiles.toggle-status')
            ->middleware('can:profile.toggle-status,App\Models\Profile');
        Route::delete('/profiles', [ProfileController::class, 'destroy'])
            ->name('profiles.destroy');
        Route::post('/profiles/restore', [ProfileController::class, 'restore'])
            ->name('profiles.restore');
        Route::delete('/profiles/force-delete', [ProfileController::class, 'forceDelete'])
            ->name('profiles.force-delete')
            ->middleware('can:profile.force-delete,App\Models\Profile');
        Route::post('/profiles/{profile}/merge', [ProfileController::class, 'merge'])
            ->name('profiles.merge')
            ->middleware('can:profile.merge,App\Models\Profile');
    });

    // =====================================================================
    // 2. ROLE-SPECIFIC CRUD (Students, Staff, Guardians)
    // =====================================================================
    Route::prefix('students')->name('students.')->middleware('can:viewAny,App\Models\Student\Student')->group(function () {
        Route::get('/', [StudentController::class, 'index'])->name('index');
        Route::get('/create', [StudentController::class, 'create'])->name('create');
        Route::post('/', [StudentController::class, 'store'])->name('store');
        Route::get('/{student}', [StudentController::class, 'show'])->name('show');
        Route::get('/{student}/edit', [StudentController::class, 'edit'])->name('edit');
        Route::put('/{student}', [StudentController::class, 'update'])->name('update');
        Route::delete('/{student}', [StudentController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('staff')->name('staff.')->middleware('can:viewAny,App\Models\Staff')->group(function () {
        Route::get('/', [StaffController::class, 'index'])->name('index');
        Route::get('/create', [StaffController::class, 'create'])->name('create');
        Route::post('/', [StaffController::class, 'store'])->name('store');
        Route::get('/{staff}', [StaffController::class, 'show'])->name('show');
        Route::get('/{staff}/edit', [StaffController::class, 'edit'])->name('edit');
        Route::put('/{staff}', [StaffController::class, 'update'])->name('update');
        Route::delete('/{staff}', [StaffController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('guardians')->name('guardians.')->middleware('can:viewAny,App\Models\Guardian')->group(function () {
        Route::get('/', [GuardianController::class, 'index'])->name('index');
        Route::get('/create', [GuardianController::class, 'create'])->name('create');
        Route::post('/', [GuardianController::class, 'store'])->name('store');
        Route::get('/{guardian}', [GuardianController::class, 'show'])->name('show');
        Route::get('/{guardian}/edit', [GuardianController::class, 'edit'])->name('edit');
        Route::put('/{guardian}', [GuardianController::class, 'update'])->name('update');
        Route::delete('/{guardian}', [GuardianController::class, 'destroy'])->name('destroy');
    });
});
