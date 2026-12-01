<?php

use App\Http\Controllers\Academic\AssessmentTemplateController;
use App\Http\Controllers\Academic\ClassSectionController;
use App\Http\Controllers\ClassLevelController;
use App\Http\Controllers\GradeController;
use App\Http\Controllers\Settings\Academic\AcademicSessionController;
use App\Http\Controllers\Settings\Academic\AcademicSessionSettingsController;
use App\Http\Controllers\Settings\Academic\AttendanceRulesController;
use App\Http\Controllers\Settings\Academic\GradingScalesController;
use App\Http\Controllers\Settings\Academic\SessionActivationController;
use App\Http\Controllers\Settings\Academic\SubjectController;
use App\Http\Controllers\Settings\Academic\TermClosureController;
use App\Http\Controllers\Settings\Academic\TermController;
use App\Http\Controllers\Settings\Advanced\BackupRestoreController;
use App\Http\Controllers\Settings\Advanced\IpBanController;
use App\Http\Controllers\Settings\Advanced\MaintenanceSettingsController;
use App\Http\Controllers\Settings\Advanced\StorageSettingsController;
use App\Http\Controllers\Settings\Storage\StorageProviderController;
use App\Http\Controllers\Settings\Communication\EmailSettingsController;
use App\Http\Controllers\Settings\Communication\EmailTemplatesController;
use App\Http\Controllers\Settings\Communication\OtpSettingsController;
use App\Http\Controllers\Settings\Communication\SmsGatewaysController;
use App\Http\Controllers\Settings\Financial\BankAccountsController;
use App\Http\Controllers\Settings\Financial\FeesSettingsController;
use App\Http\Controllers\Settings\Financial\PaymentGatewaysController;
use App\Http\Controllers\Settings\Financial\TaxRatesController;
use App\Http\Controllers\Settings\General\ApiKeysController;
use App\Http\Controllers\Settings\General\ConnectedAppsController;
use App\Http\Controllers\Settings\General\NotificationsSettingsController;
use App\Http\Controllers\Settings\General\SecuritySettingsController;
use App\Http\Controllers\Settings\SchoolSectionController;
use App\Http\Controllers\Settings\System\CustomFieldsController;
use App\Http\Controllers\Settings\System\GdprSettingsController;
use App\Http\Controllers\Settings\System\InvoiceSettingsController;
use App\Http\Controllers\Settings\System\PrinterSettingsController;
use App\Http\Controllers\Settings\System\UserManagementController;
use App\Http\Controllers\Settings\Website\CompanySettingsController;
use App\Http\Controllers\Settings\Website\PrefixesSettingsController;
use App\Http\Controllers\Settings\Website\SocialAuthSettingsController;
use App\Http\Controllers\Settings\Website\ThemesSettingsController;
use App\Http\Controllers\Settings\Website\WebTranslationsController;
use App\Http\Controllers\Settings\School\RolesController;
use Illuminate\Support\Facades\Route;

// ===================================================================
// Admin → Roles & Permissions (Permission Phase 5)
// ===================================================================
Route::prefix('admin')->middleware(['auth'])->group(function () {
    Route::get('roles', [RolesController::class, 'index'])->name('admin.roles.index');
    Route::post('roles', [RolesController::class, 'store'])->name('admin.roles.store');
    Route::put('roles/{role}', [RolesController::class, 'update'])->name('admin.roles.update');
    Route::patch('roles/{role}/status', [RolesController::class, 'updateStatus'])->name('admin.roles.status');
    Route::post('roles/status/bulk', [RolesController::class, 'bulkUpdateStatus'])->name('admin.roles.status.bulk');
    Route::delete('roles/{role}', [RolesController::class, 'destroy'])->name('admin.roles.destroy');
    Route::delete('roles', [RolesController::class, 'destroy'])->name('admin.roles.destroy.bulk');

    Route::get('roles/{role}/permissions', [RolesController::class, 'permissions'])
        ->name('admin.roles.permissions.show');
    Route::put('roles/{role}/permissions', [RolesController::class, 'syncPermissions'])
        ->name('admin.roles.permissions.update');
});

