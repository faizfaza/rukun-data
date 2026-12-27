<?php

namespace Tests\Feature;

use App\Filament\Resources\AnggotaResource\Pages\EditAnggota;
use App\Filament\Resources\KeluargaResource\Pages\CreateKeluarga;
use App\Filament\Resources\KeluargaResource\Pages\EditKeluarga;
use App\Filament\Resources\KeluargaResource\Pages\ViewKeluarga;
use App\Filament\Resources\ValidasiPerubahanResource\Pages\ListValidasiPerubahans;
use App\Filament\Widgets\RingkasanWidget;
use App\Models\Anggota;
use App\Models\AuditLog;
use App\Models\Keluarga;
use App\Models\NotifikasiValidasi;
use App\Models\RefHubungan;
use App\Models\User;
use App\Models\ValidasiPerubahan;
use App\Models\Wilayah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

// Alur RT -> RW -> Desa: pengajuan tidak saling menimpa, bisa diperbaiki, dan
// data hanya berubah bersama status tiketnya. NIK dan No KK di sini fiktif.
class AlurPersetujuanTest extends TestCase
{
    use FixturesRukunData;
    use RefreshDatabase;

    /** @var array<string, Wilayah> */
    private array $w;

    private User $rt;

    private User $rtDua;

    private User $rw;

