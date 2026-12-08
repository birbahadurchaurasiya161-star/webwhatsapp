<?php

use App\Http\Controllers\Api\V1\ApiInfoController;
use App\Http\Controllers\Api\V1\Auth\EmailVerificationController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — सभी URLs अपने-आप /api से शुरू होते हैं
|--------------------------------------------------------------------------
| Version prefix (v1) इसलिए रखा है ताकि भविष्य में v2 आए तो
| पुराने clients (mobile app, tenants के integrations) न टूटें।
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    // GET /api/v1  → API की जानकारी
    Route::get('/', ApiInfoController::class)->name('info');

    // GET /api/v1/health → Database / Redis / Cache की जाँच
    Route::get('/health', HealthController::class)->name('health');

    /*
    | Authentication (Laravel Sanctum — React app के लिए session cookie)
    */
    Route::prefix('auth')->name('auth.')->group(function () {
        // नया business register (एक IP से 5/मिनट)
        Route::post('/register', RegisterController::class)
            ->middleware('throttle:register')
            ->name('register');

        // Email वाला link — signed + expiry वाला URL ही चलेगा
        Route::get('/email/verify/{user:ulid}/{hash}', [EmailVerificationController::class, 'verify'])
            ->middleware(['signed:relative', 'throttle:6,1'])
            ->name('verification.verify');

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [SessionController::class, 'me'])->name('me');
            Route::post('/logout', [SessionController::class, 'logout'])->name('logout');

            Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
                ->middleware('throttle:verification-notification')
                ->name('verification.send');
        });
    });

    // GET /api/v1/user → (पुराना) login user — auth/me इस्तेमाल करें
    Route::get('/user', [SessionController::class, 'me'])
        ->middleware('auth:sanctum')
        ->name('user');
});
