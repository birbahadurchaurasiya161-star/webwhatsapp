<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Email verification:
 *  - GET  /api/v1/auth/email/verify/{user}/{hash}?expires=…&signature=…   (email वाला link)
 *  - POST /api/v1/auth/email/verification-notification                    (link दोबारा भेजना)
 */
class EmailVerificationController extends Controller
{
    /**
     * Link पर click → React page यह API call करता है।
     * 'signed:relative' middleware पहले ही जाँच चुका है कि link असली है और expire नहीं हुआ
     * (URL का कोई भी हिस्सा बदला तो 403)। यहाँ hash से पक्का करते हैं कि email वही है।
     */
    public function verify(Request $request, User $user, string $hash): JsonResponse
    {
        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return response()->json(['message' => 'This verification link is invalid.'], 403);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Your email is already verified.', 'verified' => true]);
        }

        $user->markEmailAsVerified();
        event(new Verified($user));

        AuditLog::create([
            'tenant_id' => $user->current_tenant_id,
            'user_id' => $user->id,
            'event' => 'user.email_verified',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'ip_address' => $request->ip(),
        ]);

        return response()->json(['message' => 'Email verified successfully.', 'verified' => true]);
    }

    /** Login user को verification email दोबारा भेजना (rate limited) */
    public function resend(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Your email is already verified.', 'verified' => true]);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['message' => 'A new verification link has been sent to your email.', 'verified' => false], 202);
    }
}