// ===================================================================
// Settings → Website & Branding
// ===================================================================
Route::prefix('settings/website')->name('settings.website.')->middleware(['auth'])->group(function () {
    Route::get('company', [CompanySettingsController::class, 'index'])->name('company');
    Route::post('company', [CompanySettingsController::class, 'store'])->name('company.store');

    // Localization routes removed in School Management Phase 2 — operational
    // preferences live on the School Profile workspace (schools.edit / operational-settings).

    Route::get('themes', [ThemesSettingsController::class, 'index'])->name('themes');
    Route::post('themes', [ThemesSettingsController::class, 'store'])->name('themes.store');

    Route::get('prefixes', [PrefixesSettingsController::class, 'index'])->name('prefixes');
    Route::post('prefixes', [PrefixesSettingsController::class, 'store'])->name('prefixes.store');

    Route::get('social', [SocialAuthSettingsController::class, 'index'])->name('social');
    Route::post('social', [SocialAuthSettingsController::class, 'store'])->name('social.store');

    Route::get('language', [WebTranslationsController::class, 'index'])->name('language');
    Route::post('language', [WebTranslationsController::class, 'store'])->name('language.store');
});

// ===================================================================
// Settings → General
// ===================================================================
Route::prefix('settings/general')->name('settings.general.')->middleware(['auth'])->group(function () {
    Route::get('profile', function (string $school) {
        $school = GetSchoolModel()?->id ?? $school;

        if (!$school) {
            abort(404);
        }
        redirect()->route('schools.edit', ['school' => $school]);
    })->name('profile');

    Route::get('security', [SecuritySettingsController::class, 'index'])->name('security');
    Route::post('security', [SecuritySettingsController::class, 'store'])->name('security.store');

    Route::get('notifications', [NotificationsSettingsController::class, 'index'])->name('notifications');
    Route::post('notifications', [NotificationsSettingsController::class, 'store'])->name('notifications.store');

    Route::get('connected-apps', [ConnectedAppsController::class, 'index'])->name('connected_apps');
    Route::post('connected-apps', [ConnectedAppsController::class, 'store'])->name('connected_apps.store');

    Route::get('api-keys', [ApiKeysController::class, 'index'])->name('api_keys');
    Route::post('api-keys', [ApiKeysController::class, 'store'])->name('api_keys.store');
    Route::post('api-keys/revoke', [ApiKeysController::class, 'destroy'])->name('api_keys.destroy');
});

// ===================================================================
// Settings → Financial
// ===================================================================
Route::prefix('settings/financial')->name('settings.financial.')->middleware(['auth'])->group(function () {
    Route::get('gateways', [PaymentGatewaysController::class, 'index'])->name('gateways');
    Route::post('gateways', [PaymentGatewaysController::class, 'store'])->name('gateways.store');

    Route::get('taxes', [TaxRatesController::class, 'index'])->name('taxes');
    Route::post('taxes', [TaxRatesController::class, 'store'])->name('taxes.store');
    Route::put('taxes/{id}', [TaxRatesController::class, 'update'])->name('taxes.update');
    Route::post('taxes/delete', [TaxRatesController::class, 'destroy'])->name('taxes.destroy');

    Route::get('banks', [BankAccountsController::class, 'index'])->name('banks');
    Route::post('banks', [BankAccountsController::class, 'store'])->name('banks.store');
    Route::put('banks/{id}', [BankAccountsController::class, 'update'])->name('banks.update');
    Route::post('banks/delete', [BankAccountsController::class, 'destroy'])->name('banks.destroy');

    Route::get('fees', [FeesSettingsController::class, 'index'])->name('fees');
    Route::post('fees', [FeesSettingsController::class, 'store'])->name('fees.store');
});

