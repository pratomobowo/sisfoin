<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Larang browser/proxy menyimpan halaman (login & form auth).
 * Fix 419 di HP: halaman login yang di-cache membawa CSRF token basi
 * → POST ditolak (token mismatch). no-store memaksa ambil fresh.
 */
class PreventCache
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');
        return $response;
    }
}
