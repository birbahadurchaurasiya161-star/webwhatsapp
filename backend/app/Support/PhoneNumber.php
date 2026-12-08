<?php

namespace App\Support;

/**
 * Phone number को E.164 (+919876543210) में बदलना — form और CSV import दोनों के लिए।
 *
 *   PhoneNumber::normalize('098765 43210', '91')  → '+919876543210'
 *   PhoneNumber::normalize('0091-98765-43210')    → '+919876543210'
 *   PhoneNumber::normalize('12345')               → null (invalid)
 */
final class PhoneNumber
{
    public const E164 = '/^\+[1-9]\d{7,14}$/';

    /** आम देशों के dialing codes (tenant के country से default) */
    public const DIAL_CODES = [
        'IN' => '91', 'US' => '1', 'CA' => '1', 'GB' => '44', 'AE' => '971', 'SA' => '966',
        'AU' => '61', 'SG' => '65', 'NP' => '977', 'BD' => '880', 'LK' => '94', 'PK' => '92',
        'MY' => '60', 'ID' => '62', 'ZA' => '27', 'NG' => '234', 'KE' => '254', 'DE' => '49',
        'FR' => '33', 'BR' => '55', 'MX' => '52',
    ];

    public static function normalize(?string $raw, ?string $defaultDialCode = null): ?string
    {
        $phone = preg_replace('/[\s\-().\/]/', '', trim((string) $raw)) ?? '';

        if ($phone === '') {
            return null;
        }

        if (str_starts_with($phone, '00')) {
            $phone = '+'.substr($phone, 2);
        } elseif (! str_starts_with($phone, '+')) {
            $dial = preg_replace('/\D/', '', (string) $defaultDialCode);
            if ($dial === '' || ! ctype_digit($phone)) {
                return null;
            }
            // पहले से country code के साथ लिखा हो (919876543210) तो दोबारा न जोड़ें
            $phone = strlen($phone) > 10 && str_starts_with($phone, $dial)
                ? '+'.$phone
                : '+'.$dial.ltrim($phone, '0');
        }

        return preg_match(self::E164, $phone) === 1 ? $phone : null;
    }

    public static function dialCodeFor(?string $countryCode): ?string
    {
        return self::DIAL_CODES[strtoupper((string) $countryCode)] ?? null;
    }
}