// ===================================================================
// Settings → Academic
// ===================================================================
Route::prefix('settings/academic')->name('settings.academic.')->middleware(['auth'])->group(function () {
    Route::get('/session/rules', [AcademicSessionSettingsController::class, 'index'])->name('session.rules');
    Route::post('/session/rules', [AcademicSessionSettingsController::class, 'store'])->name('session.rules');

    Route::prefix('academic-sessions')->name('academic-sessions.')->group(function () {
        Route::get('/', [AcademicSessionController::class, 'index'])->name('index');
        Route::post('/', [AcademicSessionController::class, 'store'])->name('store');
        Route::get('/{academicSession}', [AcademicSessionController::class, 'show'])->name('show');
        Route::post('/{academicSession}', [AcademicSessionController::class, 'update'])->name('update');
        Route::delete('/', [AcademicSessionController::class, 'destroy'])->name('destroy');

        Route::patch('/{academicSession}/plan', [SessionActivationController::class, 'plan'])->name('plan');
        Route::patch('/{academicSession}/activate', [SessionActivationController::class, 'activate'])->name('activate');
        Route::patch('/{academicSession}/pause', [SessionActivationController::class, 'pause'])->name('pause');
        Route::patch('/{academicSession}/resume', [SessionActivationController::class, 'resume'])->name('resume');
        Route::patch('/{academicSession}/close', [SessionActivationController::class, 'close'])->name('close');
        Route::patch('/{academicSession}/reopen', [SessionActivationController::class, 'reopen'])->name('reopen');
    });

    Route::prefix('terms')->name('terms.')->group(function () {
        Route::get('/', [TermController::class, 'index'])->name('index');
        Route::post('/', [TermController::class, 'store'])->name('store');
        Route::get('/{term}', [TermController::class, 'show'])->name('show');
        Route::patch('/{term}', [TermController::class, 'update'])->name('update');
        Route::delete('/', [TermController::class, 'destroy'])->name('destroy');
        Route::patch('/{term}/active', [TermController::class, 'setActive'])->name('set-active');
        Route::post('/{id}/restore', [TermController::class, 'restore'])->name('restore');
        Route::patch('/{term}/close', [TermClosureController::class, 'close'])->name('close');
    });

    Route::get('attendance', [AttendanceRulesController::class, 'index'])->name('attendance');
    Route::post('attendance', [AttendanceRulesController::class, 'store'])->name('attendance.store');

    Route::resource('subjects', SubjectController::class);
    Route::post('subjects/delete', [SubjectController::class, 'destroy'])->name('subjects.destroy');
    Route::post('subjects/restore/{id}', [SubjectController::class, 'restore'])->name('subjects.restore');

    Route::resource('grades', GradeController::class)->names('grades');
    Route::post('grades/destroy', [GradeController::class, 'destroy'])->name('grades.destroy.bulk');
    Route::post('grades/{id}/restore', [GradeController::class, 'restore'])->name('grades.restore')->whereNumber('id');

    Route::get('class-levels', [ClassLevelController::class, 'globalIndex'])->name('class-levels.index');

    Route::prefix('class-sections')->name('class-sections.')->group(function () {
        Route::get('presets', [ClassSectionController::class, 'presets'])->name('presets');
        Route::get('options', [ClassSectionController::class, 'options'])->name('options');
        Route::post('restore', [ClassSectionController::class, 'restore'])->name('restore');
        Route::delete('force', [ClassSectionController::class, 'forceDestroy'])->name('force-delete');
        Route::post('toggle', [ClassSectionController::class, 'bulkToggle'])->name('bulk-toggle');
        Route::post('reorder', [ClassSectionController::class, 'reorder'])->name('reorder');
        Route::post('bulk-generate', [ClassSectionController::class, 'bulkGenerate'])->name('bulk-generate');
        Route::get('/', [ClassSectionController::class, 'index'])->name('index');
        Route::post('/', [ClassSectionController::class, 'store'])->name('store');
        Route::delete('/', [ClassSectionController::class, 'destroy'])->name('destroy');
        Route::match(['put', 'patch'], '{classSection}', [ClassSectionController::class, 'update'])->name('update');
        Route::patch('{classSection}/teacher', [ClassSectionController::class, 'assignFormTeacher'])->name('assign-teacher');
        Route::post('{classSection}/subjects', [ClassSectionController::class, 'assignSubject'])->name('subjects.assign');
        Route::patch('{classSection}/subjects/{assignment}', [ClassSectionController::class, 'updateSubjectRole'])->name('subjects.update-role');
        Route::delete('{classSection}/subjects/{assignment}', [ClassSectionController::class, 'removeSubject'])->name('subjects.remove');
    });

    Route::prefix('settings/academic/assessment-templates')
        ->name('assessment-templates.')
        ->group(function () {
            Route::get('/', [AssessmentTemplateController::class, 'index'])->name('index');
            Route::post('/', [AssessmentTemplateController::class, 'store'])->name('store');
            Route::get('/{assessmentTemplate}', [AssessmentTemplateController::class, 'show'])->name('show');
            Route::patch('/{assessmentTemplate}', [AssessmentTemplateController::class, 'update'])->name('update');
            Route::delete('/', [AssessmentTemplateController::class, 'destroy'])->name('destroy');
        });
});

