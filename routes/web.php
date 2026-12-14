<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminEmployeeLogsController;
use App\Http\Controllers\AdminEmployeeManagementController;
use App\Http\Controllers\AdminRouteAssignmentController;
use App\Http\Controllers\DriverLocationController;
use App\Http\Controllers\DriverLogbookController;
use App\Http\Controllers\DriverReminderController;
use App\Http\Controllers\OptimalPathController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ShortestPathController;
use App\Http\Controllers\Timesheets\RateCardController;
use App\Http\Controllers\Timesheets\TimesheetController;
use App\Http\Controllers\Timesheets\TimesheetReportController;
use App\Http\Controllers\UserSettingsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified', 'check.suspension'])->name('dashboard');

Route::middleware(['auth', 'verified', 'check.suspension'])->group(function () {
    // ==========================================
    // Optimal Path Routes
    // ==========================================
    Route::get('/optimal-path', [OptimalPathController::class, 'index'])->name('optimal-path');
    Route::post('/deriveTSP', [ShortestPathController::class, 'deriveTSP'])->name('deriveTSP');
    Route::post('/save-route', [OptimalPathController::class, 'saveRoute'])->name('saveRoute');
    Route::get('/user-routes', [OptimalPathController::class, 'getUserRoutes'])->name('getUserRoutes');
    Route::get('/route/{id}', [OptimalPathController::class, 'show'])->name('route.show');
    Route::delete('/route/{id}', [OptimalPathController::class, 'delete'])->name('route.delete');
    Route::get('/routes/{id}/map', [OptimalPathController::class, 'map'])->name('route.map');

    // ==========================================
    // Driver Logbook Routes
    // ==========================================
    Route::get('/driver-logbook', [DriverLogbookController::class, 'index'])->name('driver-logbook');
    Route::post('/save-driver-checklist', [DriverLogbookController::class, 'saveChecklist'])->name('saveDriverChecklist');
    Route::post('/save-odometer-reading', [DriverLogbookController::class, 'saveOdometer'])->name('saveOdometerReading');
    Route::get('/driver-logs', [DriverLogbookController::class, 'getLogs'])->name('getDriverLogs');
    Route::delete('/driver-log/{id}', [DriverLogbookController::class, 'deleteLog'])->name('deleteDriverLog');

    // ==========================================
    // Driver Live Tracking Routes
    // ==========================================
    Route::get('/live-driver-locations', [DriverLocationController::class, 'liveLocations'])
        ->name('live.driver.locations');

    // ==========================================
    // Driver Reminders Routes
    // ==========================================
    Route::get('/driver-reminders/today', [DriverReminderController::class, 'getTodayReminders'])->name('getTodayReminders');
    // TODO: unused - no employee-facing "pending reminders" screen has been built yet.
    Route::get('/driver-reminders/pending', [DriverReminderController::class, 'getPendingReminders'])->name('getPendingReminders');
    Route::get('/driver-reminders/statistics', [DriverReminderController::class, 'getStatistics'])->name('getReminderStatistics');
    Route::post('/driver-reminders/{id}/complete', [DriverReminderController::class, 'markAsCompleted'])->name('completeReminder');
    // TODO: unused - dashboard's completeEndOfDay() JS just redirects to the logbook; this endpoint has no caller yet.
    Route::post('/driver-reminders/end-of-day/complete', [DriverReminderController::class, 'markEndOfDayComplete'])->name('completeEndOfDay');

    // ==========================================
    // Employee Reminders from Admin
    // ==========================================
    // TODO: unused - employee-facing UI for viewing/acknowledging admin-sent reminders has not been built yet.
    Route::get('/reminders/received', [AdminEmployeeLogsController::class, 'getReceivedReminders'])->name('reminders.received');
    Route::post('/reminders/{id}/acknowledge', [AdminEmployeeLogsController::class, 'acknowledgeReminder'])->name('reminders.acknowledge');

    // ==========================================
    // User Settings Routes
    // ==========================================
    Route::get('/settings', [UserSettingsController::class, 'index'])->name('settings.index');
    Route::get('/settings/get', [UserSettingsController::class, 'getSettings'])->name('settings.get');
    Route::post('/settings/notifications', [UserSettingsController::class, 'updateNotifications'])->name('settings.notifications');
    Route::post('/settings/display', [UserSettingsController::class, 'updateDisplay'])->name('settings.display');
    Route::post('/settings/privacy', [UserSettingsController::class, 'updatePrivacy'])->name('settings.privacy');
    Route::post('/settings/preferences', [UserSettingsController::class, 'updatePreferences'])->name('settings.preferences');
    Route::post('/settings/vehicle', [UserSettingsController::class, 'updateVehicle'])->name('settings.vehicle');
    Route::post('/settings/reset', [UserSettingsController::class, 'resetSettings'])->name('settings.reset');

    // ==========================================
    // Profile Routes
    // ==========================================
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'verified', 'check.suspension', 'admin'])->group(function () {
    // ==========================================
    // Admin Dashboard & Views (PAGES)
    // ==========================================
    Route::get('/admin', [AdminController::class, 'index'])->name('admin.dashboard');
    Route::get('/admin/employees', [AdminController::class, 'employeeManagement'])->name('admin.employees');
    Route::get('/admin/employee-logs', [AdminController::class, 'employeeLogs'])->name('admin.employee-logs');
    Route::get('/admin/employees/{employee}/routes-view', [AdminController::class, 'employeeRoutes'])->name('admin.employee.routes.view');

    // ==========================================
    // Employee Management API
    // ==========================================
    Route::get('/admin/api/employees', [AdminEmployeeManagementController::class, 'getAllEmployees'])->name('admin.api.employees');
    Route::post('/admin/employees/suspend', [AdminEmployeeManagementController::class, 'suspendEmployee'])->name('admin.suspend-employee');
    Route::post('/admin/employees/unsuspend', [AdminEmployeeManagementController::class, 'unsuspendEmployee'])->name('admin.unsuspend-employee');
    Route::get('/admin/employees/{id}/suspension-history', [AdminEmployeeManagementController::class, 'getEmployeeSuspensionHistory'])->name('admin.suspension-history');
    Route::get('/admin/suspension/statistics', [AdminEmployeeManagementController::class, 'getSuspensionStatistics'])->name('admin.suspension-statistics');

    // ==========================================
    // Admin Employee Logs Routes (API)
    // ==========================================
    Route::get('/admin/employee-logs/status', [AdminEmployeeLogsController::class, 'getEmployeeLogsStatus'])->name('admin.employee-logs.status');
    Route::get('/admin/employee-logs/{employee}/detailed', [AdminEmployeeLogsController::class, 'getEmployeeDetailedLogs'])->name('admin.employee-logs.detailed');
    Route::post('/admin/employee-logs/send-reminder', [AdminEmployeeLogsController::class, 'sendEmployeeReminder'])->name('admin.send-reminder');
    Route::get('/admin/reminders', [AdminEmployeeLogsController::class, 'getAdminReminders'])->name('admin.reminders');
    Route::get('/admin/reminders/statistics', [AdminEmployeeLogsController::class, 'getReminderStatistics'])->name('admin.reminder-statistics');
    Route::get('/admin/missing-logs', [AdminEmployeeLogsController::class, 'getEmployeesWithMissingLogs'])->name('admin.missing-logs');

    // ==========================================
    // Employee Routes Management (API)
    // ==========================================
    Route::get('/admin/employees/{employee}/routes', [AdminEmployeeLogsController::class, 'getEmployeeRoutes'])->name('admin.employee.routes');
    Route::get('/admin/employees/{employee}/routes/statistics', [AdminEmployeeLogsController::class, 'getEmployeeRouteStatistics'])->name('admin.employee.routes.statistics');
    Route::get('/admin/routes/{route}/details', [AdminEmployeeLogsController::class, 'getRouteDetails'])->name('admin.route.details');

    Route::get('/admin/assign-saved-route', [AdminRouteAssignmentController::class, 'index'])
        ->name('admin.assign-saved-route');

    Route::post('/admin/assign-saved-route/{route}', [AdminRouteAssignmentController::class, 'assign'])
        ->name('admin.assign-saved-route.assign');
});

