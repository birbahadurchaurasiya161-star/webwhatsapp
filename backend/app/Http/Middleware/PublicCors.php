<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/public/* (customer की website से fetch) — कोई भी origin, पर बिना cookies / credentials।
 * Session / login इन routes पर कभी नहीं; हर form की domain जाँच controller में।
 * (config/cors.php सिर्फ़ api/v1/* को अपने frontend तक सीमित रखता है।)
 */
class PublicCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $request->isMethod('OPTIONS') ? response('', 204) : $next($request);

        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept');
        $response->headers->set('Access-Control-Max-Age', '86400');

        return $response;
    }
}
