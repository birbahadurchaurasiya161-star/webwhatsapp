<?php

use App\Http\Controllers\Api\V1\ApiInfoController;
use App\Http\Controllers\Api\V1\Auth\EmailVerificationController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\Tenant\ContactController;
use App\Http\Controllers\Api\V1\Tenant\ConversationController;
use App\Http\Controllers\Api\V1\Tenant\IntegrationController;
use App\Http\Controllers\Api\V1\Tenant\LeadController;
use App\Http\Controllers\Api\V1\Tenant\WhatsappAccountController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — सभी URLs अपने-आप /api से शुरू होते हैं
|--------------------------------------------------------------------------
| Version prefix (v1) इसलिए रखा है ताकि भविष्य में v2 आए तो
| पुराने clients (mobile app, tenants के integrations) न टूटें।
|
| सुरक्षा की परतें (middleware):
|   auth:sanctum → login ज़रूरी (नहीं तो 401)
|   verified     → email verified ज़रूरी (नहीं तो 403)
|   tenant       → active workspace ज़रूरी + सारी queries सिर्फ़ उसी tenant तक (SetCurrentTenant)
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

        // Login (एक IP से 10/मिनट; एक email+IP से 5 गलत कोशिशें → 60 सेकंड lock)
        Route::post('/login', LoginController::class)
            ->middleware('throttle:login')
            ->name('login');

        // Forgot / Reset password (Laravel Password Broker — token 60 मिनट, एक बार)
        Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])
            ->middleware('throttle:password-email')
            ->name('password.email');
        Route::post('/reset-password/validate', [PasswordResetController::class, 'validateToken'])
            ->middleware('throttle:password-reset')
            ->name('password.validate');
        Route::post('/reset-password', [PasswordResetController::class, 'reset'])
            ->middleware('throttle:password-reset')
            ->name('password.update');

        // Email वाला link — signed + expiry वाला URL ही चलेगा
        Route::get('/email/verify/{user:ulid}/{hash}', [EmailVerificationController::class, 'verify'])
            ->middleware(['signed:relative', 'throttle:6,1'])
            ->name('verification.verify');

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [SessionController::class, 'me'])->name('me');
            Route::post('/logout', [SessionController::class, 'logout'])->name('logout');
            Route::post('/logout-other-devices', [SessionController::class, 'logoutOtherDevices'])
                ->middleware('throttle:6,1')
                ->name('logout-other-devices');

            Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
                ->middleware('throttle:verification-notification')
                ->name('verification.send');
        });
    });

    /*
    | Workspaces — login + verified email ज़रूरी
    */
    Route::middleware(['auth:sanctum', 'verified'])->group(function () {
        Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
        Route::post('/workspaces/{tenant}/switch', [WorkspaceController::class, 'switch'])
            ->middleware('throttle:30,1')
            ->name('workspaces.switch');

        /*
        | Tenant वाले routes — हर route पर:
        |   'tenant' middleware (membership जाँच + CurrentTenant) → TenantScope → Policy
        | दूसरे tenant का कोई भी ID → 404। आगे Campaigns, Messages… सब इसी group में।
        */
        Route::middleware('tenant')->group(function () {
            Route::get('/workspace', [WorkspaceController::class, 'show'])->name('workspace.show');

            Route::apiResource('contacts', ContactController::class);
            Route::apiResource('leads', LeadController::class);
            Route::apiResource('whatsapp-accounts', WhatsappAccountController::class)->only(['index', 'show']);
            Route::apiResource('conversations', ConversationController::class)->only(['index', 'show']);
            Route::apiResource('integrations', IntegrationController::class)->only(['index', 'show']);
        });
    });

    // GET /api/v1/user → (पुराना) login user — auth/me इस्तेमाल करें
    Route::get('/user', [SessionController::class, 'me'])
        ->middleware('auth:sanctum')
        ->name('user');
});
