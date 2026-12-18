<?php

use App\Http\Controllers\Academic\ExamController;
use App\Http\Controllers\Academic\ExamResultsController;
use App\Http\Controllers\Academic\ReportCardController;
use App\Http\Controllers\Academic\ScoreEntryController;
use App\Http\Controllers\AdmissionController;
use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\AssignmentSubmissionController;
use App\Http\Controllers\AttendanceLedgerController;
use App\Http\Controllers\AttendanceSessionController;
use App\Http\Controllers\BookListController;
use App\Http\Controllers\BookOrderController;
use App\Http\Controllers\ClassLevelController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DynamicEnumController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventTypeController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\Finance\ExpenseController;
use App\Http\Controllers\Finance\FeeConcessionController;
use App\Http\Controllers\Finance\FeeController;
use App\Http\Controllers\Finance\FeeInstallmentController;
use App\Http\Controllers\Finance\FeeInstallmentDetailController;
use App\Http\Controllers\Finance\FeeTypeController;
use App\Http\Controllers\Finance\FinancialReportController;
use App\Http\Controllers\Finance\PaymentController;
use App\Http\Controllers\Finance\TransactionController;
use App\Http\Controllers\GuardianController;
use App\Http\Controllers\HostelAssignmentController;
use App\Http\Controllers\HostelController;
use App\Http\Controllers\HostelRoomController;
use App\Http\Controllers\LeaveAllocationController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\LeaveTypeController;
use App\Http\Controllers\LessonPlanController;
use App\Http\Controllers\LessonPlanDetailController;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\NotificationLogController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\RouteController;
use App\Http\Controllers\SalaryAddonController;
use App\Http\Controllers\SalaryController;
use App\Http\Controllers\SalaryStructureController;
use App\Http\Controllers\SchoolController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\SyllabusController;
use App\Http\Controllers\SyllabusDetailController;
use App\Http\Controllers\TimeTableController;
use App\Http\Controllers\TimeTableDetailController;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\VehicleDocumentController;
use App\Http\Controllers\VehicleExpenseController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/dashboard', [DashboardController::class, 'index'])->middleware(['auth'])->name('dashboard');

// Phase 5 consumer options by definition key (scalar values, school-scoped via GetSchoolModel).
// Admin catalogue/CRUD lives under settings.system.dynamic-enums.* (routes/dynamic_enums.php).
Route::get('/dynamic-enums/{key}/options', [DynamicEnumController::class, 'options'])
    ->where('key', '[a-z0-9_.\-]+')
    ->middleware('auth')
    ->name('dynamic-enums.options');

