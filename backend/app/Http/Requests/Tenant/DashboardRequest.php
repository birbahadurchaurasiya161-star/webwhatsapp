<?php

namespace App\Http\Requests\Tenant;

use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * GET /api/v1/dashboard?from=2026-11-01&to=2026-11-30
 *
 * Dates business के timezone में (tenant.timezone) — "आज" का मतलब उस business का आज।
 * Default: पिछले 30 दिन। अधिकतम 366 दिन की range।
 */
class DashboardRequest extends FormRequest
{
    public const MAX_DAYS = 366;

    public function authorize(): bool
    {
        return true; // हर widget अपनी permission से (controller में)
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty() || ! $this->filled('from')) {
                    return;
                }
                [$from, $to] = $this->range();
                if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
                    $validator->errors()->add('to', 'The date range cannot be longer than '.self::MAX_DAYS.' days.');
                }
            },
        ];
    }

    public function timezone(): string
    {
        return app(CurrentTenant::class)->get()?->timezone ?: 'UTC';
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} tenant timezone में दिन की शुरुआत/अंत */
    public function range(): array
    {
        $tz = $this->timezone();
        $today = CarbonImmutable::now($tz);

        $from = $this->filled('from')
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $this->input('from'), $tz)
            : $today->subDays(29);
        $to = $this->filled('to')
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $this->input('to'), $tz)
            : $today;

        return [$from->startOfDay(), $to->endOfDay()];
    }
}
