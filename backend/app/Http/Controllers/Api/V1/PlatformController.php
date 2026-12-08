<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\SystemSettings;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/platform — public settings जो React app को चाहिए (बिना login)।
 * सिर्फ़ safe values: नाम, support email, registration खुला है या नहीं।
 */
class PlatformController extends Controller
{
    public function __invoke(SystemSettings $settings): JsonResponse
    {
        return response()->json([
            'data' => [
                'platform_name' => $settings->get('platform_name'),
                'support_email' => $settings->get('support_email'),
                'registration_enabled' => (bool) $settings->get('registration_enabled'),
            ],
        ]);
    }
}
