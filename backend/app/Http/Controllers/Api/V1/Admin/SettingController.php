<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Support\Audit;
use App\Support\SystemSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 *  GET /admin/settings → platform settings + plans (default plan dropdown के लिए) + read-only system info
 *  PUT /admin/settings → बदलना (audit log में पुरानी/नई value)
 *
 * Secrets (DB password, mail password, Meta tokens) यहाँ नहीं — वो सिर्फ़ server की .env में।
 * System info में सिर्फ़ "क्या configured है" दिखता है, value कभी नहीं।
 */
class SettingController extends Controller
{
    public function show(SystemSettings $settings): JsonResponse
    {
        return response()->json($this->payload($settings));
    }

    public function update(Request $request, SystemSettings $settings): JsonResponse
    {
        $validated = $request->validate([
            'platform_name' => ['required', 'string', 'min:2', 'max:60'],
            'support_email' => ['nullable', 'email', 'max:191'],
            'registration_enabled' => ['required', 'boolean'],
            'default_plan' => ['required', 'string', Rule::exists('subscription_plans', 'slug')->where('is_active', true)],
            'billing_instructions' => ['nullable', 'string', 'max:2000'],
        ], [
            'default_plan.exists' => 'The default plan must be an active plan.',
        ]);

        $validated['registration_enabled'] = (bool) $validated['registration_enabled'];
        $changes = $settings->update($validated, $request->user());

        if ($changes['new']) {
            Audit::record($request, 'admin.settings.updated', null, null, $changes['old'], $changes['new']);
        }

        return response()->json(['message' => 'Settings saved.', ...$this->payload($settings)]);
    }

    /** @return array<string, mixed> */
    private function payload(SystemSettings $settings): array
    {
        return [
            'data' => $settings->all(),
            'plans' => SubscriptionPlan::query()->where('is_active', true)->orderBy('sort_order')->get(['name', 'slug']),
            'system' => [
                'environment' => app()->environment(),
                'debug' => (bool) config('app.debug'),
                'laravel' => app()->version(),
                'php' => PHP_VERSION,
                'mail_mailer' => config('mail.default'),
                'queue' => config('queue.default'),
                'cache' => config('cache.default'),
                'session' => config('session.driver'),
                'frontend_url' => config('saas.frontend_url'),
            ],
        ];
    }
}