    private User $desa;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->seedDasar();
        foreach (['Menantu', 'Cucu', 'Orang Tua', 'Famili Lain'] as $nama) {
            RefHubungan::create(['nama' => $nama]);
        }
        $this->rt = $this->makeUser('rt', 'admin_rt', $this->w['rt1']->id);
        $this->rtDua = $this->makeUser('rt2', 'admin_rt', $this->w['rt2']->id);
        $this->rw = $this->makeUser('rw', 'admin_rw', $this->w['rw']->id);
        $this->desa = $this->makeUser('desa', 'admin_desa', $this->w['desa']->id);
        $this->admin = $this->makeUser('admin', 'superadmin', null);
    }

    /** Kepala (L), istri (P), dan anak yang sudah resmi. */
    private function kk(int $n = 1, string $rt = 'rt1', int $anggota = 3): Keluarga
    {
        $this->actingAs($this->admin);
        $orang = array_map(fn (int $i): array => ['nik' => sprintf('00000%02d%09d', $n, $i), 'hubungan' => $i], range(1, $anggota));
        $kk = $this->makeKeluarga($this->w[$rt]->id, sprintf('00000%011d', $n), $orang, $this->admin->id);
        Anggota::where('id_keluarga', $kk->id)->where('id_hubungan', 2)->update(['jenis_kelamin' => 'P']);
        Anggota::where('id_keluarga', $kk->id)->where('id_hubungan', 3)->first()?->update(['nama_ayah' => 'Anggota 0', 'nama_ibu' => 'Anggota 1']);

        return $kk;
    }

    private function orang(Keluarga $kk, int $hubungan): Anggota
    {
        return Anggota::withoutGlobalScopes()->where('id_keluarga', $kk->id)->where('id_hubungan', $hubungan)->sole();
    }

    private function sahkan(ValidasiPerubahan $t): void
    {
        $t = $t->fresh();
        if ($t->status === ValidasiPerubahan::STATUS_MENUNGGU_RW) {
            $this->actingAs($this->rw);
            $t->setujuiOlehRw($this->rw);
        }
        $this->actingAs($this->desa);
        $t->fresh()->setujuiOlehDesa($this->desa);
    }

    private function sahkanSemua(): void
    {
        ValidasiPerubahan::menunggu()->orderBy('id')->get()->each(fn (ValidasiPerubahan $t) => $this->sahkan($t));
    }

    private function kkBaruOlehRt(): Keluarga
    {
        $this->actingAs($this->rt);

        return $this->makeKeluarga($this->w['rt1']->id, '0000099999999999', [['nik' => '0000099999999991', 'hubungan' => 1]], $this->rt->id);
    }

    /** @param array<string, mixed> $data */
    private function pindah(Keluarga $kk, array $data, ?User $oleh = null): Testable
    {
        $this->actingAs($oleh ?? $this->rt);

        return Livewire::test(ViewKeluarga::class, ['record' => $kk->id])->callAction('ajukan_pindah', ['jenis_mutasi' => 'anggota', ...$data]);
    }

    public function test_dua_pengajuan_untuk_data_yang_sama_tidak_saling_menimpa(): void
    {
        $kk = $this->kk();
        $anak = $this->orang($kk, 3);
        $this->actingAs($this->rt);
        Keluarga::find($kk->id)->update(['alamat' => 'Alamat Baru']);
        Keluarga::find($kk->id)->update(['kode_pos' => '11111']);
        Anggota::find($anak->id)->update(['profil' => ['nama_sekolah' => 'SD Uji']]);
        Anggota::find($anak->id)->update(['profil' => ['nomor_akta_lahir' => 'UJI-1']]);
        $this->assertSame(4, ValidasiPerubahan::menunggu()->count());

        $this->sahkanSemua();
        $kk = $kk->fresh();
        $this->assertSame(['Alamat Baru', '11111'], [$kk->alamat, $kk->kode_pos]);
        $this->assertEqualsCanonicalizing(['nama_sekolah' => 'SD Uji', 'nomor_akta_lahir' => 'UJI-1'], $anak->fresh()->profil);
    }

    public function test_pengajuan_yang_sama_tidak_dikirim_dua_kali_dan_terlihat_di_halaman_kk(): void
    {
        $kk = $this->kk();
        $this->actingAs($this->rt);
        Keluarga::find($kk->id)->update(['alamat' => 'Alamat Baru']);
        Keluarga::find($kk->id)->update(['alamat' => 'Alamat Baru']);
        $this->assertSame(1, ValidasiPerubahan::menunggu()->count());

        foreach ([ViewKeluarga::class, EditKeluarga::class] as $halaman) {
            Livewire::test($halaman, ['record' => $kk->id])->assertSee('1 pengajuan masih menunggu persetujuan');
        }
        Livewire::test(EditAnggota::class, ['record' => $this->orang($kk, 1)->id])->assertSee('1 pengajuan masih menunggu persetujuan');
    }

    private function gantiKepala(Keluarga $kk, Anggota $lama, Anggota $baru, int $hubunganLama): Testable
    {
        return Livewire::test(EditKeluarga::class, ['record' => $kk->id])
            ->set("data.anggota.record-{$lama->id}.id_hubungan", $hubunganLama)
            ->set("data.anggota.record-{$baru->id}.id_hubungan", 1)
            ->call('save');
    }

    public function test_admin_mengganti_kepala_dalam_urutan_apa_pun(): void
    {
        $kk = $this->kk(anggota: 1);
        $ayah = $this->orang($kk, 1);
        $anak = Anggota::create([...$ayah->only(['id_keluarga', 'tempat_lahir', 'jenis_kelamin', 'status_kawin', 'id_agama', 'id_pendidikan', 'id_pekerjaan']), 'nik' => '0000001000000009', 'nama_lengkap' => 'Anak', 'tanggal_lahir' => '2000-01-01', 'id_hubungan' => 3]);

        $this->gantiKepala($kk, $ayah, $anak, 6)->assertHasNoErrors();
        $this->assertSame([6, 1], [(int) $ayah->fresh()->id_hubungan, (int) $anak->fresh()->id_hubungan]);
        $this->gantiKepala($kk, $anak, $ayah, 3)->assertHasNoErrors();
        $this->assertSame([1, 3], [(int) $ayah->fresh()->id_hubungan, (int) $anak->fresh()->id_hubungan]);
        $this->assertSame($kk->id, (int) $ayah->fresh()->kepala_lock);

        // Dua kepala: pesan yang jelas, bukan halaman error.
        Livewire::test(EditKeluarga::class, ['record' => $kk->id])->set("data.anggota.record-{$anak->id}.id_hubungan", 1)->call('save')->assertHasErrors(['data.anggota']);
    }

    public function test_rt_mengganti_kepala_lewat_satu_tiket(): void
    {
        $kk = $this->kk();
        [$ayah, $ibu] = [$this->orang($kk, 1), $this->orang($kk, 2)];
        $this->actingAs($this->rt);
        Livewire::test(EditKeluarga::class, ['record' => $kk->id])
            ->set("data.anggota.record-{$ayah->id}.status_kependudukan", 'meninggal')
            ->set("data.anggota.record-{$ayah->id}.id_hubungan", 7)
            ->set("data.anggota.record-{$ibu->id}.id_hubungan", 1)
            ->call('save')->assertHasNoErrors();

        // Belum disahkan: kepala lama masih kepala yang sah.
        $this->assertSame([1, 2], [(int) $ayah->fresh()->id_hubungan, (int) $ibu->fresh()->id_hubungan]);
        $this->assertSame($kk->id, (int) $ayah->fresh()->kepala_lock);
        $tiket = ValidasiPerubahan::menunggu()->get()->keyBy('id_record');
        $this->assertCount(2, $tiket);
        $this->assertSame(['Status Kependudukan'], array_column($tiket[$ayah->id]->payloadData['perubahan'], 'label'));
        $this->assertContains("Hubungan Keluarga ({$ayah->nama_lengkap})", array_column($tiket[$ibu->id]->payloadData['perubahan'], 'label'));

        $this->sahkan($tiket[$ibu->id]);
        $this->assertSame([7, 1], [(int) $ayah->fresh()->id_hubungan, (int) $ibu->fresh()->id_hubungan]);
        $this->sahkan($tiket[$ayah->id]);
        $this->assertSame([7, 'meninggal'], [(int) $ayah->fresh()->id_hubungan, $ayah->fresh()->status_kependudukan]);
        $this->assertSame([null, $kk->id], [$ayah->fresh()->kepala_lock, (int) $ibu->fresh()->kepala_lock]);
        $this->assertSame('Anggota 0', $this->orang($kk, 3)->nama_ayah);
    }

    public function test_ganti_kepala_yang_ditolak_tidak_mengubah_apa_pun(): void
    {
        $kk = $this->kk();
        [$ayah, $ibu] = [$this->orang($kk, 1), $this->orang($kk, 2)];
        $this->actingAs($this->rt);
        $this->gantiKepala($kk, $ayah, $ibu, 7)->assertHasNoErrors();
        $tiket = ValidasiPerubahan::menunggu()->sole();
        $this->actingAs($this->rw);
        $tiket->tolak($this->rw, 'Belum ada surat kematian');
        $this->assertSame([1, 2, $kk->id], [(int) $ayah->fresh()->id_hubungan, (int) $ibu->fresh()->id_hubungan, (int) $ayah->fresh()->kepala_lock]);
    }

    public function test_tiket_tidak_disetujui_bila_datanya_gagal_masuk(): void
    {
        $kk = $this->kk();
        $this->actingAs($this->rt);
        Anggota::find($this->orang($kk, 2)->id)->update(['nik' => '0000077777777777']);
        Anggota::find($this->orang($kk, 3)->id)->update(['nik' => '0000077777777777']);
        [$a, $b] = ValidasiPerubahan::orderBy('id')->get()->all();
        $this->sahkan($a);
        $this->actingAs($this->rw);
        $b->setujuiOlehRw($this->rw);

        $this->actingAs($this->desa);
        Livewire::test(ListValidasiPerubahans::class)->callTableAction('setujuiDesa', $b->id, ['catatan_desa' => '']);
        $this->assertSame(ValidasiPerubahan::STATUS_MENUNGGU_DESA, $b->fresh()->status);
        $this->assertStringContainsString('NIK', (string) $b->fresh()->kendalaPengesahan());
    }

    public function test_kk_ditolak_bisa_diperbaiki_dan_diajukan_ulang(): void
    {
        $lama = $this->kkBaruOlehRt();
        $tiket = ValidasiPerubahan::menunggu()->sole();
        $this->actingAs($this->rw);
        $tiket->tolak($this->rw, 'Alamat salah');

        $this->actingAs($this->rt);
        $this->assertTrue($tiket->fresh()->bolehDiperbaikiOleh($this->rt));
        $this->assertFalse($tiket->fresh()->bolehDiperbaikiOleh($this->rtDua));
        $this->get('/admin/konfirmasi-pengajuan?tiket='.$tiket->id)->assertOk()->assertSee('Perbaiki');

        $f = Livewire::withQueryParams(['perbaiki' => $tiket->id])->test(CreateKeluarga::class)
            ->assertSee('Alasan penolakan sebelumnya: Alamat salah')
            ->assertSet('data.no_kk', '0000099999999999')
            ->assertSet('data.alamat', 'Jl. Uji No. 1');
        $k = array_key_first($f->get('data.anggota'));
        $f->assertSet("data.anggota.{$k}.nik", '0000099999999991')
            ->set('data.alamat', 'Alamat Betul')->call('create')->assertHasNoErrors();

        $this->assertNull(Keluarga::withTrashed()->find($lama->id));
        $this->sahkanSemua();
        $this->assertSame('Alamat Betul', Keluarga::sole()->alamat);
        $this->assertSame(1, Anggota::count());
    }

    public function test_kk_yang_pernah_resmi_tetap_harus_dipulihkan(): void
    {
        $kk = $this->kk();
        $kk->delete();
        $this->assertFalse($kk->fresh()->pengajuanGagal());
        $this->actingAs($this->rt);
        Livewire::test(CreateKeluarga::class)->set('data.no_kk', $kk->no_kk)->assertHasErrors(['data.no_kk']);

        // Pemulihan oleh RT menunggu persetujuan, dengan satu tiket saja.
        Keluarga::withTrashed()->find($kk->id)->restore();
        $this->assertSame(0, Keluarga::count());
        $this->assertSame('restored', ValidasiPerubahan::menunggu()->sole()->aksi);
        $this->sahkanSemua();
        $this->assertSame(1, Keluarga::count());
    }

    public function test_rt_memulihkan_anggota_lewat_persetujuan_dan_tercatat(): void
    {
        $kk = $this->kk();
        $this->orang($kk, 3)->delete();
        $this->actingAs($this->rt);
        Livewire::test(ViewKeluarga::class, ['record' => $kk->id])->callAction('pulihkan_anggota');
        $this->assertSame(2, Anggota::count());
        $this->assertSame('restored', AuditLog::where('nama_tabel', 'anggota')->latest('id')->value('aksi'));
        $this->sahkan(ValidasiPerubahan::menunggu()->sole());
        $this->assertSame(3, Anggota::count());
    }

    public function test_pindah_sekeluarga_tidak_mengubah_yang_sudah_meninggal(): void
    {
        $kk = $this->kk();
        Anggota::whereKey($this->orang($kk, 2)->id)->update(['status_kependudukan' => 'meninggal']);
        $this->pindah($kk, ['jenis_mutasi' => 'keluarga', 'tipe_tujuan' => 'keluar_desa', 'alamat_tujuan' => 'Luar'])->assertHasNoActionErrors();
        $this->sahkanSemua();
        $this->assertSame([1 => 'pindah', 2 => 'meninggal', 3 => 'pindah'], Anggota::orderBy('id')->pluck('status_kependudukan', 'id_hubungan')->all());
    }

    public function test_dashboard_dan_cetakan_membedakan_data_yang_belum_disahkan(): void
    {
        $kk = $this->kk();
        Anggota::whereKey($this->orang($kk, 1)->id)->update(['status_kependudukan' => 'meninggal']);
        $baru = $this->kkBaruOlehRt();
        Anggota::create([...$this->orang($kk, 3)->only(['id_keluarga', 'tempat_lahir', 'jenis_kelamin', 'status_kawin', 'id_agama', 'id_pendidikan', 'id_pekerjaan', 'id_hubungan']), 'nik' => '0000055555555555', 'nama_lengkap' => 'Baru', 'tanggal_lahir' => '1995-01-01']);

        $angka = function (): array {
            $data = (fn (): array => $this->getViewData())->call(new RingkasanWidget);

            return array_column($data['stats'], 'value', 'key');
        };
        $this->actingAs($this->desa);
        $this->assertSame(['keluarga' => 1, 'warga_menetap' => 2, 'usia_produktif' => 2, 'warga_pindah' => 0], $angka());

        $this->get(route('keluarga.cetak', $baru))->assertOk()->assertSee('Belum disahkan desa');
        $this->get(route('keluarga.cetak', $kk))->assertOk()->assertDontSee('Belum disahkan desa')->assertSee('(menunggu persetujuan)');

        $this->sahkanSemua();
        $this->actingAs($this->admin);
        $this->assertSame(['keluarga' => 2, 'warga_menetap' => 4, 'usia_produktif' => 4, 'warga_pindah' => 0], $angka());
        $baru->fresh()->delete();
        $this->assertSame(3, $angka()['warga_menetap']);
    }

    public function test_pengaju_membatalkan_pengajuannya_sendiri(): void
    {
        $kk = $this->kk();
        $this->kkBaruOlehRt();
        Keluarga::find($kk->id)->update(['alamat' => 'Alamat Baru']);
        [$tambah, $ubah] = ValidasiPerubahan::orderBy('id')->get()->all();
        $this->assertFalse($ubah->bolehDibatalkanOleh($this->rtDua));

        Livewire::test(ListValidasiPerubahans::class)->callTableAction('batalkan', $ubah->id)->callTableAction('batalkan', $tambah->id);
        $this->assertSame(['dibatalkan', 'dibatalkan'], [$tambah->fresh()->status, $ubah->fresh()->status]);
        $this->assertSame([1, 'Jl. Uji No. 1'], [Keluarga::count(), $kk->fresh()->alamat]);
        $this->assertFalse($ubah->fresh()->bolehDiverifikasiRwOleh($this->rw));
        $this->assertTrue($tambah->fresh()->bolehDiperbaikiOleh($this->rt));
        $this->get('/admin/konfirmasi-pengajuan?tiket='.$ubah->id)->assertOk()->assertSee('Pengajuan ini sudah dibatalkan');
    }

    public function test_tanggal_meninggal_hanya_untuk_yang_meninggal(): void
    {
        $kk = $this->kk();
        $ayah = $this->orang($kk, 1);
        $f = Livewire::test(EditAnggota::class, ['record' => $ayah->id])->assertFormFieldHidden('profil.tanggal_meninggal')
            ->set('data.status_kependudukan', 'meninggal')->assertFormFieldVisible('profil.tanggal_meninggal')
            ->set('data.profil.tanggal_meninggal', '1980-01-01')->call('save')->assertHasErrors(['data.profil.tanggal_meninggal']);
        $f->set('data.profil.tanggal_meninggal', '2026-01-02')->call('save')->assertHasNoErrors();
        $this->assertSame('2026-01-02', $ayah->fresh()->profil['tanggal_meninggal']);
        $ayah->fresh()->update(['status_kependudukan' => 'menetap']);
        $this->assertArrayNotHasKey('tanggal_meninggal', $ayah->fresh()->profil ?? []);
    }

    public function test_pindah_antar_rt_masuk_ke_kk_yang_sudah_ada(): void
    {
        $asal = $this->kk();
        $tujuan = $this->kk(2, 'rt2', 1);
        $anak = $this->orang($asal, 3);
        Anggota::whereKey($anak->id)->update(['jenis_kelamin' => 'P', 'status_kawin' => 'belum_kawin']);
        $isian = ['id_anggota' => $anak->id, 'tipe_tujuan' => 'dalam_desa', 'id_wilayah_tujuan' => $this->w['rt2']->id, 'cara_kk' => 'ada', 'id_hubungan_tujuan' => 2];

        $this->pindah($asal, [...$isian, 'no_kk_tujuan' => '0000000000000088'])->assertHasActionErrors(['no_kk_tujuan']);
        $this->pindah($asal, [...$isian, 'no_kk_tujuan' => $tujuan->no_kk])->assertHasNoActionErrors();
        $this->assertSame($asal->id, (int) $anak->fresh()->id_keluarga);
        $this->pindah($asal, [...$isian, 'no_kk_tujuan' => $tujuan->no_kk])->assertHasActionErrors(['jenis_mutasi']);

        $tiket = ValidasiPerubahan::menunggu()->sole();
        $this->assertStringNotContainsString($tujuan->no_kk, json_encode($tiket->payloadData['perubahan']));
        $this->sahkan($tiket);
        $anak = $anak->fresh();
        $this->assertSame([$tujuan->id, 2, 'kawin', 'menetap'], [(int) $anak->id_keluarga, (int) $anak->id_hubungan, $anak->status_kawin, $anak->status_kependudukan]);

        $this->actingAs($this->rtDua);
        $this->assertSame(2, Anggota::resmi()->count());
        $this->assertSame('Warga baru di RT 002', NotifikasiValidasi::where('id_pengguna', $this->rtDua->id)->value('judul'));
    }

    public function test_kepala_pindah_antar_rt_membuat_kk_baru_dan_digantikan(): void
    {
        $asal = $this->kk();
        [$ayah, $ibu, $anak] = [$this->orang($asal, 1), $this->orang($asal, 2), $this->orang($asal, 3)];
        $isian = ['id_anggota' => $ayah->id, 'tipe_tujuan' => 'dalam_desa', 'id_wilayah_tujuan' => $this->w['rt2']->id, 'cara_kk' => 'baru', 'alamat_tujuan' => 'Jl. Baru'];

        $this->pindah($asal, [...$isian, 'no_kk_tujuan' => '0000000000000077'])->assertHasActionErrors(['id_kepala_pengganti']);
        $this->pindah($asal, [...$isian, 'no_kk_tujuan' => $asal->no_kk, 'id_kepala_pengganti' => $anak->id])->assertHasActionErrors(['no_kk_tujuan']);
        $this->pindah($asal, [...$isian, 'no_kk_tujuan' => '0000000000000077', 'id_kepala_pengganti' => $anak->id])->assertHasNoActionErrors();
        $this->sahkanSemua();

        $baru = Keluarga::withoutGlobalScopes()->where('id_wilayah', $this->w['rt2']->id)->sole();
        $this->assertSame(['0000000000000077', 'Jl. Baru', '70000'], [$baru->no_kk, $baru->alamat, $baru->kode_pos]);
        $this->assertSame([$baru->id, 1, $baru->id], [(int) $ayah->fresh()->id_keluarga, (int) $ayah->fresh()->id_hubungan, (int) $ayah->fresh()->kepala_lock]);
        // Anak menjadi kepala, jadi ibunya tercatat sebagai Orang Tua.
        $this->assertSame([1, 6], [(int) $anak->fresh()->id_hubungan, (int) $ibu->fresh()->id_hubungan]);
    }

    public function test_admin_memindahkan_langsung_dan_keluar_desa_hanya_ditandai(): void
    {
        $asal = $this->kk();
        [$ayah, $ibu, $anak] = [$this->orang($asal, 1), $this->orang($asal, 2), $this->orang($asal, 3)];
        $this->pindah($asal, ['id_anggota' => $anak->id, 'tipe_tujuan' => 'dalam_desa', 'id_wilayah_tujuan' => $this->w['rt1']->id, 'cara_kk' => 'baru', 'no_kk_tujuan' => '0000000000000066', 'alamat_tujuan' => 'Jl. Pecah KK'], $this->desa)->assertHasNoActionErrors();
        $this->assertNotSame($asal->id, (int) $anak->fresh()->id_keluarga);

        $this->pindah($asal, ['id_anggota' => $ayah->id, 'tipe_tujuan' => 'keluar_desa', 'alamat_tujuan' => 'Luar', 'id_kepala_pengganti' => $ibu->id], $this->desa)->assertHasNoActionErrors();
        $this->assertSame([$asal->id, 'pindah', 7], [(int) $ayah->fresh()->id_keluarga, $ayah->fresh()->status_kependudukan, (int) $ayah->fresh()->id_hubungan]);
        $this->assertSame(1, (int) $ibu->fresh()->id_hubungan);

        // Tinggal satu orang: harus pindah sekeluarga.
        $this->pindah($asal, ['id_anggota' => $ibu->id, 'tipe_tujuan' => 'keluar_desa', 'alamat_tujuan' => 'Luar'], $this->desa)->assertHasActionErrors(['id_anggota']);
    }
}