Route::middleware('auth')->group(function () {

    // Academics
    Route::resource('schools', SchoolController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update']);
    Route::delete('/schools', [SchoolController::class, 'destroy'])->name('schools.destroy');
    Route::post('schools/force-delete', [SchoolController::class, 'forceDelete'])
        ->name('schools.force-delete');
    Route::post('schools/restore', [SchoolController::class, 'restore'])
        ->name('schools.restore');
    Route::post('schools/bulk-toggle', [SchoolController::class, 'bulkToggleStatus'])
        ->name('schools.bulk-toggle');
    Route::post('schools/{school}/mark-ready', [SchoolController::class, 'markReady'])->name('schools.mark-ready');
    Route::post('schools/{school}/activate', [SchoolController::class, 'activate'])->name('schools.activate');
    Route::post('schools/{school}/suspend', [SchoolController::class, 'suspend'])->name('schools.suspend');
    Route::post('schools/{school}/reactivate', [SchoolController::class, 'reactivate'])->name('schools.reactivate');
    Route::post('schools/{school}/archive', [SchoolController::class, 'archive'])->name('schools.archive');
    Route::post('schools/{school}/recover', [SchoolController::class, 'recover'])->name('schools.recover');
    Route::get('schools/{school}/readiness', [SchoolController::class, 'readiness'])->name('schools.readiness');
    Route::put('schools/{school}/operational-settings', [SchoolController::class, 'updateOperationalSettings'])
        ->name('schools.operational-settings.update');

    // Class levels nested under sections
    Route::prefix('sections/{section}/class-levels')
        ->name('class-levels.')
        ->group(function () {
            Route::get('presets', [ClassLevelController::class, 'presets'])->name('presets');
            Route::get('/', [ClassLevelController::class, 'index'])->name('index');
            Route::post('/', [ClassLevelController::class, 'store'])->name('store');
            Route::post('bulk-generate', [ClassLevelController::class, 'bulkGenerate'])->name('bulk-generate');
            Route::patch('reorder', [ClassLevelController::class, 'reorder'])->name('reorder');
            Route::delete('/', [ClassLevelController::class, 'destroy'])->name('destroy');
            Route::post('restore', [ClassLevelController::class, 'restore'])->name('restore');
            Route::delete('force', [ClassLevelController::class, 'forceDelete'])->name('force-delete');
            Route::patch('{classLevel}', [ClassLevelController::class, 'update'])->name('update');
        });
});

// Operational modules — require authentication (policies/gates still apply).
Route::middleware('auth')->group(function () {
    // ─── Exams ────────────────────────────────────────────────────────────────────
    Route::prefix('exams')
        ->name('exams.')
        ->group(function () {
            // Core CRUD
            Route::get('/', [ExamController::class, 'index'])->name('index');
            Route::post('/', [ExamController::class, 'store'])->name('store');
            Route::get('/{exam}', [ExamController::class, 'show'])->name('show');
            Route::patch('/{exam}', [ExamController::class, 'update'])->name('update');
            Route::delete('/', [ExamController::class, 'destroy'])->name('destroy');

            // Restore soft-deleted exam
            Route::post('/{exam}/restore', [ExamController::class, 'restore'])->name('restore')
                ->withTrashed();

            // Status lifecycle transition
            Route::patch('/{exam}/status', [ExamController::class, 'updateStatus'])->name('update-status');

            // Trigger result computation (dispatches a queued job)
            Route::post('/{exam}/compute', [ExamController::class, 'computeResults'])->name('compute-results');

            // ─── Score Entry ──────────────────────────────────────────────────────
            Route::prefix('/{exam}/scores')
                ->name('score-entry.')
                ->group(function () {
                    // Show score entry sheet for a section + subject
                    Route::get(
                        '/{sectionId}/{subjectId}',
                        [ScoreEntryController::class, 'show']
                    )->name('show');

                    // Bulk save scores (auto-save + full-save)
                    Route::post(
                        '/{sectionId}/{subjectId}',
                        [ScoreEntryController::class, 'store']
                    )->name('store');

                    // Mark a student absent for a subject
                    Route::post(
                        '/{sectionId}/{subjectId}/absent',
                        [ScoreEntryController::class, 'markAbsent']
                    )->name('absent');
                });

            // ─── Results ──────────────────────────────────────────────────────────
            Route::prefix('/{exam}/results')
                ->name('exam-results.')
                ->group(function () {
                    // Full class results table (optionally filtered by section)
                    Route::get('/', [ExamResultsController::class, 'index'])->name('index');

                    // Single student's full result detail (JSON, for report card data)
                    Route::get('/{studentId}', [ExamResultsController::class, 'show'])->name('show');

                    // Update teacher/principal remark
                    Route::patch(
                        '/{result}/remark',
                        [ExamResultsController::class, 'updateRemark']
                    )->name('update-remark');
                });

            // ─── Report Cards ─────────────────────────────────────────────────────
            Route::prefix('/{exam}/report-cards')
                ->name('report-cards.')
                ->group(function () {
                    // Individual student report card
                    Route::get(
                        '/{studentId}',
                        [ReportCardController::class, 'show']
                    )->name('show');

                    // Bulk print for a whole section
                    Route::get(
                        '/',
                        [ReportCardController::class, 'bulkPrint']
                    )->name('bulk-print');
                });
        });

    // guardian manage
    Route::resource('guardians', GuardianController::class);
    Route::resource('staff', StaffController::class);

    Route::resource('timetables', TimeTableController::class);
    Route::post('timetables/{timetable}/generate', [TimeTableController::class, 'generate'])
        ->name('timetables.generate');
    Route::post('timetables/{timetable}/activate', [TimeTableController::class, 'activate'])
        ->name('timetables.activate');
    Route::resource('timetable-details', TimeTableDetailController::class);
    Route::resource('assignments', AssignmentController::class);

    // Resource routes for assignment submissions
    Route::resource('assignment-submissions', AssignmentSubmissionController::class);
    Route::delete('assignment-submissions', [AssignmentSubmissionController::class, 'destroy'])->name('assignment-submissions.destroy');
    Route::post('assignment-submissions/restore', [AssignmentSubmissionController::class, 'restore'])->name('assignment-submissions.restore');
    // Resource routes for book lists
    Route::resource('book-lists', BookListController::class);
    Route::delete('book-lists', [BookListController::class, 'destroy'])->name('book-lists.bulk.destroy');
    Route::post('book-lists/restore', [BookListController::class, 'restore'])->name('book-lists.restore');
    // Resource routes for book orders
    Route::resource('book-orders', BookOrderController::class);
    Route::delete('book-orders', [BookOrderController::class, 'destroy'])->name('book-orders.destroy');
    Route::post('book-orders/restore', [BookOrderController::class, 'restore'])->name('book-orders.restore');
    // Resource routes for lesson plans
    Route::resource('lesson-plans', LessonPlanController::class);
    Route::delete('lesson-plans', [LessonPlanController::class, 'destroy'])->name('lesson-plans.destroy');
    Route::post('lesson-plans/restore', [LessonPlanController::class, 'restore'])->name('lesson-plans.restore');
    // Resource routes for lesson plan details
    Route::resource('lesson-plan-details', LessonPlanDetailController::class);
    Route::delete('lesson-plan-details', [LessonPlanDetailController::class, 'destroy'])->name('lesson-plan-details.destroy');
    Route::post('lesson-plan-details/restore', [LessonPlanDetailController::class, 'restore'])->name('lesson-plan-details.restore');
    Route::post('lesson-plan-details/{lessonPlanDetail}/submit-approval', [LessonPlanDetailController::class, 'submitApproval'])->name('lesson-plan-details.submit-approval');
    Route::post('lesson-plan-details/{lessonPlanDetail}/approve', [LessonPlanDetailController::class, 'approve'])->name('lesson-plan-details.approve');
    Route::post('lesson-plan-details/{lessonPlanDetail}/reject', [LessonPlanDetailController::class, 'reject'])->name('lesson-plan-details.reject');
    // Resource routes for syllabi
    Route::resource('syllabi', SyllabusController::class);
    Route::delete('syllabi', [SyllabusController::class, 'destroy'])->name('syllabi.destroy');
    Route::post('syllabi/restore', [SyllabusController::class, 'restore'])->name('syllabi.restore');
    Route::post('syllabi/{syllabus}/submit-approval', [SyllabusController::class, 'submitApproval'])->name('syllabi.submit-approval');
    Route::post('syllabi/{syllabus}/approve', [SyllabusController::class, 'approve'])->name('syllabi.approve');
    Route::post('syllabi/{syllabus}/reject', [SyllabusController::class, 'reject'])->name('syllabi.reject');
    // Resource routes for syllabus details
    Route::resource('syllabus-details', SyllabusDetailController::class);
    Route::delete('syllabus-details', [SyllabusDetailController::class, 'destroy'])->name('syllabus-details.destroy');
    Route::post('syllabus-details/restore', [SyllabusDetailController::class, 'restore'])->name('syllabus-details.restore');
    Route::post('syllabus-details/{syllabusDetail}/submit-approval', [SyllabusDetailController::class, 'submitApproval'])->name('syllabus-details.submit-approval');
    Route::post('syllabus-details/{syllabusDetail}/approve', [SyllabusDetailController::class, 'approve'])->name('syllabus-details.approve');
    Route::post('syllabus-details/{syllabusDetail}/reject', [SyllabusDetailController::class, 'reject'])->name('syllabus-details.reject');
    // Resource routes for attendance ledgers
    Route::resource('attendance-ledgers', AttendanceLedgerController::class);
    Route::delete('attendance-ledgers', [AttendanceLedgerController::class, 'destroy'])->name('attendance-ledgers.destroy');
    Route::post('attendance-ledgers/restore', [AttendanceLedgerController::class, 'restore'])->name('attendance-ledgers.restore');
    Route::post('attendance/bulk-mark', [AttendanceLedgerController::class, 'bulkMark'])->name('attendance.bulk-mark');
    // Resource routes for attendance sessions
    Route::resource('attendance-sessions', AttendanceSessionController::class);
    Route::delete('attendance-sessions', [AttendanceSessionController::class, 'destroy'])->name('attendance-sessions.destroy');
    Route::post('attendance-sessions/restore', [AttendanceSessionController::class, 'restore'])->name('attendance-sessions.restore');
    // Resource routes for admissions
    Route::resource('admissions', AdmissionController::class);
    require __DIR__.'/admission.php';
    Route::delete('admissions/bulk', [AdmissionController::class, 'destroy'])->name('admissions.bulk.destroy');
    Route::post('admissions/restore', [AdmissionController::class, 'restore'])->name('admissions.restore');

    Route::resource('leave-allocations', LeaveAllocationController::class);
    Route::resource('leave-requests', LeaveRequestController::class);
    Route::resource('leave-types', LeaveTypeController::class);
    Route::resource('payrolls', PayrollController::class);
    Route::resource('salaries', SalaryController::class);
    Route::resource('salary-structures', SalaryStructureController::class);
    Route::resource('salary-addons', SalaryAddonController::class);

    // finance management
    Route::group(['prefix' => 'finance'], function () {
        Route::resource('expenses', ExpenseController::class);

        Route::prefix('fees')->name('fees.')->middleware(['auth'])->group(function () {
            Route::resource('/', FeeController::class)->parameters(['' => 'fee']);
            Route::delete('/', [FeeController::class, 'destroy'])->name('destroy');
            Route::post('/{fee}/restore', [FeeController::class, 'restore'])->name('restore');
        });

        Route::prefix('fee-types')->name('fee-types.')->middleware(['auth'])->group(function () {
            Route::resource('/', FeeTypeController::class)->parameters(['' => 'feeType']);
            Route::delete('/', [FeeTypeController::class, 'destroy'])->name('destroy');
            Route::post('/{feeType}/restore', [FeeTypeController::class, 'restore'])->name('restore');
        });

        Route::prefix('transactions')->name('transactions.')->middleware(['auth'])->group(function () {
            Route::resource('/', TransactionController::class)->parameters(['' => 'transaction']);
            Route::delete('/', [TransactionController::class, 'destroy'])->name('destroy');
            Route::post('/{transaction}/restore', [TransactionController::class, 'restore'])->name('restore');
        });

        Route::prefix('fee-concessions')->name('fee-concessions.')->middleware(['auth'])->group(function () {
            Route::resource('/', FeeConcessionController::class)->parameters(['' => 'feeConcession']);
            Route::delete('/', [FeeConcessionController::class, 'destroy'])->name('destroy');
            Route::post('/{feeConcession}/restore', [FeeConcessionController::class, 'restore'])->name('restore');
        });

        Route::prefix('fee-installments')->name('fee-installments.')->middleware(['auth'])->group(function () {
            Route::resource('/', FeeInstallmentController::class)->parameters(['' => 'feeInstallment']);
            Route::delete('/', [FeeInstallmentController::class, 'destroy'])->name('destroy');
            Route::post('/{feeInstallment}/restore', [FeeInstallmentController::class, 'restore'])->name('restore');
        });

        Route::prefix('fee-installment-details')->name('fee-installment-details.')->middleware(['auth'])->group(function () {
            Route::resource('/', FeeInstallmentDetailController::class)->parameters(['' => 'feeInstallmentDetail']);
            Route::delete('/', [FeeInstallmentDetailController::class, 'destroy'])->name('destroy');
            Route::post('/{feeInstallmentDetail}/restore', [FeeInstallmentDetailController::class, 'restore'])->name('restore');
        });

        Route::prefix('payments')->name('payments.')->middleware(['auth'])->group(function () {
            Route::resource('/', PaymentController::class)->parameters(['' => 'payment']);
            Route::delete('/', [PaymentController::class, 'destroy'])->name('destroy');
            Route::post('/{payment}/restore', [PaymentController::class, 'restore'])->name('restore');
        });

        Route::prefix('reports')->name('finance-reports.')->middleware(['auth'])->group(function () {
            Route::get('/', [FinancialReportController::class, 'index'])->name('index');
            Route::get('/export', [FinancialReportController::class, 'export'])->name('export');
        });
    });

    Route::get('/events', [EventController::class, 'index'])->name('events.index');
    Route::post('/events', [EventController::class, 'store'])->name('events.store');
    Route::get('/events/{event}', [EventController::class, 'show'])->name('events.show');
    Route::put('/events/{event}', [EventController::class, 'update'])->name('events.update');
    Route::delete('/events', [EventController::class, 'destroy'])->name('events.destroy');
    Route::post('/events/restore', [EventController::class, 'restore'])->name('events.restore');

    Route::get('/event-types', [EventTypeController::class, 'index'])->name('event-types.index');
    Route::post('/event-types', [EventTypeController::class, 'store'])->name('event-types.store');
    Route::get('/event-types/{eventType}', [EventTypeController::class, 'show'])->name('event-types.show');
    Route::put('/event-types/{eventType}', [EventTypeController::class, 'update'])->name('event-types.update');
    Route::delete('/event-types', [EventTypeController::class, 'destroy'])->name('event-types.destroy');
    Route::post('/event-types/restore', [EventTypeController::class, 'restore'])->name('event-types.restore');

    Route::get('/feedback', [FeedbackController::class, 'index'])->name('feedback.index');
    Route::post('/feedback', [FeedbackController::class, 'store'])->name('feedback.store');
    Route::get('/feedback/{feedback}', [FeedbackController::class, 'show'])->name('feedback.show');
    Route::put('/feedback/{feedback}', [FeedbackController::class, 'update'])->name('feedback.update');
    Route::delete('/feedback', [FeedbackController::class, 'destroy'])->name('feedback.destroy');
    Route::post('/feedback/restore', [FeedbackController::class, 'restore'])->name('feedback.restore');

    Route::get('/notices', [NoticeController::class, 'index'])->name('notices.index');
    Route::post('/notices', [NoticeController::class, 'store'])->name('notices.store');
    Route::get('/notices/{notice}', [NoticeController::class, 'show'])->name('notices.show');
    Route::put('/notices/{notice}', [NoticeController::class, 'update'])->name('notices.update');
    Route::delete('/notices', [NoticeController::class, 'destroy'])->name('notices.destroy');
    Route::post('/notices/restore', [NoticeController::class, 'restore'])->name('notices.restore');
    Route::delete('/notices/force-delete', [NoticeController::class, 'forceDestroy'])->name('notices.force-destroy');
    Route::post('/notices/{notice}/mark-read', [NoticeController::class, 'markRead'])->name('notices.mark-read');

    // Transportation
    Route::get('/routes', [RouteController::class, 'index'])->name('routes.index');
    Route::post('/routes', [RouteController::class, 'store'])->name('routes.store');
    Route::get('/routes/{route}', [RouteController::class, 'show'])->name('routes.show');
    Route::put('/routes/{route}', [RouteController::class, 'update'])->name('routes.update');
    Route::delete('/routes', [RouteController::class, 'destroy'])->name('routes.destroy');
    Route::post('/routes/restore', [RouteController::class, 'restore'])->name('routes.restore');

    Route::get('/vehicles', [VehicleController::class, 'index'])->name('vehicles.index');
    Route::post('/vehicles', [VehicleController::class, 'store'])->name('vehicles.store');
    Route::get('/vehicles/{vehicle}', [VehicleController::class, 'show'])->name('vehicles.show');
    Route::put('/vehicles/{vehicle}', [VehicleController::class, 'update'])->name('vehicles.update');
    Route::delete('/vehicles', [VehicleController::class, 'destroy'])->name('vehicles.destroy');
    Route::post('/vehicles/restore', [VehicleController::class, 'restore'])->name('vehicles.restore');
    Route::post('/vehicles/{vehicle}/assign-driver', [VehicleController::class, 'assignDriver'])->name('vehicles.assign-driver');

    Route::get('/vehicles/{vehicle}/documents', [VehicleDocumentController::class, 'index'])->name('vehicle-documents.index');
    Route::post('/vehicles/{vehicle}/documents', [VehicleDocumentController::class, 'store'])->name('vehicle-documents.store');
    Route::get('/vehicles/{vehicle}/documents/{vehicleDocument}', [VehicleDocumentController::class, 'show'])->name('vehicle-documents.show');
    Route::put('/vehicles/{vehicle}/documents/{vehicleDocument}', [VehicleDocumentController::class, 'update'])->name('vehicle-documents.update');
    Route::delete('/vehicles/{vehicle}/documents', [VehicleDocumentController::class, 'destroy'])->name('vehicle-documents.destroy');
    Route::post('/vehicles/{vehicle}/documents/restore', [VehicleDocumentController::class, 'restore'])->name('vehicle-documents.restore');
    Route::delete('/vehicles/{vehicle}/documents/force-delete', [VehicleDocumentController::class, 'forceDestroy'])->name('vehicle-documents.force-destroy');

    // Vehicle expense routes
    Route::get('/vehicles/{vehicle}/expenses', [VehicleExpenseController::class, 'index'])->name('vehicle-expenses.index');
    Route::post('/vehicles/{vehicle}/expenses', [VehicleExpenseController::class, 'store'])->name('vehicle-expenses.store');
    Route::get('/vehicles/{vehicle}/expenses/{vehicleExpense}', [VehicleExpenseController::class, 'show'])->name('vehicle-expenses.show');
    Route::put('/vehicles/{vehicle}/expenses/{vehicleExpense}', [VehicleExpenseController::class, 'update'])->name('vehicle-expenses.update');
    Route::delete('/vehicles/{vehicle}/expenses', [VehicleExpenseController::class, 'destroy'])->name('vehicle-expenses.destroy');
    Route::post('/vehicles/{vehicle}/expenses/restore', [VehicleExpenseController::class, 'restore'])->name('vehicle-expenses.restore');

    // Hostel routes
    Route::get('/hostels', [HostelController::class, 'index'])->name('hostels.index');
    Route::post('/hostels', [HostelController::class, 'store'])->name('hostels.store');
    Route::get('/hostels/{hostel}', [HostelController::class, 'show'])->name('hostels.show');
    Route::put('/hostels/{hostel}', [HostelController::class, 'update'])->name('hostels.update');
    Route::delete('/hostels', [HostelController::class, 'destroy'])->name('hostels.destroy');

    // Hostel room routes
    Route::get('/hostels/{hostel}/rooms', [HostelRoomController::class, 'index'])->name('hostel-rooms.index');
    Route::post('/hostels/{hostel}/rooms', [HostelRoomController::class, 'store'])->name('hostel-rooms.store');
    Route::get('/hostels/{hostel}/rooms/{hostelRoom}', [HostelRoomController::class, 'show'])->name('hostel-rooms.show');
    Route::put('/hostels/{hostel}/rooms/{hostelRoom}', [HostelRoomController::class, 'update'])->name('hostel-rooms.update');
    Route::delete('/hostels/{hostel}/rooms', [HostelRoomController::class, 'destroy'])->name('hostel-rooms.destroy');

    // Hostel assignment routes
    Route::get('/hostels/{hostel}/rooms/{hostelRoom}/assignments', [HostelAssignmentController::class, 'index'])->name('hostel-assignments.index');
    Route::post('/hostels/{hostel}/rooms/{hostelRoom}/assignments', [HostelAssignmentController::class, 'store'])->name('hostel-assignments.store');
    Route::get('/hostels/{hostel}/rooms/{hostelRoom}/assignments/{hostelAssignment}', [HostelAssignmentController::class, 'show'])->name('hostel-assignments.show');
    Route::put('/hostels/{hostel}/rooms/{hostelRoom}/assignments/{hostelAssignment}', [HostelAssignmentController::class, 'update'])->name('hostel-assignments.update');
    Route::delete('/hostels/{hostel}/rooms/{hostelRoom}/assignments', [HostelAssignmentController::class, 'destroy'])->name('hostel-assignments.destroy');

    // routes/web.php
    Route::get('/notifications/history', [NotificationLogController::class, 'index'])
        ->name('notifications.history');

    require __DIR__.'/options.php';
    require __DIR__.'/settings.php';
    require __DIR__.'/employee_management.php';
    require __DIR__.'/promotion.php';
    require __DIR__.'/enrollment.php';
    require __DIR__.'/user_management.php';
    require __DIR__.'/lifecycle.php';
    require __DIR__.'/address.php';
    require __DIR__.'/file_manager.php';
});

require __DIR__.'/auth.php';
require __DIR__.'/applications.php';
