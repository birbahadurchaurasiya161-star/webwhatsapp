<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\WhatsApp\ProviderRegistry;
use App\Services\WhatsApp\WhatsAppApiLogger;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // हर request/job के लिए एक ही CurrentTenant object (request ख़त्म → साफ़)
        $this->app->scoped(CurrentTenant::class);
        $this->app->scoped(TenantPermissions::class);
        // Plan / limits / features — per request cache (docs/BILLING.md)
        $this->app->scoped(Entitlements::class);
        // WhatsApp provider (Meta Cloud / future BSP) — account->provider से implementation
        $this->app->scoped(ProviderRegistry::class);
        $this->app->scoped(WhatsAppApiLogger::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Proxy के पीछे असली client IP / https (config से, ताकि config:cache में भी काम करे)
        $proxies = trim((string) config('saas.trusted_proxies'));
        if ($proxies !== '') {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // Development में गलतियाँ जल्दी पकड़ना:
        // - relationship बिना eager-load के loop में (N+1 queries) → error
        // - fillable में न होने वाला field भरने की कोशिश → error (चुपचाप ignore नहीं)
        // - model में मौजूद न होने वाला attribute पढ़ना → error
        Model::shouldBeStrict(! $this->app->isProduction());

        $this->configurePasswords();
        $this->configureEmailVerification();
        $this->configurePasswordReset();
        $this->configureRateLimits();
        $this->warnAboutFakeMailerInProduction();
    }

    /**
     * Reset link React app पर खुले:
     *   http://localhost:5173/reset-password/{token}?email=ravi%40shop.test
     * React token + email + नया password backend को भेजता है।
     */
    private function configurePasswordReset(): void
    {
        $resetUrl = fn (User $user, string $token): string => config('saas.frontend_url')
            .'/reset-password/'.$token
            .'?email='.rawurlencode($user->getEmailForPasswordReset());

        ResetPassword::createUrlUsing($resetUrl);

        ResetPassword::toMailUsing(function (User $user, string $token) use ($resetUrl): MailMessage {
            $expires = config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

            return (new MailMessage)
                ->subject('Reset your password — '.config('app.name'))
                ->greeting("Hi {$user->name},")
                ->line('We received a request to reset the password for your '.config('app.name').' account.')
                ->action('Reset password', $resetUrl($user, $token))
                ->line("This link expires in {$expires} minutes and can be used only once.")
                ->line('If you did not request a password reset, you can safely ignore this email — your password will not change.');
        });
    }

    /**
     * Production में "log" या "array" mailer = emails असल में जाते ही नहीं (सिर्फ़ file/memory में)।
     * यह गलती deploy के समय चुपचाप न रह जाए: critical log + /api/v1/health में "mail: fail"।
     */
    private function warnAboutFakeMailerInProduction(): void
    {
        if ($this->app->isProduction() && in_array(config('mail.default'), ['log', 'array'], true)) {
            Log::critical('MAIL_MAILER is "'.config('mail.default').'" in production — emails (password reset, verification) are NOT being delivered.');
        }
    }

    /**
     * पूरे app का password नियम: कम-से-कम 8 अक्षर, छोटे+बड़े अक्षर, अंक।
     * Production में "uncompromised" भी: haveibeenpwned.com की लीक-list वाला password मना
     * (सिर्फ़ hash के पहले 5 अक्षर भेजे जाते हैं, password कभी नहीं)।
     */
    private function configurePasswords(): void
    {
        Password::defaults(function () {
            $rule = Password::min(8)->max(72)->letters()->mixedCase()->numbers();

            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });
    }

    /**
     * Verification email का link React app पर खुले:
     *   http://localhost:5173/verify-email/{ulid}/{hash}?expires=…&signature=…
     * React वही path + query backend API को भेजता है, जहाँ Laravel signature जाँचता है।
     * (URL में user की numeric id नहीं, ulid जाता है)
     */
    private function configureEmailVerification(): void
    {
        VerifyEmail::createUrlUsing(function (User $user): string {
            $apiUrl = URL::temporarySignedRoute(
                'api.v1.auth.verification.verify',
                now()->addMinutes(config('saas.verification_link_expires')),
                ['user' => $user->ulid, 'hash' => sha1($user->getEmailForVerification())],
                absolute: false,   // signature सिर्फ़ path+query पर — localhost / 127.0.0.1 का फ़र्क न पड़े
            );

            $parts = parse_url($apiUrl);
            $path = str_replace('/api/v1/auth/email/verify', '', $parts['path']);

            return config('saas.frontend_url').'/verify-email'.$path.'?'.$parts['query'];
        });

        VerifyEmail::toMailUsing(fn (User $user, string $url) => (new MailMessage)
            ->subject('Verify your email — '.config('app.name'))
            ->greeting("Hi {$user->name},")
            ->line('Welcome to '.config('app.name').'! Please confirm your email address to activate your workspace.')
            ->action('Verify email address', $url)
            ->line('This link expires in '.config('saas.verification_link_expires').' minutes.')
            ->line('If you did not create an account, no further action is required.'));
    }

    /**
     * Spam/brute-force रोकना:
     * - register: एक IP से 5 प्रति मिनट
     * - verification email दोबारा भेजना: एक user 6 प्रति मिनट
     */
    private function configureRateLimits(): void
    {
        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        // Login: एक IP से 10 requests/मिनट (email+IP वाला 5-कोशिश lock LoginRequest में अलग से)
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Forgot password: एक IP से 5/मिनट और एक email पर 3/मिनट (inbox spam रोकना)
        RateLimiter::for('password-email', fn (Request $request) => [
            Limit::perMinute(5)->by('ip:'.$request->ip()),
            Limit::perMinute(3)->by('email:'.Str::lower((string) $request->input('email'))),
        ]);

        // Reset form / link जाँच: token अंदाज़ा लगाने (brute force) से बचाव
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Team invite link (देखना / accept): token अंदाज़ा लगाने से बचाव
        // Meta webhooks (एक app — सारे tenants): काफ़ी ऊँची सीमा, सिर्फ़ बाढ़ से बचाव
        RateLimiter::for('meta-webhook', fn (Request $request) => Limit::perMinute(1200)->by($request->ip()));

        // WebsikhPay callback: har call par gateway API hit hoti hai — ek IP se 60/min
        RateLimiter::for('websikhpay-webhook', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        // Public website forms: एक IP से 10/min, एक form पर 300/hour (spam बाढ़ से बचाव)
        RateLimiter::for('public-form', fn (Request $request) => [
            Limit::perMinute(10)->by('pf:'.$request->ip().':'.$request->route('key')),
            Limit::perHour(300)->by('pf:'.$request->route('key')),
        ]);
        // Tracking link clicks: एक IP से 120/min
        RateLimiter::for('tracking-click', fn (Request $request) => Limit::perMinute(120)->by('tc:'.$request->ip()));

        RateLimiter::for('invitation', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));

        RateLimiter::for('verification-notification', fn (Request $request) => Limit::perMinute(6)
            ->by($request->user()?->id ?: $request->ip()));
    }
}
