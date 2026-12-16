<?php

use App\Http\Controllers\Api\AcademicYearController;
use App\Http\Controllers\Api\AccountCategoryController;
use App\Http\Controllers\Api\AccountTransactionController;
use App\Http\Controllers\Api\AchievementController;
use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\ExamController;
use App\Http\Controllers\Api\FeeInvoiceController;
use App\Http\Controllers\Api\FeePaymentController;
use App\Http\Controllers\Api\FeeTypeController;
use App\Http\Controllers\Api\GradingScaleController;
use App\Http\Controllers\Api\GuardianController;
use App\Http\Controllers\Api\HomeworkController;
use App\Http\Controllers\Api\LeaveRequestController;
use App\Http\Controllers\Api\LeaveTypeController;
use App\Http\Controllers\Api\MarkController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\OptionsController;
use App\Http\Controllers\Api\SchoolClassController;
use App\Http\Controllers\Api\SectionController;
use App\Http\Controllers\Api\StaffAttendanceController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\SubjectController;
use App\Http\Controllers\Api\SyllabusController;
use App\Http\Controllers\Api\TeacherController;
use App\Http\Controllers\Api\TimetableController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

/*
| Roles: admin (full access), teacher (academics, attendance, marks, homework,
| syllabus, co-curricular), student / parent (read-only, scoped to their own /
| their children's records, plus leave applications).
*/

Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');

