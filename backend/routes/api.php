<?php

use App\Http\Controllers\Api\PublicTrackingController;
use App\Http\Controllers\Api\V1\Admin\AdminAuthController;
use App\Http\Controllers\Api\V1\Admin\AssetLibraryController as AdminAssetLibraryController;
use App\Http\Controllers\Api\V1\Admin\AuditLogController as AdminAuditLogController;
use App\Http\Controllers\Api\V1\Admin\BillingOrderController;
use App\Http\Controllers\Api\V1\Admin\BillingPaymentController;
use App\Http\Controllers\Api\V1\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\PaymentReportController;
use App\Http\Controllers\Api\V1\Admin\PlanController as AdminPlanController;
use App\Http\Controllers\Api\V1\Admin\SecurityController;
use App\Http\Controllers\Api\V1\Admin\SettingController as AdminSettingController;
use App\Http\Controllers\Api\V1\Admin\SubscriptionController;
use App\Http\Controllers\Api\V1\Admin\SystemMonitorController;
use App\Http\Controllers\Api\V1\Admin\TenantController as AdminTenantController;
use App\Http\Controllers\Api\V1\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\V1\Admin\WhatsappStatusController;
use App\Http\Controllers\Api\V1\ApiInfoController;
use App\Http\Controllers\Api\V1\Auth\EmailVerificationController;
use App\Http\Controllers\Api\V1\Auth\InvitationController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\PlatformController;
use App\Http\Controllers\Api\V1\Tenant\AssetLibraryController;
use App\Http\Controllers\Api\V1\Tenant\AutomationController;
use App\Http\Controllers\Api\V1\Tenant\BillingController;
use App\Http\Controllers\Api\V1\Tenant\CampaignController;
use App\Http\Controllers\Api\V1\Tenant\ContactController;
use App\Http\Controllers\Api\V1\Tenant\ContactListController;
use App\Http\Controllers\Api\V1\Tenant\ConversationController;
use App\Http\Controllers\Api\V1\Tenant\DashboardController as TenantDashboardController;
use App\Http\Controllers\Api\V1\Tenant\DesignController;
use App\Http\Controllers\Api\V1\Tenant\FacebookLeadAdsController;
use App\Http\Controllers\Api\V1\Tenant\InstagramController;
use App\Http\Controllers\Api\V1\Tenant\InstagramConversationController;
use App\Http\Controllers\Api\V1\Tenant\IntegrationController;
use App\Http\Controllers\Api\V1\Tenant\LeadController;
use App\Http\Controllers\Api\V1\Tenant\LeadNoteController;
use App\Http\Controllers\Api\V1\Tenant\LeadSourceController;
use App\Http\Controllers\Api\V1\Tenant\MarketingReportController;
use App\Http\Controllers\Api\V1\Tenant\RoleController;
use App\Http\Controllers\Api\V1\Tenant\TaskController;
use App\Http\Controllers\Api\V1\Tenant\TeamController;
use App\Http\Controllers\Api\V1\Tenant\TrackingLinkController;
use App\Http\Controllers\Api\V1\Tenant\WebsiteFormController;
use App\Http\Controllers\Api\V1\Tenant\WhatsappAccountController;
use App\Http\Controllers\Api\V1\Tenant\WhatsAppInboxController;
use App\Http\Controllers\Api\V1\Tenant\WhatsappTemplateController;
use App\Http\Controllers\Api\V1\Tenant\WhatsappWebhookEventController;
use App\Http\Controllers\Api\V1\Tenant\YouTubeController;
use App\Http\Controllers\Api\V1\Webhooks\InstagramWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\MetaWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\WebsikhPayWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\WhatsAppWebhookController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use App\Http\Middleware\PublicCors;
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

