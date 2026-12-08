<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * GET /admin/audit-logs — पूरे platform के audit logs (सिर्फ़ पढ़ना; logs append-only हैं)
 * Filters: event, business (tenant ulid), user (email search), from/to date
 */
class AuditLogController extends Controller
{
    /** Values में ये keys आएँ तो छिपा दो (सुरक्षा — भले ही कोई गलती से log कर दे) */
    private const SENSITIVE = ['password', 'token', 'secret', 'credentials', 'access_token', 'api_key'];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'event' => ['nullable', 'string', 'max:100'],
            'tenant' => ['nullable', 'string', 'max:26'],
            'user' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $logs = AuditLog::query()
            ->with(['user:id,ulid,name,email', 'tenant:id,ulid,name'])
            ->when($validated['event'] ?? null, fn ($q, string $e) => $q->where('event', $e))
            ->when($validated['tenant'] ?? null, function ($q, string $ulid) {
                $q->where('tenant_id', Tenant::withTrashed()->where('ulid', Str::lower($ulid))->value('id') ?? 0);
            })
            ->when($validated['user'] ?? null, function ($q, string $search) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $q->whereHas('user', fn ($u) => $u->where('email', 'like', $like)->orWhere('name', 'like', $like));
            })
            ->when($validated['from'] ?? null, fn ($q, string $d) => $q->where('created_at', '>=', $d))
            ->when($validated['to'] ?? null, fn ($q, string $d) => $q->where('created_at', '<', now()->parse($d)->addDay()->startOfDay()))
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 25)
            ->withQueryString();

        $logs->through(fn (AuditLog $log) => [
            'id' => $log->id,
            'event' => $log->event,
            'user' => $log->user ? ['name' => $log->user->name, 'email' => $log->user->email] : null,
            'business' => $log->tenant ? ['id' => $log->tenant->ulid, 'name' => $log->tenant->name] : null,
            'subject' => $log->auditable_type ? class_basename($log->auditable_type).' #'.$log->auditable_id : null,
            'old_values' => $this->mask($log->old_values),
            'new_values' => $this->mask($log->new_values),
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'created_at' => $log->created_at?->toIso8601String(),
        ]);

        return response()->json([
            ...$logs->toArray(),
            'events' => AuditLog::query()->distinct()->orderBy('event')->pluck('event'),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function mask(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        foreach ($values as $key => $value) {
            if (Str::contains(Str::lower((string) $key), self::SENSITIVE)) {
                $values[$key] = '••••••';
            } elseif (is_array($value)) {
                $values[$key] = $this->mask($value);
            }
        }

        return $values;
    }
}
