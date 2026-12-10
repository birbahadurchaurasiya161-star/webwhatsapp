<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Security\TwoFactor;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Super Admin → Security: अपने account का 2FA (authenticator app) चालू / बंद, recovery codes।
 * हर बदलाव पर password (और बंद करने पर code भी) — audit log में दर्ज।
 */
class SecurityController extends Controller
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->state($request->user())]);
    }

    /** Setup शुरू: नया secret (अभी unconfirmed) + QR */
    public function start(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string', 'current_password:web']]);
        /** @var User $user */
        $user = $request->user();
        if ($this->twoFactor->enabled($user)) {
            throw ValidationException::withMessages(['password' => 'Two-factor sign-in is already on.']);
        }

        $secret = $this->twoFactor->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        $uri = $this->twoFactor->otpauthUri($user, $secret);

        return response()->json(['data' => [
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'otpauth_uri' => $uri,
            'qr_svg' => $this->twoFactor->qrSvg($uri),
        ]]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        /** @var User $user */
        $user = $request->user();
        if (! $user->two_factor_secret || $user->two_factor_confirmed_at) {
            throw ValidationException::withMessages(['code' => 'Start the setup again.']);
        }
        if (! $this->twoFactor->verify($user, $user->two_factor_secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'That code is not valid. Check the time on your phone and try the newest code.']);
        }

        $codes = $this->twoFactor->generateRecoveryCodes();
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $codes])->save();
        Audit::record($request, 'admin.two_factor.enabled', $user);

        return response()->json([
            'message' => 'Two-factor sign-in is on. Save your recovery codes somewhere safe — they are shown only once.',
            'data' => [...$this->state($user), 'recovery_codes' => $codes],
        ]);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string', 'current_password:web']]);
        /** @var User $user */
        $user = $request->user();
        if (! $this->twoFactor->enabled($user)) {
            throw ValidationException::withMessages(['password' => 'Turn on two-factor sign-in first.']);
        }
        $codes = $this->twoFactor->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $codes])->save();
        Audit::record($request, 'admin.two_factor.recovery_codes_regenerated', $user);

        return response()->json(['message' => 'New recovery codes created. The old ones no longer work.', 'data' => [...$this->state($user), 'recovery_codes' => $codes]]);
    }

    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'current_password:web'],
            'code' => ['required', 'string', 'max:20'],
        ]);
        /** @var User $user */
        $user = $request->user();
        if (! $this->twoFactor->enabled($user)) {
            throw ValidationException::withMessages(['code' => 'Two-factor sign-in is already off.']);
        }
        $ok = $this->twoFactor->verify($user, $user->two_factor_secret, $data['code']) || $this->twoFactor->useRecoveryCode($user, $data['code']);
        if (! $ok) {
            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }

        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        Audit::record($request, 'admin.two_factor.disabled', $user);

        return response()->json(['message' => 'Two-factor sign-in is off.', 'data' => $this->state($user)]);
    }

    /** @return array<string, mixed> */
    private function state(User $user): array
    {
        return [
            'enabled' => $this->twoFactor->enabled($user),
            'required' => $this->twoFactor->required(),
            'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
            'recovery_codes_left' => count((array) ($user->two_factor_recovery_codes ?? [])),
        ];
    }
}
