<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CallController;
use App\Http\Controllers\CallDiversionController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\EmployeeController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/employee/login', [EmployeeController::class, 'login'])->middleware('throttle:5,1');

// Exotel status callback; configure the matching shared secret in Exotel.
Route::match(['get', 'post'], '/webhooks/exotel/status', [CallController::class, 'statusWebhook']);

Route::middleware('admin.token')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    Route::get('/employees', [EmployeeController::class, 'index']);
    Route::post('/employees', [EmployeeController::class, 'store'])->middleware('throttle:10,1');
    Route::post('/employees/{employee}/exotel-sync', [EmployeeController::class, 'syncExotel'])
        ->middleware('throttle:10,1');

    Route::get('/contacts', [ContactController::class, 'index']);
    Route::get('/contacts/lookup', [ContactController::class, 'lookup']);
    Route::post('/contacts', [ContactController::class, 'store'])->middleware('throttle:30,1');
    Route::get('/contacts/{contact}', [ContactController::class, 'show']);
    Route::get('/contacts/{contact}/calls', [ContactController::class, 'calls']);
    Route::patch('/contacts/{contact}', [ContactController::class, 'update']);
    Route::delete('/contacts/{contact}', [ContactController::class, 'destroy']);

    Route::get('/calls', [CallController::class, 'index']);
    Route::get('/calls/failed', [CallController::class, 'failed']);
    Route::get('/calls/stats', [CallController::class, 'stats']);
    Route::post('/calls', [CallController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/calls/{call}', [CallController::class, 'show']);
    Route::get('/calls/{call}/recording', [CallController::class, 'recording']);
    Route::patch('/calls/{call}', [CallController::class, 'update']);
    Route::post('/calls/{call}/sync', [CallController::class, 'sync']);

    Route::get('/call-diversion', [CallDiversionController::class, 'show']);
    Route::put('/call-diversion', [CallDiversionController::class, 'update']);
});

Route::middleware('employee.token')->group(function () {
    Route::post('/employee/logout', [AuthController::class, 'logout']);
    Route::get('/employee/me', [AuthController::class, 'me']);
    Route::get('/employee/escalation-options', [EmployeeController::class, 'escalationOptions']);

    Route::get('/employee/calls', [CallController::class, 'employeeIndex']);
    Route::get('/employee/calls/failed', [CallController::class, 'employeeFailed']);
    Route::get('/employee/calls/stats', [CallController::class, 'employeeStats']);
    Route::get('/employee/calls/{call}', [CallController::class, 'employeeShow']);
    Route::get('/employee/calls/{call}/recording', [CallController::class, 'employeeRecording']);
    Route::patch('/employee/calls/{call}', [CallController::class, 'employeeUpdate']);
});