Route::middleware('auth:sanctum')->group(function () {
    // --- Everyone signed in ---------------------------------------------------
    Route::get('me', [AuthController::class, 'me']);
    Route::put('me', [AuthController::class, 'updateProfile']);
    Route::put('me/password', [AuthController::class, 'changePassword']);
    Route::post('logout', [AuthController::class, 'logout']);

    Route::get('dashboard', DashboardController::class);
    Route::get('options', OptionsController::class);

    Route::get('students', [StudentController::class, 'index']);
    Route::get('students/{student}', [StudentController::class, 'show']);
    Route::get('students/{student}/attendance', [AttendanceController::class, 'student']);
    Route::get('students/{student}/report-card/{exam}', [MarkController::class, 'reportCard']);

    Route::get('notices', [NoticeController::class, 'index']);
    Route::get('notices/{notice}', [NoticeController::class, 'show']);
    Route::get('timetable', [TimetableController::class, 'index']);
    Route::get('exams', [ExamController::class, 'index']);
    Route::get('exams/{exam}', [ExamController::class, 'show']);
    Route::get('fee-invoices', [FeeInvoiceController::class, 'index']);
    Route::get('fee-invoices/{feeInvoice}', [FeeInvoiceController::class, 'show']);
    Route::get('fee-payments/{feePayment}', [FeePaymentController::class, 'show']);

    // Leave: teachers apply for themselves, families for a child; reviews are checked per request.
    Route::get('leave-types', [LeaveTypeController::class, 'index']);
    Route::get('leave-requests', [LeaveRequestController::class, 'index']);
    Route::post('leave-requests', [LeaveRequestController::class, 'store']);
    Route::put('leave-requests/{leaveRequest}/review', [LeaveRequestController::class, 'review']);
    Route::put('leave-requests/{leaveRequest}/cancel', [LeaveRequestController::class, 'cancel']);

    // Co-curricular and calendar.
    Route::get('activities', [ActivityController::class, 'index']);
    Route::get('activities/{activity}', [ActivityController::class, 'show']);
    Route::get('achievements', [AchievementController::class, 'index']);
    Route::get('events', [EventController::class, 'index']);

    // Curriculum (families see their own class / section).
    Route::get('syllabus', [SyllabusController::class, 'index']);
    Route::get('syllabus/progress', [SyllabusController::class, 'progress']);
    Route::get('homework', [HomeworkController::class, 'index']);
    Route::get('homework/{homework}', [HomeworkController::class, 'show']);

    // --- Staff (admin + teacher) ----------------------------------------------
    Route::middleware('role:admin,teacher')->group(function () {
        Route::get('academic-years', [AcademicYearController::class, 'index']);
        Route::get('classes', [SchoolClassController::class, 'index']);
        Route::get('classes/{schoolClass}', [SchoolClassController::class, 'show']);
        Route::get('sections', [SectionController::class, 'index']);
        Route::get('sections/{section}', [SectionController::class, 'show']);
        Route::get('subjects', [SubjectController::class, 'index']);
        Route::get('grading-scales', [GradingScaleController::class, 'index']);
        Route::get('grading-scales/{gradingScale}', [GradingScaleController::class, 'show']);
        Route::get('teachers', [TeacherController::class, 'index']);
        Route::get('teachers/{teacher}', [TeacherController::class, 'show']);
        Route::get('guardians', [GuardianController::class, 'index']);
        Route::get('guardians/{guardian}', [GuardianController::class, 'show']);

        Route::get('attendance/register', [AttendanceController::class, 'register']);
        Route::get('attendance/report', [AttendanceController::class, 'report']);
        Route::post('attendance', [AttendanceController::class, 'store']);

        Route::get('marks/sheet', [MarkController::class, 'sheet']);
        Route::post('marks', [MarkController::class, 'store']);
        Route::get('results/tabulation', [MarkController::class, 'tabulation']);

        Route::get('leave-balance', [LeaveRequestController::class, 'balance']);
        Route::get('staff-attendance/teacher', [StaffAttendanceController::class, 'teacher']);

        Route::post('activities/{activity}/members', [ActivityController::class, 'addMembers']);
        Route::put('activities/{activity}/members/{student}', [ActivityController::class, 'updateMember']);
        Route::delete('activities/{activity}/members/{student}', [ActivityController::class, 'removeMember']);
        Route::apiResource('achievements', AchievementController::class)->except(['index', 'show']);

        Route::apiResource('syllabus', SyllabusController::class)->parameters(['syllabus' => 'syllabusTopic'])->except(['index', 'show']);
        Route::put('syllabus/{syllabusTopic}/status', [SyllabusController::class, 'status']);
        Route::apiResource('homework', HomeworkController::class)->except(['index', 'show']);
        Route::put('homework/{homework}/submissions', [HomeworkController::class, 'submissions']);
    });

    // --- Admin only -----------------------------------------------------------
    Route::middleware('role:admin')->group(function () {
        Route::apiResource('academic-years', AcademicYearController::class)->except(['index']);
        Route::apiResource('classes', SchoolClassController::class)->parameters(['classes' => 'schoolClass'])->except(['index', 'show']);
        Route::put('classes/{schoolClass}/subjects', [SchoolClassController::class, 'syncSubjects']);
        Route::apiResource('sections', SectionController::class)->except(['index', 'show']);
        Route::apiResource('subjects', SubjectController::class)->except(['index']);
        Route::apiResource('teachers', TeacherController::class)->except(['index', 'show']);
        Route::apiResource('guardians', GuardianController::class)->except(['index', 'show']);
        Route::post('students/promote', [StudentController::class, 'promote']);
        Route::apiResource('students', StudentController::class)->except(['index', 'show']);
        Route::apiResource('exams', ExamController::class)->except(['index', 'show']);
        Route::apiResource('grading-scales', GradingScaleController::class)->parameters(['grading-scales' => 'gradingScale'])->except(['index', 'show']);
        Route::apiResource('notices', NoticeController::class)->except(['index', 'show']);
        Route::apiResource('timetable', TimetableController::class)->except(['index']);

        Route::get('fees/summary', [FeeInvoiceController::class, 'summary']);
        Route::apiResource('fee-invoices', FeeInvoiceController::class)->parameters(['fee-invoices' => 'feeInvoice'])->except(['index', 'show']);
        Route::get('fee-payments', [FeePaymentController::class, 'index']);
        Route::post('fee-payments', [FeePaymentController::class, 'store']);
        Route::delete('fee-payments/{feePayment}', [FeePaymentController::class, 'destroy']);
        Route::get('fees/collections', [FeePaymentController::class, 'collections']);
        Route::apiResource('fee-types', FeeTypeController::class)->parameters(['fee-types' => 'feeType'])->except(['show']);

        Route::apiResource('leave-types', LeaveTypeController::class)->parameters(['leave-types' => 'leaveType'])->except(['index', 'show']);

        Route::get('staff-attendance/register', [StaffAttendanceController::class, 'register']);
        Route::post('staff-attendance', [StaffAttendanceController::class, 'store']);
        Route::get('staff-attendance/report', [StaffAttendanceController::class, 'report']);

        Route::get('accounts/summary', [AccountTransactionController::class, 'summary']);
        Route::get('accounts/payroll', [AccountTransactionController::class, 'payroll']);
        Route::post('accounts/payroll', [AccountTransactionController::class, 'runPayroll']);
        Route::apiResource('account-categories', AccountCategoryController::class)->parameters(['account-categories' => 'accountCategory'])->except(['show']);
        Route::apiResource('account-transactions', AccountTransactionController::class)->parameters(['account-transactions' => 'accountTransaction'])->except(['show']);

        Route::apiResource('users', UserController::class)->except(['show']);
        Route::put('users/{user}/password', [UserController::class, 'resetPassword']);
        Route::post('users/{user}/sign-out', [UserController::class, 'signOut']);

        Route::apiResource('activities', ActivityController::class)->except(['index', 'show']);
        Route::apiResource('events', EventController::class)->except(['index', 'show']);
    });
});
