<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAkunAktif
{
    /**
     * Tolak request dari user yang berstatus nonaktif.
     *
     * Dipakai pada route transaksional siswa (presensi, pengajuan PKL, dst.)
     * sebagai lapis pengaman di samping pencabutan token/sesi saat
     * penonaktifan akun (UAT 26 Nov — AK-2b).
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->status === 'nonaktif') {
            return response()->json([
                'message' => 'Akun kamu berstatus nonaktif. Hubungi administrator.',
                'code' => 'AKUN_NONAKTIF',
            ], 403);
        }

        return $next($request);
    }
}