// ===================================================================
// Settings → App & Customization
// ===================================================================
Route::prefix('settings/system')->name('settings.system.')->middleware(['auth'])->group(function () {
    Route::get('invoice', [InvoiceSettingsController::class, 'index'])->name('invoice');
    Route::post('invoice', [InvoiceSettingsController::class, 'store'])->name('invoice.store');

    Route::get('gdpr', [GdprSettingsController::class, 'index'])->name('gdpr');
    Route::post('gdpr', [GdprSettingsController::class, 'store'])->name('gdpr.store');

    Route::prefix('custom-fields')->name('custom-fields.')->group(function () {
        Route::resource('/', CustomFieldsController::class)->parameters(['' => 'customField']);
        Route::delete('/', [CustomFieldsController::class, 'destroy'])->name('destroy');
        Route::patch('order', [CustomFieldsController::class, 'reorder'])->name('reorder');
        Route::post('restore', [CustomFieldsController::class, 'restore'])->name('restore');
        Route::delete('force', [CustomFieldsController::class, 'forceDestroy'])->name('force-destroy');
        Route::get('export', [CustomFieldsController::class, 'exportSchema'])->name('export-schema');
    });

    Route::get('printer', [PrinterSettingsController::class, 'index'])->name('printer');
    Route::post('printer', [PrinterSettingsController::class, 'store'])->name('printer.store');

    Route::get('user-management', [UserManagementController::class, 'index'])->name('user-management');
    Route::post('user-management', [UserManagementController::class, 'store'])->name('user-management.store');

    Route::prefix('sections')->name('sections.')->group(function () {
        Route::get('templates', [SchoolSectionController::class, 'templates'])->name('templates');
        Route::get('options', [SchoolSectionController::class, 'options'])->name('options');
        Route::post('restore', [SchoolSectionController::class, 'restore'])->name('restore');
        Route::delete('force', [SchoolSectionController::class, 'forceDestroy'])->name('force-delete');
        Route::post('toggle', [SchoolSectionController::class, 'bulkToggle'])->name('bulk-toggle');
        Route::get('/', [SchoolSectionController::class, 'index'])->name('index');
        Route::post('/', [SchoolSectionController::class, 'store'])->name('store');
        Route::delete('/', [SchoolSectionController::class, 'destroy'])->name('destroy');
        Route::match(['put', 'patch'], '{schoolSection}', [SchoolSectionController::class, 'update'])->name('update');
    });
});

// ===================================================================
// Settings → Communication
// ===================================================================
Route::prefix('settings/communication')->name('settings.communication.')->middleware(['auth'])->group(function () {
    Route::get('email', [EmailSettingsController::class, 'index'])->name('email');
    Route::post('email', [EmailSettingsController::class, 'store'])->name('email.store');
    Route::get('email-templates', [EmailTemplatesController::class, 'index'])->name('email_templates');
    Route::post('email-templates', [EmailTemplatesController::class, 'store'])->name('email_templates.store');
    Route::get('sms', [SmsGatewaysController::class, 'index'])->name('sms');
    Route::post('sms', [SmsGatewaysController::class, 'store'])->name('sms.store');
    Route::get('otp', [OtpSettingsController::class, 'index'])->name('otp');
    Route::post('otp', [OtpSettingsController::class, 'store'])->name('otp.store');
});

// ===================================================================
// Settings → Advanced
// ===================================================================
Route::prefix('settings/advanced')->name('settings.advanced.')->middleware(['auth'])->group(function () {
    Route::get('storage', [StorageSettingsController::class, 'index'])->name('storage');
    Route::post('storage', [StorageSettingsController::class, 'store'])->name('storage.store');
    Route::get('maintenance', [MaintenanceSettingsController::class, 'index'])->name('maintenance');
    Route::post('maintenance', [MaintenanceSettingsController::class, 'store'])->name('maintenance.store');
    Route::get('backup', [BackupRestoreController::class, 'index'])->name('backup');
    Route::post('backup', [BackupRestoreController::class, 'store'])->name('backup.store');
    Route::get('ip-ban', [IpBanController::class, 'index'])->name('ip_ban');
    Route::post('ip-ban', [IpBanController::class, 'store'])->name('ip_ban.store');
});

// File Manager Phase 1 — Storage provider registry (additive; legacy advanced.storage preserved)
Route::prefix('settings/storage-providers')->name('settings.storage-providers.')->middleware(['auth'])->group(function () {
    Route::get('/', [StorageProviderController::class, 'index'])->name('index');
    Route::post('/', [StorageProviderController::class, 'store'])->name('store');
    Route::post('test-connection', [StorageProviderController::class, 'testConnection'])->name('test-connection');
    Route::get('{id}/dependencies', [StorageProviderController::class, 'dependencies'])->name('dependencies');
    Route::get('{id}', [StorageProviderController::class, 'show'])->name('show');
    Route::patch('{id}', [StorageProviderController::class, 'update'])->name('update');
    Route::delete('{id}', [StorageProviderController::class, 'destroy'])->name('destroy');
});

// Dynamic Enum Phase 4 administration routes
require __DIR__ . '/dynamic_enums.php';
