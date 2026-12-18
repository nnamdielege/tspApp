<?php

use App\Http\Controllers\ShortestPathController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DriverRouteController;
use App\Http\Controllers\Api\DriverTimesheetController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
//     return $request->user();
// });


// Route planning calls the paid Google APIs: admins only (session or token).
Route::post('/deriveTSP', [ShortestPathController::class, 'deriveTSP'])->middleware(['auth:sanctum', 'admin']);

Route::post('/login', [AuthController::class, 'login']);

// Driver app API: drivers only (EnsureDriver). Admins use the web app.
Route::middleware(['auth:sanctum', 'driver'])->group(function () {
    Route::get('/driver/today-route', [DriverRouteController::class, 'todayRoute']);
    Route::post('/driver/location', [DriverRouteController::class, 'storeLocation']);

    Route::post('/driver/route/{route}/start', [DriverRouteController::class, 'startRoute']);
    Route::post('/driver/route/{route}/complete', [DriverRouteController::class, 'completeRoute']);

    Route::post('/driver/route/{route}/stop/{index}/status', [DriverRouteController::class, 'updateStopStatus']);

    Route::get('/driver/me', [DriverTimesheetController::class, 'me']);
    Route::get('/driver/timesheets', [DriverTimesheetController::class, 'index']);
    Route::post('/driver/timesheets/clock-on', [DriverTimesheetController::class, 'clockOn']);
    Route::post('/driver/timesheets/{timesheet}/clock-off', [DriverTimesheetController::class, 'clockOff']);
    Route::post('/driver/timesheets/{timesheet}/submit', [DriverTimesheetController::class, 'submit']);
});
