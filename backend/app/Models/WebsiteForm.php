<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * website_forms 🏢 — customer की website का lead form।
 * public_key website के HTML में दिखता है (secret नहीं); सुरक्षा = allowed domains + rate limit + honeypot।
 */
#[Fillable([
    'tenant_id', 'public_key', 'name', 'allowed_domains', 'is_active', 'assigned_user_id', 'redirect_url',
    'submissions_count', 'last_submission_at', 'created_by',
])]
class WebsiteForm extends Model
{
    use BelongsToTenant, HasPublicUlid;

    protected $attributes = ['is_active' => true, 'submissions_count' => 0];

    protected function casts(): array
    {
        return [
            'allowed_domains' => 'array',
            'is_active' => 'boolean',
            'last_submission_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (WebsiteForm $form): void {
            $form->public_key ??= 'wf_'.Str::lower(Str::random(32));
        });
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function submitUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/public/forms/'.$this->public_key;
    }

    /** Origin / Referer host allowed? (खाली list = कोई भी) */
    public function allowsHost(?string $host): bool
    {
        $domains = array_filter($this->allowed_domains ?? []);
        if ($domains === []) {
            return true;
        }
        if (! $host) {
            return false;
        }
        $host = Str::lower($host);
        foreach ($domains as $d) {
            $d = Str::lower(ltrim((string) $d, '.'));
            if ($host === $d || str_ends_with($host, '.'.$d)) {
                return true;
            }
        }

        return false;
    }
}
