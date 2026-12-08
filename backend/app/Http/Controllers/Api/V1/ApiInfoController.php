<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1
 *
 * API की basic जानकारी देता है (नाम, version, server time)।
 * Frontend इसे यह जानने के लिए call कर सकता है कि backend से जुड़ाव ठीक है।
 */
class ApiInfoController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'name' => config('app.name').' API',
            'version' => 'v1',
            'environment' => app()->environment(),
            'server_time' => now()->toIso8601String(),
        ]);
    }
}
