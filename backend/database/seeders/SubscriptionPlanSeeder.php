<?php

namespace Database\Seeders;

use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

/**
 * Pricing plans (INR) — Free / Basic / Pro / Enterprise (docs/BILLING.md)।
 * Limit NULL = unlimited। Feature keys: config/billing.php।
 *
 * दोबारा चलाने पर: नया plan बनता है, पर Super Admin के बदले हुए कीमत / limits / features नहीं बदलते।
 * पुराने plans (Starter / Growth): inactive (नए customers को नहीं दिखते), मौजूदा subscribers के पास रहते हैं;
 * उनके पुराने feature keys नए keys में बदले जाते हैं ताकि उनकी कोई सुविधा बंद न हो।
 */
class SubscriptionPlanSeeder extends Seeder
{
    private const ALL_OFF = [
        'campaigns' => false, 'automation' => false, 'integrations' => false,
        'design_editor' => false, 'reports_export' => false, 'custom_roles' => false,
    ];

    public function run(): void
    {
        $plans = [
            [
                'slug' => 'free',
                'name' => 'Free',
                'description' => 'Try the WhatsApp inbox, contacts and leads with one user',
                'price_monthly' => 0,
                'price_yearly' => 0,
                'trial_days' => 0,
                'max_users' => 1,
                'max_whatsapp_numbers' => 1,
                'max_contacts' => 500,
                'max_leads' => 250,
                'max_campaigns_per_month' => 0,
                'features' => self::ALL_OFF,
                'sort_order' => 0,
            ],
            [
                'slug' => 'basic',
                'name' => 'Basic',
                'description' => 'For small businesses starting with WhatsApp campaigns',
                'price_monthly' => 999,
                'price_yearly' => 9990,
                'trial_days' => 14,
                'max_users' => 3,
                'max_whatsapp_numbers' => 1,
                'max_contacts' => 5000,
                'max_leads' => 2500,
                'max_campaigns_per_month' => 10,
                'features' => ['campaigns' => true, 'design_editor' => true] + self::ALL_OFF,
                'sort_order' => 1,
            ],
            [
                'slug' => 'pro',
                'name' => 'Pro',
                'description' => 'For growing teams with automation and lead integrations',
                'price_monthly' => 2999,
                'price_yearly' => 29990,
                'trial_days' => 14,
                'max_users' => 10,
                'max_whatsapp_numbers' => 3,
                'max_contacts' => 50000,
                'max_leads' => 25000,
                'max_campaigns_per_month' => 50,
                'features' => array_map(fn () => true, self::ALL_OFF),
                'sort_order' => 2,
            ],
            [
                'slug' => 'enterprise',
                'name' => 'Enterprise',
                'description' => 'For large teams that need high limits on every channel',
                'price_monthly' => 7999,
                'price_yearly' => 79990,
                'trial_days' => 14,
                'max_users' => 50,
                'max_whatsapp_numbers' => 10,
                'max_contacts' => null,
                'max_leads' => null,
                'max_campaigns_per_month' => null,
                'features' => array_map(fn () => true, self::ALL_OFF),
                'sort_order' => 3,
            ],
        ];

        foreach ($plans as $plan) {
            $existing = SubscriptionPlan::query()->where('slug', $plan['slug'])->first();
            if (! $existing) {
                SubscriptionPlan::query()->create($plan + ['currency' => 'INR', 'is_active' => true]);

                continue;
            }
            // पहले से है (पुराना seed / admin ने बदला) — सिर्फ़ पुराने feature keys migrate
            $existing->forceFill(['features' => $this->migrateFeatures($existing->features ?? [])])->save();
        }

        // Legacy plans — नए signups को नहीं, मौजूदा subscribers के लिए features migrate
        SubscriptionPlan::query()->whereIn('slug', ['starter', 'growth'])->get()
            ->each(fn (SubscriptionPlan $p) => $p->forceFill([
                'is_active' => false,
                'features' => $this->migrateFeatures($p->features ?? []),
            ])->save());
    }

    /**
     * पुराने keys (team_inbox, chatbot, api_access …) → नए keys।
     * पहले से नए keys हों तो वैसे ही रहते हैं।
     */
    private function migrateFeatures(array $old): array
    {
        $legacy = array_intersect_key($old, ['team_inbox' => 1, 'chatbot' => 1, 'api_access' => 1]) !== [];
        if (! $legacy) {
            return array_map('boolval', array_intersect_key($old, self::ALL_OFF)) + self::ALL_OFF;
        }

        return [
            'campaigns' => (bool) ($old['campaigns'] ?? false),
            'automation' => (bool) ($old['automation'] ?? $old['chatbot'] ?? false),
            'integrations' => (bool) ($old['integrations'] ?? false),
            'design_editor' => (bool) ($old['design_editor'] ?? $old['campaigns'] ?? false),
            'reports_export' => (bool) ($old['reports_export'] ?? $old['integrations'] ?? false),
            'custom_roles' => (bool) ($old['custom_roles'] ?? false),
        ];
    }
}
