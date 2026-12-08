<?php

namespace App\Providers;

use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Development में गलतियाँ जल्दी पकड़ना:
        // - relationship बिना eager-load के loop में (N+1 queries) → error
        // - fillable में न होने वाला field भरने की कोशिश → error (चुपचाप ignore नहीं)
        // - model में मौजूद न होने वाला attribute पढ़ना → error
        Model::shouldBeStrict(! $this->app->isProduction());

        $this->configurePasswords();
        $this->configureEmailVerification();
        $this->configureRateLimits();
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

        RateLimiter::for('verification-notification', fn (Request $request) => Limit::perMinute(6)
            ->by($request->user()?->id ?: $request->ip()));
    }
}
