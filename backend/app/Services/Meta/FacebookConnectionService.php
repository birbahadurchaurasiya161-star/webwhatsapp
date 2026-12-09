<?php

namespace App\Services\Meta;

use App\Enums\IntegrationStatus;
use App\Models\FacebookLeadForm;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\FacebookReconnectRequired;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Facebook Lead Ads connection — हर tenant का अपना (integrations.provider = facebook_lead_ads)।
 *
 * OAuth: state (random, 10 मिनट, user + tenant से बँधा) → CSRF / गलत workspace में जुड़ना नामुमकिन।
 * Tokens: user token → integrations.credentials (encrypted:array); page tokens → facebook_pages.access_token (encrypted)।
 * सब current tenant context में चलता है (controller / runAs)।
 */
class FacebookConnectionService
{
    /** business_management सिर्फ़ Business Manager वाले pages के लिए — न मिले तो भी चलता है */
    private const OPTIONAL_SCOPES = ['business_management'];

    public function __construct(private readonly MetaGraph $graph) {}

    public function redirectUri(): string
    {
        return rtrim((string) config('saas.frontend_url'), '/').'/integrations/facebook/callback';
    }

    public function integration(): ?Integration
    {
        return Integration::query()->where('provider', Integration::FACEBOOK_LEAD_ADS)->latest('id')->first();
    }

    /** Facebook Login dialog का URL */
    public function startConnect(Tenant $tenant, User $user): string
    {
        $this->assertConfigured();

        $state = Str::random(48);
        Cache::put("fb_oauth:{$state}", ['tenant_id' => $tenant->getKey(), 'user_id' => $user->getKey()], now()->addMinutes(10));

        // पहले से जुड़ा है (reconnect) → "rerequest" ताकि हटाई गई permissions फिर माँगी जाएँ
        return $this->graph->loginUrl($this->redirectUri(), $state, config('services.meta.lead_ads_scopes'), $this->integration() !== null);
    }

