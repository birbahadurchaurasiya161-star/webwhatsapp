<?php

namespace App\Providers;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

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
    }
}
