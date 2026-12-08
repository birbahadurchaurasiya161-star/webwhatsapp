<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuthSession;
use App\Models\Role;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Team\TeamService;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

/**
 * Invite link (public — user शायद अभी login नहीं)।
 *
 *  GET  /invitations/{token}          → invite की जानकारी (business, role, email, account है या नहीं)
 *  POST /invitations/{token}/accept   → join करना
 *
 * Accept के नियम:
 *  - उस email का account पहले से है → उसी account से login होकर ही accept (किसी और के account में नहीं जुड़ता)
 *  - account नहीं → यहीं name + password से नया account (email verified मान लेते हैं — link उसी inbox में गया था)
 *  - कोई और account login है → पहले logout (गलत account में join न हो)
 * Token सिर्फ़ hash से मिलाया जाता है; route पर rate limit (token अंदाज़ा लगाना बेकार)।
 */
class InvitationController extends Controller
{
    public function __construct(private readonly TeamService $team) {}

    public function show(string $token): JsonResponse
    {
        $invitation = $this->find($token);
        $current = Auth::guard('web')->user();

        return response()->json(['data' => [
            'email' => $invitation->email,
            'name' => $invitation->name,
            'business' => $invitation->tenant->name,
            'role' => $invitation->role?->name,
            'invited_by' => $invitation->inviter?->name,
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'account_exists' => User::query()->where('email', $invitation->email)->exists(),
            'logged_in_as' => $current?->email,
        ]]);
    }

    public function accept(Request $request, string $token): JsonResponse
    {
        $invitation = $this->find($token);
        /** @var User|null $current */
        $current = Auth::guard('web')->user();
        $existing = User::query()->where('email', $invitation->email)->first();

        if ($current && strcasecmp($current->email, $invitation->email) !== 0) {
            return response()->json([
                'message' => "This invitation is for {$invitation->email}. You are logged in as {$current->email} — log out first.",
                'code' => 'wrong_account',
            ], 409);
        }

        if ($existing && ! $current) {
            return response()->json([
                'message' => 'An account with this email already exists. Log in to accept the invitation.',
                'code' => 'login_required',
            ], 409);
        }

        if ($existing && $existing->status !== UserStatus::Active) {
            return response()->json(['message' => 'Your account has been disabled. Please contact support.'], 403);
        }

        $user = DB::transaction(function () use ($request, $invitation, $existing): User {
            $user = $existing;
            if ($user && ! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();   // invite link उसी inbox में गया था
            }
            if (! $user) {
                $data = $request->validate([
                    'name' => ['required', 'string', 'min:2', 'max:100'],
                    'password' => ['required', 'string', 'confirmed', Password::defaults()],
                ], ['password.confirmed' => 'Passwords do not match.']);

                $user = User::create([
                    'name' => trim($data['name']),
                    'email' => $invitation->email,
                    'password' => $data['password'],
                ]);
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $this->team->accept($invitation, $user);

            return $user;
        });

        if (! $current) {
            Auth::guard('web')->login($user);
            if ($request->hasSession()) {
                $request->session()->regenerate();   // session fixation से बचाव
            }
        }

        $tenant = $invitation->tenant;
        Audit::record($request, 'team.member.joined', $invitation, $tenant->getKey(), null, ['email' => $user->email]);

        return response()->json([
            'message' => "Welcome to {$tenant->name}!",
            ...AuthSession::make($user->refresh(), $tenant),
        ]);
    }

    /** Hash से invite; न मिले / accepted / expired → साफ़ message (कौन-सा कारण, यह बताना सुरक्षित है) */
    private function find(string $token): TeamInvitation
    {
        abort_if(strlen($token) !== 64, 404, 'This invitation link is invalid.');

        $invitation = TeamInvitation::findByToken($token);
        abort_if($invitation === null, 404, 'This invitation link is invalid or has been cancelled.');
        abort_if(! $invitation->isPending(), 410, 'This invitation has already been accepted.');
        abort_if($invitation->isExpired(), 410, 'This invitation has expired. Ask your admin to send a new one.');

        $invitation->load([
            'tenant',
            'role' => fn ($q) => $q->where('slug', '!=', Role::OWNER),
            'inviter:id,name',
        ]);

        return $invitation;
    }
}