/*
| Public (customer की website / YouTube दर्शक) — /api/public/*; कोई login / cookie नहीं, PublicCors
*/
Route::prefix('public')->name('api.public.')->middleware(PublicCors::class)->group(function () {
    Route::get('/t/{code}', [PublicTrackingController::class, 'redirect'])->middleware('throttle:tracking-click')->where('code', '[A-Za-z0-9]{4,16}')->name('track');
    Route::match(['post', 'options'], '/forms/{key}', [PublicTrackingController::class, 'submit'])->middleware('throttle:public-form')->name('forms.submit');
    Route::get('/forms/{key}/embed.js', [PublicTrackingController::class, 'embed'])->middleware('throttle:tracking-click')->name('forms.embed');
});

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
    | WebsikhPay (UPI gateway) callback — public; body पर भरोसा नहीं, status gateway API से (docs/BILLING.md)
    */
    Route::post('/webhooks/websikhpay', WebsikhPayWebhookController::class)
        ->middleware('throttle:websikhpay-webhook')->name('webhooks.websikhpay');

    /*
    | Meta (Facebook) webhooks — public; सच्चाई signature / signed_request से (कोई login नहीं)
    */
    Route::prefix('webhooks/meta')->name('webhooks.meta.')->middleware('throttle:meta-webhook')->group(function () {
        Route::get('/leadgen', [MetaWebhookController::class, 'verify'])->name('verify');
        Route::post('/leadgen', [MetaWebhookController::class, 'receive'])->name('leadgen');
        Route::post('/deauthorize', [MetaWebhookController::class, 'deauthorize'])->name('deauthorize');
        Route::post('/data-deletion', [MetaWebhookController::class, 'dataDeletion'])->name('data-deletion');
        Route::get('/data-deletion/{code}', [MetaWebhookController::class, 'deletionStatus'])->name('deletion-status');

        // WhatsApp Cloud API (messages, statuses, templates, number / account updates)
        Route::get('/whatsapp', [WhatsAppWebhookController::class, 'verify'])->name('whatsapp.verify');
        Route::post('/whatsapp', [WhatsAppWebhookController::class, 'receive'])->name('whatsapp');

        // Instagram API with Instagram Login
        Route::get('/instagram', [InstagramWebhookController::class, 'verify'])->name('instagram.verify');
        Route::post('/instagram', [InstagramWebhookController::class, 'receive'])->name('instagram');
        Route::post('/instagram/deauthorize', [InstagramWebhookController::class, 'deauthorize'])->name('instagram.deauthorize');
        Route::post('/instagram/data-deletion', [InstagramWebhookController::class, 'dataDeletion'])->name('instagram.data-deletion');
    });

    /*
    | Team invite link — public (guest या login दोनों); token hash से, rate limited
    */
    Route::middleware('throttle:invitation')->group(function () {
        Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
        Route::post('/invitations/{token}/accept', [InvitationController::class, 'accept'])->name('invitations.accept');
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

            // Customer dashboard widgets (?from=&to= — business के timezone में)
            Route::get('/dashboard', TenantDashboardController::class)
                ->middleware('throttle:60,1')
                ->name('dashboard');

            // Marketing campaign analytics (reports.view) — Facebook / Instagram / YouTube / UTM, CSV + PDF export
            Route::prefix('reports/marketing')->name('reports.marketing.')->group(function () {
                Route::get('/', [MarketingReportController::class, 'show'])->middleware('throttle:60,1')->name('show');
                Route::get('/campaign-leads', [MarketingReportController::class, 'campaignLeads'])->middleware('throttle:60,1')->name('campaign-leads');
                Route::get('/export', [MarketingReportController::class, 'export'])->middleware(['throttle:10,1', 'feature:reports_export,any'])->name('export');
            });

            // Free assets + templates library (Step 32) — assets.view / assets.upload / assets.manage
            Route::prefix('assets')->name('assets.')->middleware('feature:design_editor')->group(function () {
                Route::get('/library', [AssetLibraryController::class, 'library'])->name('library');
                Route::get('/library/{asset}/file', [AssetLibraryController::class, 'libraryFile'])->name('library.file');
                Route::get('/stock/search', [AssetLibraryController::class, 'stockSearch'])->middleware('throttle:30,1')->name('stock.search');
                Route::post('/stock', [AssetLibraryController::class, 'stockSave'])->middleware('throttle:30,1')->name('stock.save');
                Route::get('/mine', [AssetLibraryController::class, 'index'])->name('mine.index');
                Route::post('/mine', [AssetLibraryController::class, 'store'])->middleware('throttle:30,1')->name('mine.store');
                Route::post('/mine/designs', [AssetLibraryController::class, 'storeDesign'])->middleware('throttle:30,1')->name('mine.designs');
                Route::patch('/mine/{asset}', [AssetLibraryController::class, 'update'])->name('mine.update');
                Route::post('/mine/{asset}/approve', [AssetLibraryController::class, 'approve'])->name('mine.approve');
                Route::post('/mine/{asset}/disable', [AssetLibraryController::class, 'disable'])->name('mine.disable');
                Route::delete('/mine/{asset}', [AssetLibraryController::class, 'destroy'])->name('mine.destroy');
                Route::get('/mine/{asset}/file', [AssetLibraryController::class, 'file'])->name('mine.file');
            });
            // Image Template Editor (Step 33) — editable designs (assets.view / assets.upload)
            Route::prefix('designs')->name('designs.')->middleware('feature:design_editor')->group(function () {
                Route::get('/', [DesignController::class, 'index'])->name('index');
                Route::get('/fonts', [DesignController::class, 'fonts'])->name('fonts');
                Route::post('/', [DesignController::class, 'store'])->middleware('throttle:30,1')->name('store');
                Route::get('/{design}', [DesignController::class, 'show'])->name('show');
                Route::post('/{design}', [DesignController::class, 'update'])->middleware('throttle:60,1')->name('update');
                Route::post('/{design}/duplicate', [DesignController::class, 'duplicate'])->middleware('throttle:30,1')->name('duplicate');
                Route::delete('/{design}', [DesignController::class, 'destroy'])->name('destroy');
                Route::get('/{design}/thumbnail', [DesignController::class, 'thumbnail'])->name('thumbnail');
                Route::post('/{design}/assets', [DesignController::class, 'exportToAssets'])->middleware('throttle:30,1')->name('assets');
            });

            // export/import पहले — वरना "export" को {contact} ID समझ लिया जाता
            Route::get('/contacts/export', [ContactController::class, 'export'])
                ->middleware('throttle:10,1')
                ->name('contacts.export');
            Route::post('/contacts/import', [ContactController::class, 'import'])
                ->middleware('throttle:10,1')
                ->name('contacts.import');
            Route::get('/contacts/{contact}/activities', [ContactController::class, 'activities'])->name('contacts.activities');
            Route::apiResource('contacts', ContactController::class);
            // Leads — export पहले (वरना "export" को {lead} ID समझ लिया जाता)
            Route::get('/lead-sources/report', [LeadSourceController::class, 'report'])->name('lead-sources.report');
            Route::apiResource('lead-sources', LeadSourceController::class)->except('show');
            Route::get('/leads/export', [LeadController::class, 'export'])
                ->middleware('throttle:10,1')
                ->name('leads.export');
            Route::post('/leads/{lead}/assign', [LeadController::class, 'assign'])->name('leads.assign');
            Route::post('/leads/{lead}/convert', [LeadController::class, 'convert'])->name('leads.convert');
            Route::get('/leads/{lead}/activities', [LeadController::class, 'activities'])->name('leads.activities');
            Route::apiResource('leads.notes', LeadNoteController::class)->except('show')->scoped();
            Route::apiResource('leads', LeadController::class);

            // Tasks & follow-ups (Step 17)
            Route::apiResource('tasks', TaskController::class);

            // Billing — plan, usage, payment requests (docs/BILLING.md); permissions controller में
            Route::prefix('billing')->name('billing.')->group(function () {
                Route::get('/', [BillingController::class, 'show'])->name('show');
                Route::post('/quote', [BillingController::class, 'quote'])->middleware('throttle:60,1')->name('quote');
                Route::post('/change', [BillingController::class, 'change'])->middleware('throttle:10,1')->name('change');
                Route::delete('/scheduled-change', [BillingController::class, 'cancelScheduled'])->name('scheduled.cancel');
                Route::post('/orders/{order}/cancel', [BillingController::class, 'cancelOrder'])->name('orders.cancel');
                // Online (UPI) payment — WebsikhPay; paid सिर्फ़ gateway की status API से
                Route::post('/orders/{order}/pay', [BillingController::class, 'pay'])->middleware('throttle:10,1')->name('orders.pay');
                Route::post('/orders/{order}/verify', [BillingController::class, 'verifyPayment'])->middleware('throttle:30,1')->name('orders.verify');
                Route::get('/invoices/{invoice}/pdf', [BillingController::class, 'invoicePdf'])->middleware('throttle:30,1')->name('invoices.pdf');
            });

            // Team Management — members, invites, custom roles (हर action पर permission + owner/self/escalation guard)
            Route::prefix('team')->name('team.')->group(function () {
                Route::get('/', [TeamController::class, 'index'])->name('index');
                Route::patch('/members/{user}', [TeamController::class, 'update'])->name('members.update');
                Route::delete('/members/{user}', [TeamController::class, 'destroy'])->name('members.destroy');
                Route::post('/invitations', [TeamController::class, 'invite'])->middleware('throttle:30,1')->name('invitations.store');
                Route::post('/invitations/{invitation}/resend', [TeamController::class, 'resend'])->middleware('throttle:30,1')->name('invitations.resend');
                Route::delete('/invitations/{invitation}', [TeamController::class, 'cancel'])->name('invitations.destroy');
                Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
                Route::post('/roles', [RoleController::class, 'store'])->middleware('feature:custom_roles')->name('roles.store');
                Route::put('/roles/{role}', [RoleController::class, 'update'])->whereNumber('role')->middleware('feature:custom_roles')->name('roles.update');
                Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->whereNumber('role')->name('roles.destroy');
            });
            // WhatsApp Cloud API connection (whatsapp.view / whatsapp.manage)
            Route::post('/whatsapp-accounts', [WhatsappAccountController::class, 'store'])->middleware('throttle:10,1')->name('whatsapp-accounts.store');
            Route::post('/whatsapp-accounts/signup', [WhatsappAccountController::class, 'signup'])->middleware('throttle:10,1')->name('whatsapp-accounts.signup');
            Route::post('/whatsapp-accounts/{whatsappAccount}/reconnect', [WhatsappAccountController::class, 'reconnect'])->middleware('throttle:10,1')->name('whatsapp-accounts.reconnect');
            Route::post('/whatsapp-accounts/{whatsappAccount}/health-check', [WhatsappAccountController::class, 'healthCheck'])->middleware('throttle:10,1')->name('whatsapp-accounts.health-check');
            Route::get('/whatsapp-accounts/{whatsappAccount}/logs', [WhatsappAccountController::class, 'logs'])->name('whatsapp-accounts.logs');
            Route::post('/whatsapp-numbers/{whatsappNumber}/register', [WhatsappAccountController::class, 'registerNumber'])->middleware('throttle:5,1')->name('whatsapp-numbers.register');
            Route::get('/whatsapp-webhook-events', [WhatsappWebhookEventController::class, 'index'])->name('whatsapp-webhook-events.index');
            Route::post('/whatsapp-webhook-events/{id}/retry', [WhatsappWebhookEventController::class, 'retry'])->whereNumber('id')->middleware('throttle:20,1')->name('whatsapp-webhook-events.retry');
            Route::post('/whatsapp-numbers/{whatsappNumber}/default', [WhatsappAccountController::class, 'makeDefault'])->name('whatsapp-numbers.default');
            Route::apiResource('whatsapp-accounts', WhatsappAccountController::class)->only(['index', 'show', 'destroy'])->parameters(['whatsapp-accounts' => 'whatsappAccount']);
            Route::apiResource('conversations', ConversationController::class)->only(['index', 'show']);
            // Facebook Lead Ads (integrations.manage) — show से पहले, ताकि "facebook" को {integration} न समझा जाए
            // YouTube lead tracking
            Route::prefix('youtube')->name('youtube.')->middleware('feature:integrations')->group(function () {
                Route::get('/', [YouTubeController::class, 'index'])->name('index');
                Route::post('/connect', [YouTubeController::class, 'connect'])->middleware('throttle:20,1')->name('connect');
                Route::post('/callback', [YouTubeController::class, 'callback'])->middleware('throttle:20,1')->name('callback');
                Route::get('/channels/{channel}/analytics', [YouTubeController::class, 'analytics'])->middleware('throttle:30,1')->name('analytics');
                Route::get('/channels/{channel}/videos', [YouTubeController::class, 'videos'])->middleware('throttle:30,1')->name('videos');
                Route::post('/channels/{channel}/sync', [YouTubeController::class, 'sync'])->middleware('throttle:10,1')->name('sync');
                Route::delete('/channels/{channel}', [YouTubeController::class, 'destroy'])->name('destroy');
            });
            Route::get('/tracking-links/campaigns', [TrackingLinkController::class, 'campaigns'])->name('tracking-links.campaigns');
            Route::apiResource('tracking-links', TrackingLinkController::class)->parameters(['tracking-links' => 'link']);
            Route::post('/website-forms/{form}/rotate-key', [WebsiteFormController::class, 'rotateKey'])->name('website-forms.rotate-key');
            Route::apiResource('website-forms', WebsiteFormController::class)->parameters(['website-forms' => 'form'])->except('show');

            // Instagram accounts (integrations.manage)
            Route::prefix('integrations/instagram')->name('integrations.instagram.')->middleware('feature:integrations')->group(function () {
                Route::get('/', [InstagramController::class, 'index'])->name('index');
                Route::post('/connect', [InstagramController::class, 'connect'])->middleware('throttle:20,1')->name('connect');
                Route::post('/callback', [InstagramController::class, 'callback'])->middleware('throttle:20,1')->name('callback');
                Route::post('/accounts/{account}/check', [InstagramController::class, 'check'])->middleware('throttle:10,1')->name('check');
                Route::post('/accounts/{account}/subscribe', [InstagramController::class, 'subscribe'])->middleware('throttle:10,1')->name('subscribe');
                Route::patch('/accounts/{account}', [InstagramController::class, 'update'])->name('update');
                Route::delete('/accounts/{account}', [InstagramController::class, 'destroy'])->name('destroy');
            });

            // Instagram DMs (inbox.* permissions)
            // WhatsApp campaigns — campaigns.view / create / send
            Route::prefix('campaigns')->name('campaigns.')->middleware('feature:campaigns')->group(function () {
                Route::get('/', [CampaignController::class, 'index'])->name('index');
                Route::get('/options', [CampaignController::class, 'options'])->name('options');
                Route::post('/preview', [CampaignController::class, 'preview'])->middleware('throttle:30,1')->name('preview');
                Route::post('/', [CampaignController::class, 'store'])->middleware('throttle:30,1')->name('store');
                Route::get('/{campaign}', [CampaignController::class, 'show'])->name('show');
                Route::put('/{campaign}', [CampaignController::class, 'update'])->name('update');
                Route::get('/{campaign}/recipients', [CampaignController::class, 'recipients'])->name('recipients');
                Route::post('/{campaign}/schedule', [CampaignController::class, 'schedule'])->middleware('throttle:20,1')->name('schedule');
                Route::post('/{campaign}/unschedule', [CampaignController::class, 'unschedule'])->name('unschedule');
                Route::post('/{campaign}/pause', [CampaignController::class, 'pause'])->name('pause');
                Route::post('/{campaign}/resume', [CampaignController::class, 'resume'])->name('resume');
                Route::post('/{campaign}/cancel', [CampaignController::class, 'cancel'])->name('cancel');
                Route::delete('/{campaign}', [CampaignController::class, 'destroy'])->name('destroy');
            });

            // Contact lists (campaign audience) — contacts.view / contacts.update
            Route::prefix('contact-lists')->name('contact-lists.')->group(function () {
                Route::get('/', [ContactListController::class, 'index'])->name('index');
                Route::post('/', [ContactListController::class, 'store'])->name('store');
                Route::put('/{contactList}', [ContactListController::class, 'update'])->name('update');
                Route::delete('/{contactList}', [ContactListController::class, 'destroy'])->name('destroy');
                Route::get('/{contactList}/members', [ContactListController::class, 'members'])->name('members');
                Route::post('/{contactList}/members', [ContactListController::class, 'addMembers'])->name('members.store');
                Route::delete('/{contactList}/members', [ContactListController::class, 'removeMembers'])->name('members.destroy');
                Route::post('/{contactList}/opt-in', [ContactListController::class, 'optIn'])->middleware('throttle:20,1')->name('opt-in');
            });

            // WhatsApp Automations (rule-based) — automations.view / automations.manage
            Route::prefix('automations')->name('automations.')->middleware('feature:automation')->group(function () {
                Route::get('/', [AutomationController::class, 'index'])->name('index');
                Route::get('/logs', [AutomationController::class, 'logs'])->name('logs');
                Route::post('/', [AutomationController::class, 'store'])->middleware('throttle:30,1')->name('store');
                Route::get('/{automation}', [AutomationController::class, 'show'])->name('show');
                Route::put('/{automation}', [AutomationController::class, 'update'])->name('update');
                Route::patch('/{automation}/status', [AutomationController::class, 'setStatus'])->name('status');
                Route::delete('/{automation}', [AutomationController::class, 'destroy'])->name('destroy');
            });

            // WhatsApp Inbox — messages भेजना / history / media (inbox.* permissions)
            Route::prefix('whatsapp')->name('whatsapp.')->group(function () {
                Route::get('/conversations', [WhatsAppInboxController::class, 'index'])->name('conversations.index');
                Route::post('/conversations', [WhatsAppInboxController::class, 'start'])->middleware('throttle:30,1')->name('conversations.start');
                Route::post('/conversations/{conversation}/template', [WhatsAppInboxController::class, 'sendTemplate'])->middleware('throttle:60,1')->name('conversations.template');
                Route::patch('/conversations/{conversation}/assignment', [WhatsAppInboxController::class, 'assign'])->name('conversations.assign');
                Route::get('/conversations/{conversation}/notes', [WhatsAppInboxController::class, 'notes'])->name('conversations.notes');
                Route::post('/conversations/{conversation}/notes', [WhatsAppInboxController::class, 'addNote'])->middleware('throttle:60,1')->name('conversations.notes.store');
                Route::delete('/conversations/{conversation}/notes/{note}', [WhatsAppInboxController::class, 'deleteNote'])->name('conversations.notes.destroy');
                Route::get('/conversations/{conversation}', [WhatsAppInboxController::class, 'show'])->name('conversations.show');
                Route::patch('/conversations/{conversation}', [WhatsAppInboxController::class, 'update'])->name('conversations.update');
                Route::post('/conversations/{conversation}/messages', [WhatsAppInboxController::class, 'send'])->middleware('throttle:60,1')->name('conversations.send');
                // Message templates (Meta review / status)
                Route::get('/templates', [WhatsappTemplateController::class, 'index'])->name('templates.index');
                Route::get('/templates/sendable', [WhatsappTemplateController::class, 'sendable'])->name('templates.sendable');
                Route::post('/templates/sync', [WhatsappTemplateController::class, 'sync'])->middleware('throttle:10,1')->name('templates.sync');
                Route::post('/templates', [WhatsappTemplateController::class, 'store'])->middleware('throttle:20,1')->name('templates.store');
                Route::delete('/templates/{template}', [WhatsappTemplateController::class, 'destroy'])->name('templates.destroy');
                Route::get('/messages/{message}/media', [WhatsAppInboxController::class, 'media'])->whereNumber('message')->name('messages.media');
            });

            Route::prefix('instagram/conversations')->name('instagram.conversations.')->middleware('feature:integrations')->group(function () {
                Route::get('/', [InstagramConversationController::class, 'index'])->name('index');
                Route::get('/{conversation}', [InstagramConversationController::class, 'show'])->name('show');
                Route::patch('/{conversation}', [InstagramConversationController::class, 'update'])->name('update');
                Route::post('/{conversation}/messages', [InstagramConversationController::class, 'reply'])->middleware('throttle:60,1')->name('reply');
            });

            Route::prefix('integrations/facebook')->name('integrations.facebook.')->middleware('feature:integrations')->group(function () {
                Route::get('/', [FacebookLeadAdsController::class, 'show'])->name('show');
                Route::delete('/', [FacebookLeadAdsController::class, 'disconnect'])->name('disconnect');
                Route::post('/connect', [FacebookLeadAdsController::class, 'connect'])->middleware('throttle:20,1')->name('connect');
                Route::post('/callback', [FacebookLeadAdsController::class, 'callback'])->middleware('throttle:20,1')->name('callback');
                Route::post('/check', [FacebookLeadAdsController::class, 'check'])->middleware('throttle:10,1')->name('check');
                Route::post('/pages/{page}/subscribe', [FacebookLeadAdsController::class, 'subscribe'])->name('pages.subscribe');
                Route::delete('/pages/{page}/subscribe', [FacebookLeadAdsController::class, 'unsubscribe'])->name('pages.unsubscribe');
                Route::post('/pages/{page}/forms/sync', [FacebookLeadAdsController::class, 'syncForms'])->middleware('throttle:20,1')->name('pages.forms.sync');
                Route::patch('/forms/{form}', [FacebookLeadAdsController::class, 'updateForm'])->name('forms.update');
                Route::post('/forms/{form}/import', [FacebookLeadAdsController::class, 'importForm'])->middleware('throttle:10,1')->name('forms.import');
            });
            Route::apiResource('integrations', IntegrationController::class)->only(['index', 'show']);
        });
    });

    // GET /api/v1/platform → public platform settings (नाम, registration खुला है?)
    Route::get('/platform', PlatformController::class)->name('platform');

    /*
    | Super Admin Panel — सिर्फ़ is_super_admin users (super.admin middleware → बाकी सबको 403)
    | Super admin किसी tenant का member नहीं; platform mode में सारे businesses का data।
    */
    Route::prefix('admin')->name('admin.')->group(function () {
        Route::post('/auth/login', [AdminAuthController::class, 'login'])
            ->middleware('throttle:login')
            ->name('login');
        Route::post('/auth/two-factor', [AdminAuthController::class, 'twoFactor'])
            ->middleware('throttle:10,1')
            ->name('two-factor');

        Route::middleware(['auth:sanctum', 'super.admin', 'throttle:120,1'])->group(function () {
            Route::get('/me', [AdminAuthController::class, 'me'])->name('me');

            // अपना 2FA (2FA ज़रूरी होने पर भी ये routes खुले — setup के लिए)
            Route::get('/security', [SecurityController::class, 'show'])->name('security.show');
            Route::post('/security/two-factor', [SecurityController::class, 'start'])->middleware('throttle:10,1')->name('security.two-factor.start');
            Route::post('/security/two-factor/confirm', [SecurityController::class, 'confirm'])->middleware('throttle:10,1')->name('security.two-factor.confirm');
            Route::post('/security/two-factor/recovery-codes', [SecurityController::class, 'recoveryCodes'])->middleware('throttle:10,1')->name('security.two-factor.recovery-codes');
            Route::delete('/security/two-factor', [SecurityController::class, 'disable'])->middleware('throttle:10,1')->name('security.two-factor.disable');
            Route::get('/dashboard', AdminDashboardController::class)->name('dashboard');

            Route::get('/tenants', [AdminTenantController::class, 'index'])->name('tenants.index');
            Route::get('/tenants/{tenant}', [AdminTenantController::class, 'show'])->name('tenants.show');
            Route::patch('/tenants/{tenant}/status', [AdminTenantController::class, 'updateStatus'])->name('tenants.status');
            Route::patch('/tenants/{tenant}/subscription', [AdminTenantController::class, 'updateSubscription'])->name('tenants.subscription');
            Route::post('/tenants/{tenant}/extend-trial', [BillingOrderController::class, 'extendTrial'])->name('tenants.extend-trial');

            // Payment requests — असली payment मिलने पर confirm (docs/BILLING.md)
            Route::get('/billing/orders', [BillingOrderController::class, 'index'])->name('billing.orders.index');
            Route::post('/billing/orders/{order}/mark-paid', [BillingOrderController::class, 'markPaid'])->middleware('throttle:30,1')->name('billing.orders.paid');
            Route::post('/billing/orders/{order}/cancel', [BillingOrderController::class, 'cancel'])->name('billing.orders.cancel');
            // Payments (gateway + manual), refund tracking, invoices
            Route::get('/billing/payments', [BillingPaymentController::class, 'index'])->name('billing.payments.index');
            Route::post('/billing/payments/{payment}/refund', [BillingPaymentController::class, 'refund'])->middleware('throttle:30,1')->name('billing.payments.refund');
            Route::get('/billing/invoices/{invoice}/pdf', [BillingPaymentController::class, 'invoicePdf'])->name('billing.invoices.pdf');

            Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
            Route::patch('/users/{user}/status', [AdminUserController::class, 'updateStatus'])->name('users.status');

            Route::get('/plans', [AdminPlanController::class, 'index'])->name('plans.index');
            Route::post('/plans', [AdminPlanController::class, 'store'])->name('plans.store');
            Route::patch('/plans/{plan}', [AdminPlanController::class, 'update'])->name('plans.update');

            Route::get('/settings', [AdminSettingController::class, 'show'])->name('settings.show');
            Route::put('/settings', [AdminSettingController::class, 'update'])->name('settings.update');

            Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])->name('audit-logs.index');

            // Subscriptions, payment reports, WhatsApp status, system monitoring (docs/SUPER-ADMIN.md)
            Route::get('/subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
            Route::get('/reports/payments', [PaymentReportController::class, 'show'])->name('reports.payments');
            Route::get('/reports/payments/export', [PaymentReportController::class, 'export'])->middleware('throttle:10,1')->name('reports.payments.export');
            Route::get('/whatsapp', [WhatsappStatusController::class, 'index'])->name('whatsapp.index');
            Route::get('/system', [SystemMonitorController::class, 'overview'])->name('system.overview');
            Route::get('/system/logs', [SystemMonitorController::class, 'logs'])->name('system.logs');
            Route::get('/system/failed-jobs', [SystemMonitorController::class, 'failedJobs'])->name('system.failed-jobs');
            Route::post('/system/failed-jobs/{uuid}/retry', [SystemMonitorController::class, 'retryJob'])->middleware('throttle:30,1')->name('system.failed-jobs.retry');
            Route::delete('/system/failed-jobs/{uuid}', [SystemMonitorController::class, 'forgetJob'])->middleware('throttle:30,1')->name('system.failed-jobs.forget');

            Route::get('/asset-sources', [AdminAssetLibraryController::class, 'sources'])->name('asset-sources.index');
            Route::patch('/asset-sources/{source:key}', [AdminAssetLibraryController::class, 'updateSource'])->name('asset-sources.update');
            Route::get('/library-assets', [AdminAssetLibraryController::class, 'index'])->name('library-assets.index');
            Route::post('/library-assets', [AdminAssetLibraryController::class, 'store'])->name('library-assets.store');
            Route::post('/library-assets/{asset}/approve', [AdminAssetLibraryController::class, 'approve'])->name('library-assets.approve');
            Route::post('/library-assets/{asset}/disable', [AdminAssetLibraryController::class, 'disable'])->name('library-assets.disable');
            Route::delete('/library-assets/{asset}', [AdminAssetLibraryController::class, 'destroy'])->name('library-assets.destroy');
            Route::get('/library-assets/{asset}/file', [AdminAssetLibraryController::class, 'file'])->name('library-assets.file');
        });
    });

    // GET /api/v1/user → (पुराना) login user — auth/me इस्तेमाल करें
    Route::get('/user', [SessionController::class, 'me'])
        ->middleware('auth:sanctum')
        ->name('user');
});