    /** OAuth callback: code → tokens → pages */
    public function completeConnect(Tenant $tenant, User $user, string $code, string $state): Integration
    {
        $this->assertConfigured();

        $saved = Cache::pull("fb_oauth:{$state}");
        if (! is_array($saved) || $saved['tenant_id'] !== $tenant->getKey() || $saved['user_id'] !== $user->getKey()) {
            throw ValidationException::withMessages(['state' => 'This Facebook login link has expired. Please click "Connect" again.']);
        }

        $short = $this->graph->exchangeCode($code, $this->redirectUri());
        $long = $this->graph->longLivedToken((string) $short['access_token']);
        $userToken = (string) $long['access_token'];

        $debug = $this->graph->debugToken($userToken);
        if (! ($debug['is_valid'] ?? false) || (string) ($debug['app_id'] ?? '') !== $this->graph->appId()) {
            throw ValidationException::withMessages(['code' => 'Facebook returned an invalid token. Please try again.']);
        }

        $granted = $debug['scopes'] ?? [];
        $missing = array_values(array_diff(config('services.meta.lead_ads_scopes'), $granted, self::OPTIONAL_SCOPES));
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'scopes' => 'Please allow all requested permissions. Missing: '.implode(', ', $missing).'.',
            ]);
        }

        $me = $this->graph->get('me', ['fields' => 'id,name'], $userToken);
        $pages = $this->graph->paginate('me/accounts', ['fields' => 'id,name,access_token,tasks', 'limit' => 100], $userToken, 5);

        return DB::transaction(function () use ($tenant, $user, $userToken, $debug, $granted, $me, $pages): Integration {
            $integration = $this->integration() ?? new Integration(['provider' => Integration::FACEBOOK_LEAD_ADS]);
            $integration->tenant_id = $tenant->getKey();
            $integration->fill([
                'name' => 'Facebook Lead Ads',
                'status' => IntegrationStatus::Active,
                'credentials' => ['user_token' => $userToken],
                'settings' => [
                    'fb_user_id' => (string) $me['id'],
                    'fb_user_name' => $me['name'] ?? null,
                    'scopes' => array_values($granted),
                    'token_expires_at' => $this->ts($debug['expires_at'] ?? null),
                    'data_access_expires_at' => $this->ts($debug['data_access_expires_at'] ?? null),
                    'reconnect_notified_at' => null,
                ],
                'last_error' => null,
                'last_synced_at' => now(),
                'connected_by' => $user->getKey(),
            ])->save();

            $seen = [];
            foreach ($pages as $p) {
                if (empty($p['id']) || empty($p['access_token'])) {
                    continue;
                }
                $seen[] = (string) $p['id'];
                $page = FacebookPage::query()->firstOrNew(['page_id' => (string) $p['id']]);
                $page->fill([
                    'integration_id' => $integration->getKey(),
                    'name' => mb_substr((string) ($p['name'] ?? 'Facebook Page'), 0, 191),
                    'access_token' => (string) $p['access_token'],
                    'tasks' => $p['tasks'] ?? [],
                    'status' => FacebookPage::STATUS_ACTIVE,
                    'last_error' => null,
                ]);
                $page->tenant_id = $tenant->getKey();
                $page->save();
            }

            // अब access नहीं रहा (page हटाया / role गया) → बंद
            FacebookPage::query()->whereNotIn('page_id', $seen)->update([
                'status' => FacebookPage::STATUS_DISCONNECTED,
                'access_token' => null,
                'is_subscribed' => false,
                'last_error' => 'This page is no longer shared with the app. Reconnect and select it to resume.',
            ]);

            return $integration;
        });
    }

    /** Reconnect के बाद: जो pages पहले subscribed थे, उनका webhook फिर पक्का करो */
    public function resubscribe(Integration $integration): void
    {
        $integration->facebookPages()->where('is_subscribed', true)->where('status', FacebookPage::STATUS_ACTIVE)
            ->each(fn (FacebookPage $page) => $this->safely($page, fn () => $this->subscribe($page)));
    }

    /** Page पर leadgen webhook चालू + forms sync */
    public function subscribe(FacebookPage $page): FacebookPage
    {
        $this->assertUsable($page);

        $this->guard($page, fn () => $this->graph->post("{$page->page_id}/subscribed_apps", ['subscribed_fields' => 'leadgen'], $page->access_token));
        $page->forceFill(['is_subscribed' => true, 'subscribed_at' => now(), 'last_error' => null])->save();
        $this->syncForms($page);

        return $page;
    }

    /**
     * Page से app का webhook हटाओ — पर अगर वही page किसी दूसरे workspace में भी subscribed है
     * तो Meta पर subscription रहने दो (वरना उस business की leads रुक जातीं)।
     */
    public function unsubscribe(FacebookPage $page): FacebookPage
    {
        $sharedElsewhere = FacebookPage::withoutTenantScope()
            ->where('page_id', $page->page_id)
            ->where('tenant_id', '!=', $page->tenant_id)
            ->where('is_subscribed', true)
            ->exists();

        if (! $sharedElsewhere && $page->access_token) {
            try {
                $this->graph->delete("{$page->page_id}/subscribed_apps", [], $page->access_token);
            } catch (MetaGraphException) {
                // token पहले ही बेकार हो तो भी हमारी तरफ़ बंद करना है
            }
        }

        $page->forceFill(['is_subscribed' => false])->save();

        return $page;
    }

    /** Page के Instant Forms → facebook_lead_forms (नए forms default में चालू) */
    public function syncForms(FacebookPage $page): int
    {
        $this->assertUsable($page);

        $forms = $this->guard($page, fn () => $this->graph->paginate("{$page->page_id}/leadgen_forms", ['fields' => 'id,name,status', 'limit' => 100], $page->access_token, 5));

        foreach ($forms as $f) {
            $form = FacebookLeadForm::query()->firstOrNew(['facebook_page_id' => $page->getKey(), 'form_id' => (string) $f['id']]);
            $form->tenant_id = $page->tenant_id;
            $form->fill(['name' => mb_substr((string) ($f['name'] ?? 'Lead form'), 0, 191), 'fb_status' => $f['status'] ?? null])->save();
        }

        return count($forms);
    }

    /** Webhook में अनजान form आया → बनाओ (नाम Graph से; न मिले तो id) */
    public function formFor(FacebookPage $page, string $formId): FacebookLeadForm
    {
        $form = FacebookLeadForm::query()->firstOrNew(['facebook_page_id' => $page->getKey(), 'form_id' => $formId]);
        if (! $form->exists) {
            $form->tenant_id = $page->tenant_id;
            try {
                $info = $this->graph->get($formId, ['fields' => 'name,status'], $page->access_token);
                $form->fill(['name' => mb_substr((string) ($info['name'] ?? "Form {$formId}"), 0, 191), 'fb_status' => $info['status'] ?? null]);
            } catch (MetaGraphException) {
                $form->name = "Form {$formId}";
            }
            $form->save();
        }

        return $form;
    }

    /** Disconnect: webhooks हटाओ, tokens मिटाओ। Leads CRM में रहती हैं। */
    public function disconnect(Integration $integration): void
    {
        $integration->facebookPages()->get()->each(fn (FacebookPage $p) => $this->unsubscribe($p));

        DB::transaction(function () use ($integration): void {
            $integration->facebookPages()->delete();   // forms cascade
            $integration->forceFill([
                'status' => IntegrationStatus::Disconnected,
                'credentials' => null,
                'last_error' => null,
            ])->save();
            $integration->delete();
        });
    }

    /**
     * Token health (रोज़ scheduler से + "Check now")।
     * Page token रद्द → page "error" + एक बार email; user token / data access जल्द ख़त्म → warning।
     *
     * @return array{ok: int, broken: int}
     */
    public function checkHealth(Integration $integration): array
    {
        $ok = $broken = 0;
        foreach ($integration->facebookPages()->where('status', '!=', FacebookPage::STATUS_DISCONNECTED)->get() as $page) {
            if (! $page->access_token) {
                continue;
            }
            try {
                $info = $this->graph->debugToken($page->access_token);
                if ($info['is_valid'] ?? false) {
                    if ($page->status !== FacebookPage::STATUS_ACTIVE) {
                        $page->forceFill(['status' => FacebookPage::STATUS_ACTIVE, 'last_error' => null])->save();
                    }
                    $ok++;
                } else {
                    $page->markNeedsReconnect($info['error']['message'] ?? 'Facebook access was revoked. Please reconnect.');
                    $broken++;
                }
            } catch (MetaGraphException $e) {
                if (! $e->isTransient()) {
                    $page->markNeedsReconnect($e->getMessage());
                    $broken++;
                }
            }
        }

        $settings = $integration->settings ?? [];
        $expiring = collect([$settings['token_expires_at'] ?? null, $settings['data_access_expires_at'] ?? null])
            ->filter()->map(fn ($t) => CarbonImmutable::parse($t))->min();

        $warning = match (true) {
            $broken > 0 => 'Facebook access stopped for some pages. Reconnect to keep receiving leads.',
            $expiring && $expiring->isPast() => 'Your Facebook login has expired. Reconnect to keep everything working.',
            $expiring && $expiring->lt(now()->addDays(7)) => 'Your Facebook login expires on '.$expiring->format('d M Y').'. Reconnect before then.',
            default => null,
        };

        $integration->forceFill([
            'status' => $broken > 0 || ($expiring && $expiring->isPast()) ? IntegrationStatus::Error : IntegrationStatus::Active,
            'last_error' => $warning,
            'last_synced_at' => now(),
        ])->save();

        if ($warning && empty($settings['reconnect_notified_at'])) {
            $integration->connectedBy?->notify(new FacebookReconnectRequired($warning, (string) ($integration->tenant?->name ?? '')));
            $integration->forceFill(['settings' => [...$settings, 'reconnect_notified_at' => now()->toIso8601String()]])->save();
        }

        return ['ok' => $ok, 'broken' => $broken];
    }

    /** Graph call — auth error हो तो page को "reconnect" mark करके user-friendly error */
    public function guard(FacebookPage $page, callable $call): mixed
    {
        try {
            return $call();
        } catch (MetaGraphException $e) {
            if ($e->isAuthError()) {
                $page->markNeedsReconnect($e->getMessage());
                $page->integration?->forceFill(['status' => IntegrationStatus::Error, 'last_error' => 'Facebook access stopped for '.$page->name.'. Please reconnect.'])->save();
            }
            throw ValidationException::withMessages(['facebook' => $e->getMessage()]);
        }
    }

    private function safely(FacebookPage $page, callable $call): void
    {
        try {
            $call();
        } catch (ValidationException) {
            // page पर error दर्ज हो चुका
        }
    }

    private function assertUsable(FacebookPage $page): void
    {
        if (! $page->isUsable()) {
            throw ValidationException::withMessages(['facebook' => 'This page needs to be reconnected first.']);
        }
    }

    private function assertConfigured(): void
    {
        if (! $this->graph->isConfigured()) {
            throw ValidationException::withMessages(['facebook' => 'Facebook integration is not configured on this platform yet. Please contact support.']);
        }
    }

    private function ts(mixed $epoch): ?string
    {
        $epoch = (int) $epoch;

        return $epoch > 0 ? CarbonImmutable::createFromTimestamp($epoch)->toIso8601String() : null;   // 0 = कभी expire नहीं
    }
}
