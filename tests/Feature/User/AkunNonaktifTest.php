<?php

namespace Tests\Feature\User;

use App\Models\Gelombang;
use App\Models\Guru;
use App\Models\Jurusan;
use App\Models\LokasiPkl;
use App\Models\Perusahaan;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * B6 — Dampak akun berstatus nonaktif (UAT 26 Nov — AK-2a/AK-2b).
 */
class AkunNonaktifTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['nama' => 'admin']);
        Role::firstOrCreate(['id' => 2], ['nama' => 'guru']);
        Role::firstOrCreate(['id' => 3], ['nama' => 'siswa']);
    }

    protected function admin(): User
    {
        return User::factory()->create([
            'role_id' => 1,
            'username' => 'admin_test',
            'name' => 'Administrator',
        ]);
    }

    /** User guru + profil guru. */
    protected function guruUser(string $username = '198701012010011001'): User
    {
        $user = User::factory()->create([
            'role_id' => 2,
            'username' => $username,
            'name' => 'Guru Test',
        ]);

        Guru::create(['user_id' => $user->id, 'nip' => $username]);

        return $user;
    }

    /**
     * User siswa + profil lengkap (terkonfirmasi) + penempatan PKL active.
     * Jika $guru diberikan, penempatan dibimbingi guru tersebut.
     */
    protected function siswaUser(?User $guru = null, bool $placed = true): User
    {
        $jurusan = Jurusan::firstOrCreate(['kode' => 'TJKT'], ['nama' => 'Teknik Jaringan Komputer dan Telekomunikasi']);
        $gelombang = Gelombang::firstOrCreate(
            ['tahun_ajaran' => '2026/2027', 'nama' => 'Gelombang Aktif'],
            [
                'daftar_mulai' => now()->subDays(5)->toDateString(),
                'daftar_selesai' => now()->addDays(5)->toDateString(),
                'praktik_mulai' => now()->subDays(5)->toDateString(),
                'praktik_selesai' => now()->addDays(5)->toDateString(),
            ],
        );

        $user = User::factory()->create([
            'role_id' => 3,
            'username' => 'siswa_test_'.uniqid(),
            'name' => 'Siswa Test',
            'email' => 'siswa_'.uniqid().'@test.com',
        ]);

        $siswa = Siswa::create([
            'user_id' => $user->id,
            'jurusan_id' => $jurusan->id,
            'gelombang_id' => $gelombang->id,
            'nis' => $user->username,
            'jenis_kelamin' => 'L',
            'kelas' => 'XII TJKT 1',
            'telp' => '081234567890',
            'alamat' => 'Jl. Test',
            'nama_ortu' => 'Ortu Test',
            'telp_ortu' => '081298765432',
            'alamat_ortu' => 'Jl. Test',
            'profil_confirmed_at' => now(),
        ]);

        if ($placed) {
            $perusahaan = Perusahaan::firstOrCreate(['nama' => 'PT Test'], ['alamat' => 'Jl. Test', 'kuota' => 10]);
            $perusahaan->jurusan()->syncWithoutDetaching($jurusan->id);

            $guruProfil = $guru?->guru;

            LokasiPkl::create([
                'siswa_id' => $siswa->id,
                'guru_id' => $guruProfil?->id,
                'perusahaan_id' => $perusahaan->id,
                'gelombang_id' => $gelombang->id,
                'status' => 'active',
            ]);
        }

        return $user;
    }

    public function test_nonaktifkan_guru_masih_membimbing_memberi_warning(): void
    {
        $admin = $this->admin();
        $guru = $this->guruUser();
        $this->siswaUser($guru);

        $response = $this->actingAs($admin, 'sanctum')
            ->putJson("/api/users/{$guru->id}", ['status' => 'nonaktif'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'nonaktif')
            ->assertJsonPath('siswa_bimbingan_count', 1)
            ->assertJsonPath('sesi_dicabut', true);

        $this->assertStringContainsString('masih membimbing', $response->json('warning'));
    }

    public function test_nonaktifkan_guru_tanpa_bimbingan_tanpa_warning(): void
    {
        $admin = $this->admin();
        $guru = $this->guruUser();

        $response = $this->actingAs($admin, 'sanctum')
            ->putJson("/api/users/{$guru->id}", ['status' => 'nonaktif'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'nonaktif')
            ->assertJsonPath('siswa_bimbingan_count', 0);

        $this->assertArrayNotHasKey('warning', $response->json());
    }

    public function test_nonaktifkan_siswa_pkl_aktif_membatalkan_penempatan(): void
    {
        $admin = $this->admin();
        $siswa = $this->siswaUser();
        $siswaId = Siswa::where('user_id', $siswa->id)->first()->id;

        $response = $this->actingAs($admin, 'sanctum')
            ->putJson("/api/users/{$siswa->id}", ['status' => 'nonaktif'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'nonaktif')
            ->assertJsonPath('lokasi_dibatalkan', 1)
            ->assertJsonPath('siswa_masih_pkl', true);

        $this->assertStringContainsString('dibatalkan', $response->json('warning'));

        $this->assertDatabaseHas('lokasi_pkl', [
            'siswa_id' => $siswaId,
            'status' => 'cancelled',
        ]);
    }

    public function test_nonaktifkan_siswa_mencabut_token_sesi_mobile(): void
    {
        $admin = $this->admin();
        $siswa = $this->siswaUser();
        $token = $siswa->createToken('mobile')->plainTextToken;

        // Token masih sah sebelum penonaktifan.
        $this->withToken($token)->getJson('/api/absensi')->assertStatus(200);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/users/{$siswa->id}", ['status' => 'nonaktif'])
            ->assertStatus(200)
            ->assertJsonPath('sesi_dicabut', true);

        // Seluruh token milik siswa terhapus.
        $this->assertDatabaseCount('personal_access_tokens', 0);

        // Lepas cache guard agar request berikutnya membaca token dari header lagi.
        $this->app['auth']->forgetGuards();

        // Token lama otomatis logout (auto-logout mobile).
        $this->withToken($token)->getJson('/api/absensi')->assertStatus(401);
    }

    public function test_siswa_nonaktif_ditolak_presensi(): void
    {
        $siswa = $this->siswaUser();
        $siswa->update(['status' => 'nonaktif']);

        $this->actingAs($siswa, 'sanctum')
            ->postJson('/api/absensi', ['status' => 'hadir'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'AKUN_NONAKTIF');
    }

    public function test_siswa_nonaktif_ditolak_pengajuan_pkl(): void
    {
        $siswa = $this->siswaUser();
        $siswa->update(['status' => 'nonaktif']);

        $this->actingAs($siswa, 'sanctum')
            ->postJson('/api/pengajuan-pkl', [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'AKUN_NONAKTIF');
    }

    public function test_siswa_nonaktif_can_presensi_false(): void
    {
        $siswa = $this->siswaUser();
        $siswa->update(['status' => 'nonaktif']);

        $this->actingAs($siswa, 'sanctum')
            ->getJson('/api/siswa/me')
            ->assertStatus(200)
            ->assertJsonPath('data.can_presensi', false);
    }

    public function test_siswa_aktif_dengan_pkl_dalam_periode_tetap_bisa_presensi(): void
    {
        $siswa = $this->siswaUser();

        $this->actingAs($siswa, 'sanctum')
            ->getJson('/api/siswa/me')
            ->assertStatus(200)
            ->assertJsonPath('data.can_presensi', true);
    }

    public function test_aktifkan_kembali_user_tanpa_dampak_dan_tanpa_cabut_sesi(): void
    {
        $admin = $this->admin();
        $siswa = $this->siswaUser();

        // Nonaktifkan lalu aktifkan kembali.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/users/{$siswa->id}", ['status' => 'nonaktif'])
            ->assertStatus(200);

        $response = $this->actingAs($admin, 'sanctum')
            ->putJson("/api/users/{$siswa->id}", ['status' => 'aktif'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'aktif');

        $this->assertArrayNotHasKey('warning', $response->json());
        $this->assertArrayNotHasKey('sesi_dicabut', $response->json());
    }
}
