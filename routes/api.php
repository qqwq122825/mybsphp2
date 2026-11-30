<?php

use App\Http\ApiResponse;
use App\Http\Controllers\AccountAuthController;
use App\Http\Controllers\ClientSessionController;
use App\Http\Controllers\ApplicationPublicConfigController;
use Illuminate\Support\Facades\Route;

Route::get('/v2/ping', fn () => ApiResponse::success([
    'service' => 'MyBsPHP2',
    'status' => 'ok',
]));

// 客户端已经持有软件代号时，可直接用 code 获取启动配置。
Route::get('/v2/software/{application:code}/public-config', ApplicationPublicConfigController::class)
    ->middleware(['client.enabled', 'throttle:60,1']);

Route::prefix('/v2/apps/{application}')->middleware(['client.enabled', 'throttle:60,1'])->group(function (): void {
    Route::get('/public-config', ApplicationPublicConfigController::class);
    Route::post('/sessions/handle', [ClientSessionController::class, 'handle']);
    Route::post('/sessions/heartbeat', [ClientSessionController::class, 'heartbeat']);
    Route::post('/accounts/exists', [AccountAuthController::class, 'exists']);
    Route::post('/accounts/register', [AccountAuthController::class, 'register']);
    Route::post('/accounts/login', [AccountAuthController::class, 'login']);
    Route::post('/accounts/recharge', [AccountAuthController::class, 'recharge']);
});

// Entertainment uses app-level packet signatures, not license sessions or client.enabled.
Route::prefix('/v2/software/{application:code}/peer-presence')->middleware('throttle:12,1')->group(function (): void {
    Route::get('/config', [\App\Http\Controllers\PeerPresenceController::class, 'configuration']);
    Route::post('/heartbeat', [\App\Http\Controllers\PeerPresenceController::class, 'heartbeat']);
    Route::post('/leave', [\App\Http\Controllers\PeerPresenceController::class, 'leave']);
});

// File metadata is private: a login-bound session is required even with a known software code.
Route::post('/v2/software/{application:code}/files/{fileKey}', [\App\Http\Controllers\ClientFileController::class, 'show'])
    ->middleware(['client.enabled', 'throttle:60,1'])->where('fileKey', '[A-Za-z0-9_-]{1,64}');
Route::get('/v2/apps/{application}/files/{file}/download', [\App\Http\Controllers\ClientFileController::class, 'download'])
    ->middleware(['client.enabled', 'signed', 'throttle:60,1'])->name('client.files.download');

// One stable current-file endpoint per software. Clients never choose a filename or storage key.
Route::post('/v2/software/{application:code}/file', [\App\Http\Controllers\ClientFileController::class, 'current'])
    ->middleware(['client.enabled', 'throttle:60,1']);
