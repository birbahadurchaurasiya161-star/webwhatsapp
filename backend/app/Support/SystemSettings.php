<?php

namespace App\Support;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Platform settings — DB (system_settings) में सेव, न हो तो DEFAULTS।
 * हर request पर DB query न हो इसलिए cache; बदलते ही cache साफ़।
 *
 * ये settings सच में लागू होती हैं:
 *  - registration_enabled → RegisterController (बंद हो तो नया signup 403)
 *  - default_plan         → RegisterBusiness (नए business का trial plan)
 *  - platform_name / support_email → GET /api/v1/platform (React app में दिखते हैं)
 */
class SystemSettings
{
    private const CACHE_KEY = 'system_settings.v1';

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'platform_name' => config('app.name', 'WebWhatsApp'),
            'support_email' => null,
            'registration_enabled' => true,
            'default_plan' => config('saas.default_plan'),
            // Billing page पर payment request के साथ दिखता है (bank / UPI details) — gateway आने तक
            'billing_instructions' => null,
            // Invoice पर seller (platform) — खाली name = platform_name; GSTIN optional (GST अपने-आप नहीं जुड़ता)
            'invoice_seller_name' => null,
            'invoice_seller_address' => null,
            'invoice_gstin' => null,
        ];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        /** @var array<string, mixed> $stored */
        $stored = Cache::rememberForever(self::CACHE_KEY, fn () => SystemSetting::query()->pluck('value', 'key')->all());

        return array_merge(self::defaults(), array_intersect_key($stored, self::defaults()));
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{old: array<string, mixed>, new: array<string, mixed>} सिर्फ़ बदली हुई keys (audit log के लिए)
     */
    public function update(array $values, User $by): array
    {
        $current = $this->all();
        $changes = ['old' => [], 'new' => []];

        DB::transaction(function () use ($values, $by, $current, &$changes) {
            foreach (array_intersect_key($values, self::defaults()) as $key => $value) {
                if ($current[$key] === $value) {
                    continue;
                }

                SystemSetting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $by->getKey()]);
                $changes['old'][$key] = $current[$key];
                $changes['new'][$key] = $value;
            }
        });

        Cache::forget(self::CACHE_KEY);

        return $changes;
    }
}
