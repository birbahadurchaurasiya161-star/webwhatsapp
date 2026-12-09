<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Plan management (subscription_plans)
 *
 *  GET   /admin/plans          सारे plans + कितने businesses उस पर हैं
 *  POST  /admin/plans          नया plan
 *  PATCH /admin/plans/{id}     कीमत / limits / features / active बदलना
 *
 * Delete नहीं: पुरानी subscriptions plan से जुड़ी हैं (DB में restrictOnDelete)।
 * Plan हटाना हो तो is_active = false → नए signups/changes में नहीं दिखेगा।
 * कीमत बदलने से मौजूदा subscriptions की amount नहीं बदलती (ख़रीद के समय की कीमत रहती है)।
 */
class PlanController extends Controller
{
    /** @return list<string> feature keys — config/billing.php (docs/BILLING.md) */
    public static function features(): array
    {
        return array_keys(config('billing.features'));
    }

    public function index(): JsonResponse
    {
        $plans = SubscriptionPlan::query()
            ->withCount([
                'subscriptions as active_subscriptions_count' => fn ($q) => $q->whereIn('status', [
                    SubscriptionStatus::Active->value, SubscriptionStatus::Trialing->value,
                ]),
            ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $plans->map(fn (SubscriptionPlan $p) => $this->present($p)),
            'features' => self::features(),
            'feature_labels' => collect(config('billing.features'))->map(fn (array $f) => ['label' => $f[0], 'description' => $f[1]]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $plan = SubscriptionPlan::create($this->validated($request));
        $plan->setAttribute('active_subscriptions_count', 0);

        Audit::record($request, 'admin.plan.created', $plan, null, null, $plan->only(['slug', 'name', 'price_monthly', 'price_yearly']));

        return response()->json(['message' => 'Plan created.', 'data' => $this->present($plan)], 201);
    }

    public function update(Request $request, SubscriptionPlan $plan): JsonResponse
    {
        $data = $this->validated($request, $plan);
        $plan->fill($data);
        $dirty = array_keys($plan->getDirty());
        $old = array_intersect_key($plan->getOriginal(), array_flip($dirty));
        $plan->save();

        if ($dirty) {
            Audit::record($request, 'admin.plan.updated', $plan, null, $old, $plan->only($dirty));
        }

        $plan->loadCount([
            'subscriptions as active_subscriptions_count' => fn ($q) => $q->whereIn('status', [
                SubscriptionStatus::Active->value, SubscriptionStatus::Trialing->value,
            ]),
        ]);

        return response()->json(['message' => 'Plan updated.', 'data' => $this->present($plan)]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?SubscriptionPlan $plan = null): array
    {
        // NULL = unlimited, 0 = शामिल नहीं (जैसे Free में campaigns)
        $limit = ['nullable', 'integer', 'min:0', 'max:100000000'];

        $data = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'slug' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('subscription_plans', 'slug')->ignore($plan)],
            'description' => ['nullable', 'string', 'max:255'],
            'price_monthly' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'price_yearly' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'trial_days' => ['required', 'integer', 'min:0', 'max:90'],
            'max_users' => $limit,
            'max_contacts' => $limit,
            'max_whatsapp_numbers' => $limit,
            'max_campaigns_per_month' => $limit,
            'max_leads' => $limit,
            'features' => ['present', 'array'],
            'features.*' => ['boolean'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000'],
        ], [
            'slug.regex' => 'The slug may only contain lowercase letters, numbers and dashes.',
        ]);

        // सिर्फ़ जाने-पहचाने features (बाकी keys छोड़ दो)
        $data['features'] = collect(self::features())
            ->mapWithKeys(fn (string $f) => [$f => (bool) ($data['features'][$f] ?? false)])
            ->all();
        $data['currency'] = strtoupper($data['currency']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function present(SubscriptionPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'price_monthly' => (float) $plan->price_monthly,
            'price_yearly' => (float) $plan->price_yearly,
            'currency' => $plan->currency,
            'trial_days' => $plan->trial_days,
            'max_users' => $plan->max_users,
            'max_contacts' => $plan->max_contacts,
            'max_whatsapp_numbers' => $plan->max_whatsapp_numbers,
            'max_campaigns_per_month' => $plan->max_campaigns_per_month,
            'max_leads' => $plan->max_leads,
            'features' => $plan->features ?? [],
            'is_active' => $plan->is_active,
            'sort_order' => $plan->sort_order,
            'active_subscriptions' => (int) $plan->active_subscriptions_count,
        ];
    }
}
