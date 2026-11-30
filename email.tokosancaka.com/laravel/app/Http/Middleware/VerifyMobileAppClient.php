<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class VerifyMobileAppClient
{
    public function handle(Request $request, Closure $next)
    {
        // Paksa header Accept JSON agar Laravel tidak pernah melakukan redirect HTML
        $request->headers->set('Accept', 'application/json');

        $userAgent = trim((string) $request->header('User-Agent', ''));

        // 1. Blokir request tanpa User-Agent atau berasal dari bot/scanner standar
        if (
            $userAgent === '' ||
            preg_match('/(curl|wget|python-requests|aiohttp|scrapy|httpclient|libwww-perl|nikto|sqlmap|masscan|zgrab|go-http-client)/i', $userAgent)
        ) {
            Log::warning('LOG LOG: [SECURITY] Akses API ditolak karena User-Agent mencurigakan.', [
                'ip'         => $request->ip(),
                'path'       => $request->path(),
                'user_agent' => $userAgent,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: identitas klien tidak valid.',
            ], 403);
        }

        // 2. Pastikan akun pengguna masih aktif (belum di-soft-delete / dinonaktifkan)
        $user = $request->user();
        if ($user && !empty($user->deleted_at)) {
            Log::warning('LOG LOG: [SECURITY] Token milik akun nonaktif mencoba mengakses API.', [
                'user_id' => $user->id_pengguna ?? $user->id,
                'ip'      => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Akun Anda sudah tidak aktif. Silakan hubungi admin.',
            ], 403);
        }

        return $next($request);
    }
}
