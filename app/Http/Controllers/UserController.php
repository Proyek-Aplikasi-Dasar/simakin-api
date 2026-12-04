<?php

namespace App\Http\Controllers;

use App\Http\Requests\User\ResetPasswordRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Imports\UserImport;
use App\Models\LokasiPkl;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $query = User::query()->with(['role', 'guru', 'siswa']);

        if ($request->filled('role_id')) {
            $query->where('role_id', $request->integer('role_id'));
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(function ($w) use ($search) {
                $w->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->orderBy('name')->paginate(20);

        return UserResource::collection($users);
    }

    public function show(User $user)
    {
        return new UserResource($user->load(['role', 'guru', 'siswa']));
    }

    public function update(UpdateUserRequest $request, User $user)
    {
        $data = $request->validated();

        // Jaga konsistensi identitas: jika user terkait guru, username/NIP sebaiknya tetap.
        // Jika user terkait siswa, username/NIS dipertahankan lewat relasi; izinkan update
        // sesuai kontrak (name, username, role_id) dengan validasi unik.
        $previousStatus = $user->status;
        $user->update($data);

        $payload = [
            'message' => 'User berhasil diperbarui.',
        ];

        // AK-2: dampak penonaktifan akun (hanya pada transisi -> nonaktif).
        if (($data['status'] ?? null) === 'nonaktif' && $previousStatus !== 'nonaktif') {
            $payload = array_merge($payload, $this->handleAkunNonaktif($user));
        }

        $payload['data'] = new UserResource($user->fresh()->load(['role', 'guru', 'siswa']));

        return response()->json($payload);
    }

    /**
     * Dampak penonaktifan akun (UAT 26 Nov — AK-2a/AK-2b):
     * - Cabut semua token Sanctum + sesi web (auto-logout aplikasi mobile).
     * - Guru: peringatan bila masih membimbing siswa PKL aktif (tanpa blokir).
     * - Siswa: penempatan PKL aktif ditandai dibatalkan ('cancelled').
     *
     * @return array<string, mixed>
     */
    private function handleAkunNonaktif(User $user): array
    {
        $user->tokens()->delete();

        if (request()->hasSession()) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $dampak = ['sesi_dicabut' => true];

        $guru = $user->guru;
        if ($guru) {
            $bimbinganAktif = LokasiPkl::where('guru_id', $guru->id)
                ->where('status', 'active')
                ->count();

            $dampak['siswa_bimbingan_count'] = $bimbinganAktif;

            if ($bimbinganAktif > 0) {
                $dampak['warning'] = "Guru ini masih membimbing {$bimbinganAktif} siswa PKL yang berstatus aktif.";
            }
        }

        $siswa = $user->siswa;
        if ($siswa) {
            $dibatalkan = LokasiPkl::where('siswa_id', $siswa->id)
                ->where('status', 'active')
                ->update(['status' => 'cancelled']);

            $dampak['lokasi_dibatalkan'] = $dibatalkan;
            $dampak['siswa_masih_pkl'] = $dibatalkan > 0;

            if ($dibatalkan > 0) {
                $dampak['warning'] = 'Penempatan PKL siswa dibatalkan karena akun dinonaktifkan.';
            }
        }

        return $dampak;
    }

    public function resetPassword(ResetPasswordRequest $request, User $user)
    {
        $user->update(['password' => $request->password]);

        // Cabut seluruh token/sesi milik user (jalur lupa kata sandi).
        $user->tokens()->delete();

        if ($request->hasSession()) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        return response()->json([
            'message' => 'Kata sandi berhasil direset.',
        ]);
    }

    public function bulkUpload(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        $result = (new UserImport)->import(
            $request->file('file')->getRealPath(),
            $request->file('file')->getClientOriginalExtension()
        );

        return response()->json($result->toArray());
    }

    public function destroy(Request $request, User $user)
    {
        // Tidak boleh menghapus akun sendiri.
        if ($request->user()?->id === $user->id) {
            return response()->json([
                'message' => 'Tidak dapat menghapus akun sendiri.',
                'code' => 'CANNOT_DELETE_SELF',
            ], 422);
        }

        // Soft delete user. Untuk konsistensi dengan pola B2, cabut token terlebih dahulu.
        $user->tokens()->delete();
        if ($request->hasSession()) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $user->delete();

        return response()->json([
            'message' => 'User berhasil dihapus.',
        ]);
    }
}
