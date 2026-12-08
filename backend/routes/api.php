<?php

use App\Http\Controllers\Api\V1\ApiInfoController;
use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — सभी URLs अपने-आप /api से शुरू होते हैं
|--------------------------------------------------------------------------
| Version prefix (v1) इसलिए रखा है ताकि भविष्य में v2 आए तो
| पुराने clients (mobile app, tenants के integrations) न टूटें।
*/

Route::prefix('v1')->group(function () {
    // GET /api/v1  → API की जानकारी
    Route::get('/', ApiInfoController::class)->name('api.v1.info');

    // GET /api/v1/health → Database / Redis / Cache की जाँच
    Route::get('/health', HealthController::class)->name('api.v1.health');

    // GET /api/v1/user → login user (Sanctum token ज़रूरी)
    Route::get('/user', fn (Request $request) => $request->user())
        ->middleware('auth:sanctum')
        ->name('api.v1.user');
});
