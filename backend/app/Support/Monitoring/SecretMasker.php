<?php

namespace App\Support\Monitoring;

/**
 * Logs / exceptions को admin panel में दिखाने से पहले tokens, passwords, keys छिपाओ।
 * Admin भी secrets UI में नहीं देखता — वो सिर्फ़ server की .env में रहते हैं।
 */
class SecretMasker
{
    private const MASK = '••••••';

    public static function mask(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $patterns = [
            // पहले Bearer (वरना "Authorization:" वाला pattern सिर्फ़ शब्द "Bearer" छिपाता)
            '/(Bearer\s+)([A-Za-z0-9._\-]+)/i',
            // key=value / "key": "value" जिनका नाम secret जैसा है
            '/(["\']?(?:access_token|refresh_token|user_token|token|password|passwd|secret|client_secret|app_secret|api_key|apikey|authorization|pin|two_step_pin)["\']?\s*[:=]>?\s*["\']?)([^\s"\'&,;}]+)/i',
        ];
        $text = preg_replace($patterns, '$1'.self::MASK, $text) ?? $text;

        // Meta (EAA…) और Stripe जैसे keys, JWT
        return preg_replace([
            '/\bEAA[A-Za-z0-9]{20,}\b/',
            '/\b(?:sk|rk|pk)_(?:live|test)_[A-Za-z0-9]{10,}\b/',
            '/\beyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\b/',
        ], self::MASK, $text) ?? $text;
    }
}