/*
|--------------------------------------------------------------------------
| Contractor driver timesheets (admin). Access is the single
| 'manageTimesheets' gate (DriverTimesheetPolicy::MANAGER_ROLES).
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'verified', 'check.suspension', 'can:manageTimesheets'])
    ->prefix('timesheets')->name('timesheets.')->group(function () {
        Route::get('/', [TimesheetController::class, 'index'])->name('index');
        Route::get('/create', [TimesheetController::class, 'create'])->name('create');
        Route::post('/', [TimesheetController::class, 'store'])->name('store');
        Route::post('/preview', [TimesheetController::class, 'preview'])->name('preview');
        Route::get('/runs', [TimesheetController::class, 'runs'])->name('runs');
        Route::get('/export', [TimesheetController::class, 'export'])->name('export');
        Route::get('/calculator', [TimesheetReportController::class, 'calculator'])->name('calculator');
        Route::get('/reports', [TimesheetReportController::class, 'index'])->name('reports');

        Route::get('/rate-cards', [RateCardController::class, 'index'])->name('rate-cards.index');
        Route::post('/partners', [RateCardController::class, 'storePartner'])->name('partners.store');
        Route::put('/partners/{partner}', [RateCardController::class, 'updatePartner'])->name('partners.update');
        Route::post('/partners/{partner}/rate-cards', [RateCardController::class, 'store'])->name('rate-cards.store');
        Route::get('/partners/{partner}/rate-cards/historical', [RateCardController::class, 'createHistorical'])->name('rate-cards.historical.create');
        Route::post('/partners/{partner}/rate-cards/historical', [RateCardController::class, 'storeHistorical'])->name('rate-cards.historical.store');
        Route::get('/rate-cards/{rateCard}/edit', [RateCardController::class, 'edit'])->name('rate-cards.edit');
        Route::put('/rate-cards/{rateCard}', [RateCardController::class, 'update'])->name('rate-cards.update');
        Route::put('/contractors/{user}', [RateCardController::class, 'assignContractor'])->name('contractors.update');

        Route::get('/{timesheet}/edit', [TimesheetController::class, 'edit'])->name('edit');
        Route::put('/{timesheet}', [TimesheetController::class, 'update'])->name('update');
        Route::delete('/{timesheet}', [TimesheetController::class, 'destroy'])->name('destroy');
        Route::post('/{timesheet}/submit', [TimesheetController::class, 'submit'])->name('submit');
        Route::post('/{timesheet}/approve', [TimesheetController::class, 'approve'])->name('approve');
        Route::post('/{timesheet}/invoiced', [TimesheetController::class, 'markInvoiced'])->name('invoiced');
        Route::post('/{timesheet}/revert', [TimesheetController::class, 'revert'])->name('revert');
    });

require __DIR__ . '/auth.php';
