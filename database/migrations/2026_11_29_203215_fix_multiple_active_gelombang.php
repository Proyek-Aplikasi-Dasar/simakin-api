<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Nonaktifkan semua gelombang kecuali satu yang aktif.
        // Prioritas: gelombang dengan periode praktik yang sedang berjalan (praktik_mulai <= today <= praktik_selesai).
        // Jika tidak ada, ambil gelombang terbaru (id tertinggi).

        $today = now()->toDateString();

        $activeId = DB::table('gelombang')
            ->where('is_active', true)
            ->where('praktik_mulai', '<=', $today)
            ->where('praktik_selesai', '>=', $today)
            ->orderByDesc('id')
            ->value('id');

        if (! $activeId) {
            $activeId = DB::table('gelombang')
                ->where('is_active', true)
                ->orderByDesc('id')
                ->value('id');
        }

        if ($activeId) {
            DB::table('gelombang')
                ->where('id', '!=', $activeId)
                ->update(['is_active' => false]);
        } else {
            // Jika tidak ada yang aktif, aktifkan gelombang terbaru.
            $latestId = DB::table('gelombang')->orderByDesc('id')->value('id');
            if ($latestId) {
                DB::table('gelombang')->where('id', $latestId)->update(['is_active' => true]);
                DB::table('gelombang')->where('id', '!=', $latestId)->update(['is_active' => false]);
            }
        }
    }

    public function down(): void
    {
        // Tidak ada rollback yang aman.
    }
};
