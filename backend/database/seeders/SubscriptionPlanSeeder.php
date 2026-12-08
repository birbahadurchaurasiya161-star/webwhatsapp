<?php

namespace Database\Seeders;

use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

/**
 * Pricing plans (INR)। कीमतें/limits बाद में Super Admin panel से बदल सकेंगे।
 * Limit NULL = unlimited।
 */
class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'slug' => 'starter',
                'name' => 'Starter',
                'description' => 'For small businesses getting started on WhatsApp',
                'price_monthly' => 999,
                'price_yearly' => 9990,
                'max_users' => 3,
                'max_contacts' => 5000,
                'max_whatsapp_numbers' => 1,
                'max_campaigns_per_month' => 10,
                'features' => ['team_inbox' => true, 'campaigns' => true, 'chatbot' => false, 'api_access' => false, 'custom_roles' => false, 'integrations' => false],
                'sort_order' => 1,
            ],
            [
                'slug' => 'growth',
                'name' => 'Growth',
                'description' => 'For growing teams that run regular campaigns',
                'price_monthly' => 2499,
                'price_yearly' => 24990,
                'max_users' => 10,
                'max_contacts' => 50000,
                'max_whatsapp_numbers' => 2,
                'max_campaigns_per_month' => 50,
                'features' => ['team_inbox' => true, 'campaigns' => true, 'chatbot' => true, 'api_access' => false, 'custom_roles' => false, 'integrations' => true],
                'sort_order' => 2,
            ],
            [
                'slug' => 'pro',
                'name' => 'Pro',
                'description' => 'For large teams with automation and API needs',
                'price_monthly' => 4999,
                'price_yearly' => 49990,
                'max_users' => 25,
                'max_contacts' => 200000,
                'max_whatsapp_numbers' => 5,
                'max_campaigns_per_month' => null,
                'features' => ['team_inbox' => true, 'campaigns' => true, 'chatbot' => true, 'api_access' => true, 'custom_roles' => true, 'integrations' => true],
                'sort_order' => 3,
            ],
        ];

        foreach ($plans as $plan) {
            SubscriptionPlan::updateOrCreate(
                ['slug' => $plan['slug']],
                $plan + ['currency' => 'INR', 'trial_days' => 14, 'is_active' => true],
            );
        }
    }
}
