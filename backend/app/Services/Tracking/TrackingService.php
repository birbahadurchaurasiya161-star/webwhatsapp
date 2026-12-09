<?php

namespace App\Services\Tracking;

use App\Models\TrackingLink;
use App\Models\TrackingLinkClick;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Tracking link click → destination redirect (UTM + click id)।
 *
 * Privacy: कोई IP, cookie, device id या user-agent save नहीं — सिर्फ़ गिनती, referrer host (youtube.com),
 * mobile / desktop और एक random click id (ताकि website form उसी click से lead जोड़ सके)।
 * Bots / link preview crawlers गिने नहीं जाते।
 */
class TrackingService
{
    private const BOT_PATTERN = '/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|telegram|discord|skype|curl|wget|python|headless|monitor/i';

    public function __construct(private readonly CurrentTenant $current) {}

    /** @return string redirect URL (null = link नहीं मिला) */
    public function click(string $code, Request $request): ?string
    {
        $link = TrackingLink::withoutTenantScope()->with('tenant')->where('code', Str::lower($code))->first();
        if (! $link || ! $link->tenant) {
            return null;
        }

        if (! $link->is_active || $this->isBot((string) $request->userAgent())) {
            return $link->destinationWith();   // पुराने video का link टूटे नहीं — बस गिनती नहीं
        }

        return $this->current->runAs($link->tenant, function () use ($link, $request): string {
            $click = TrackingLinkClick::query()->create([
                'tracking_link_id' => $link->id,
                'click_id' => (string) Str::ulid(),
                'referrer_host' => $this->referrerHost($request),
                'is_mobile' => (bool) preg_match('/Mobile|Android|iPhone|iPad/i', (string) $request->userAgent()),
                'clicked_at' => now(),
            ]);
            TrackingLink::query()->whereKey($link->id)->increment('clicks_count', 1, ['last_click_at' => now()]);

            return $link->destinationWith($click->click_id);
        });
    }

    private function isBot(string $ua): bool
    {
        return $ua === '' || (bool) preg_match(self::BOT_PATTERN, $ua);
    }

    private function referrerHost(Request $request): ?string
    {
        $host = parse_url((string) $request->headers->get('referer'), PHP_URL_HOST);

        return $host ? mb_substr(Str::lower($host), 0, 191) : null;
    }
}
