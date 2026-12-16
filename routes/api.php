<?php

use App\Http\Controllers\api\DataSyncController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CompletedJobPhotoController;
use App\Http\Controllers\JobController;
use App\Http\Controllers\PropertyInspectorController;
use App\Http\Controllers\SMSSendController;
use App\Http\Controllers\TempSyncLogsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login-api', [AuthController::class, 'login'])->middleware('throttle:api-login');
Route::post('/logout-api', [AuthController::class, 'logout'])->middleware('throttle:api-logout');


Route::middleware('auth:sanctum')->group(function () {
    Route::post('/send-sms', [SMSSendController::class, 'sendSms'])->middleware('throttle:otp-send');
    Route::post('/verify-otp', [SMSSendController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
    Route::post('/fetch-data', [DataSyncController::class, 'fetchData']);
    Route::post('/store-query', [TempSyncLogsController::class, 'storeQuery']);
    Route::post('/upload-completed-job-photo', [CompletedJobPhotoController::class, 'uploadCompletedJobPhoto']);
    Route::get('/get-property-inspector', [PropertyInspectorController::class, 'searchPropertyInspector']);
});

// Queue status API endpoints
Route::middleware(['auth:sanctum', 'throttle:queue-status'])->group(function () {
    Route::get('queue-status', [JobController::class, 'getQueueStatus'])->name('queue-status');
    Route::post('queue-count', [JobController::class, 'setInitialQueueCount'])->name('queue-count');
    Route::delete('queue-progress', [JobController::class, 'resetQueueProgress'])->name('queue-reset');
});











