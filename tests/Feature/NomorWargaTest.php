<?php

namespace Tests\Feature;

use App\Filament\Resources\AnggotaResource\Pages\EditAnggota;
use App\Filament\Resources\KeluargaResource\Pages\CreateKeluarga;
use App\Filament\Resources\KeluargaResource\Pages\EditKeluarga;
use App\Filament\Resources\KeluargaResource\Pages\ViewKeluarga;
use App\Models\Anggota;
use App\Models\Keluarga;
use App\Models\RefHubungan;
use App\Models\User;
use App\Models\ValidasiPerubahan;
use App\Models\Wilayah;
use App\Support\AturanKeluarga;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

// NIK dan No KK warga yang pindah desa, dan penyamaran untuk Admin RW.
// Semua nomor di sini fiktif.
class NomorWargaTest extends TestCase
{
    use FixturesRukunData;
    use RefreshDatabase;

    /** @var array<string, Wilayah> */
    private array $w;

    private User $admin;

    private User $rt;

    private User $rw;

    private User $desa;

    private User $rtBaru;

    private User $rwBaru;

    private User $desaBaru;

    private Wilayah $rtDesaBaru;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->seedDasar();
        foreach (['Menantu', 'Cucu', 'Orang Tua', 'Famili Lain'] as $nama) {
            RefHubungan::create(['nama' => $nama]);
        }
        $desa2 = Wilayah::create(['kode' => 'T.1.1.1.2', 'nama' => 'Desa Baru', 'level' => 'desa', 'tipe' => 'desa', 'parent_id' => $this->w['kecamatan']->id]);
        $rw2 = Wilayah::create(['kode' => 'T.1.1.1.2.1', 'nama' => 'RW 001', 'level' => 'rw', 'parent_id' => $desa2->id]);
        $this->rtDesaBaru = Wilayah::create(['kode' => 'T.1.1.1.2.1.1', 'nama' => 'RT 001', 'level' => 'rt', 'parent_id' => $rw2->id]);

        $this->admin = $this->makeUser('admin', 'superadmin', null);
        $this->rt = $this->makeUser('rt', 'admin_rt', $this->w['rt1']->id);
        $this->rw = $this->makeUser('rw', 'admin_rw', $this->w['rw']->id);
        $this->desa = $this->makeUser('desa', 'admin_desa', $this->w['desa']->id);
        $this->rtBaru = $this->makeUser('rtb', 'admin_rt', $this->rtDesaBaru->id);
        $this->rwBaru = $this->makeUser('rwb', 'admin_rw', $rw2->id);
        $this->desaBaru = $this->makeUser('desab', 'admin_desa', $desa2->id);
    }

    private function kk(): Keluarga
    {
        $this->actingAs($this->admin);
        $kk = $this->makeKeluarga($this->w['rt1']->id, '0000010101000001', [['nik' => '0000010101900001', 'hubungan' => 1], ['nik' => '0000014101900002', 'hubungan' => 2]], $this->admin->id);
        Anggota::where('id_hubungan', 2)->update(['jenis_kelamin' => 'P']);

        return $kk;
    }

    private function sahkan(User $rw, User $desa): void
    {
        foreach (ValidasiPerubahan::menunggu()->orderBy('id')->get() as $t) {
            if ($t->status === ValidasiPerubahan::STATUS_MENUNGGU_RW) {
                $this->actingAs($rw);
                $t->setujuiOlehRw($rw);
            }
            $this->actingAs($desa);
            $t->fresh()->setujuiOlehDesa($desa);
        }
    }

    private function daftarDiDesaBaru(string $noKk = '0000010101000001'): \Livewire\Features\SupportTesting\Testable
    {
        $this->actingAs($this->rtBaru);
        $orang = ['nama_lengkap' => 'Warga Pindahan', 'tempat_lahir' => 'Uji', 'tanggal_lahir' => '1990-01-01', 'status_kawin' => 'kawin', 'id_agama' => 1, 'id_pendidikan' => 1, 'id_pekerjaan' => 1, 'status_kependudukan' => 'menetap', 'profil' => []];

        return Livewire::test(CreateKeluarga::class)
            ->fillForm(['no_kk' => $noKk, 'alamat' => 'Jl. Baru', 'kode_pos' => '00000'])
            ->set('data.anggota', [
                'a' => ['nik' => '0000010101900001', 'jenis_kelamin' => 'L', 'id_hubungan' => 1] + $orang,
                'b' => ['nik' => '0000014101900002', 'jenis_kelamin' => 'P', 'id_hubungan' => 2] + $orang,
            ])
            ->call('create');
    }

    public function test_warga_yang_pindah_keluar_desa_bisa_didaftarkan_di_desa_barunya(): void
    {
        $kk = $this->kk();

        // Selama masih menetap di desa lama, nomornya tidak bisa dipakai.
        $this->daftarDiDesaBaru()->assertHasErrors(['data.no_kk', 'data.anggota.a.nik', 'data.anggota.b.nik']);

        $this->actingAs($this->rt);
        Livewire::test(ViewKeluarga::class, ['record' => $kk->id])
            ->callAction('ajukan_pindah', ['jenis_mutasi' => 'keluarga', 'tipe_tujuan' => 'keluar_desa', 'alamat_tujuan' => 'Desa Baru'])
            ->assertHasNoErrors();
        // Pengajuan pindahnya belum disahkan.
        $this->daftarDiDesaBaru()->assertHasErrors(['data.no_kk']);
        $this->sahkan($this->rw, $this->desa);
        $this->assertTrue($kk->fresh()->sudahPindah());

        $this->daftarDiDesaBaru()->assertHasNoErrors();
        $this->sahkan($this->rwBaru, $this->desaBaru);

        $baru = Keluarga::withoutGlobalScopes()->where('id_wilayah', $this->rtDesaBaru->id)->sole();
        $this->assertTrue($baru->is(Keluarga::findByNoKk('0000010101000001')));
        $this->assertSame($baru->id, Anggota::findByNik('0000010101900001')->id_keluarga);
        $this->assertSame(['pindah', 'pindah'], Anggota::withoutGlobalScopes()->where('id_keluarga', $kk->id)->pluck('status_kependudukan')->all());
        $this->assertSame(4, Anggota::withoutGlobalScopes()->count());

        // Desa lama tetap bisa membetulkan arsipnya, tetapi tidak bisa mengaktifkannya lagi.
        $this->actingAs($this->desa);
        $lama = Anggota::where('id_keluarga', $kk->id)->where('id_hubungan', 1)->sole();
        Livewire::test(EditAnggota::class, ['record' => $lama->id])->fillForm(['tempat_lahir' => 'Uji Lama'])->call('save')->assertHasNoErrors();
        $this->assertSame('Uji Lama', $lama->fresh()->tempat_lahir);
        Livewire::test(EditAnggota::class, ['record' => $lama->id])->fillForm(['status_kependudukan' => 'menetap'])->call('save')->assertHasErrors(['data.nik']);
        Livewire::test(EditKeluarga::class, ['record' => $kk->id])->fillForm(['kode_pos' => '11111'])->call('save')->assertHasNoErrors();
        Livewire::test(EditKeluarga::class, ['record' => $kk->id])->set("data.anggota.record-{$lama->id}.status_kependudukan", 'menetap')->call('save')->assertHasErrors(["data.anggota.record-{$lama->id}.nik"]);
        $this->assertSame('pindah', $lama->fresh()->status_kependudukan);
    }

    public function test_pengajuan_menetap_lagi_tidak_bisa_disahkan_bila_sudah_terdaftar_di_desa_lain(): void
    {
        $kk = $this->kk();
        Anggota::where('id_keluarga', $kk->id)->update(['status_kependudukan' => 'pindah']);
        $orang = Anggota::where('id_hubungan', 1)->sole();

        $this->actingAs($this->rt);
        Livewire::test(EditAnggota::class, ['record' => $orang->id])->fillForm(['status_kependudukan' => 'menetap'])->call('save')->assertHasNoErrors();
        $tiket = ValidasiPerubahan::menunggu()->sole();
        $this->assertNull($tiket->kendalaPengesahan());

        $this->daftarDiDesaBaru()->assertHasNoErrors();
        $this->assertStringContainsString('NIK ini sudah dipakai', (string) $tiket->fresh()->kendalaPengesahan());
    }

    public function test_warga_yang_kembali_ke_kk_lamanya_diarahkan_mengubah_status(): void
    {
        $kk = $this->kk();
        Anggota::where('id_keluarga', $kk->id)->update(['status_kependudukan' => 'pindah']);

        $this->assertNull(Anggota::pesanNikBentrok('0000010101900001'));
        $this->assertStringContainsString('Ubah statusnya ke Menetap', (string) Anggota::pesanNikBentrok('0000010101900001', idKeluarga: $kk->id));
        $this->assertStringContainsString('ubah status anggotanya ke Menetap', (string) Keluarga::pesanNoKkBentrok('0000010101000001', idRt: $this->w['rt1']->id));
        $this->assertNull(Keluarga::pesanNoKkBentrok('0000010101000001', idRt: $this->w['rt2']->id));
    }

    public function test_database_tetap_menolak_nik_ganda_untuk_warga_yang_belum_pindah(): void
    {
        $this->kk();
        $this->expectException(UniqueConstraintViolationException::class);
        $this->makeKeluarga($this->w['rt2']->id, '0000010101000002', [['nik' => '0000010101900001', 'hubungan' => 1]], $this->admin->id);
    }

    public function test_admin_rw_tidak_pernah_menerima_nomor_penuh(): void
    {
        $kk = $this->kk();
        $anggota = Anggota::where('id_hubungan', 1)->sole();
        $rahasia = ['0000010101000001', '0000010101900001', '0000014101900002'];
        $halaman = ["/admin/keluarga/{$kk->id}", "/admin/keluarga/{$kk->id}/edit", "/admin/anggota/{$anggota->id}", "/admin/anggota/{$anggota->id}/edit", route('keluarga.cetak', $kk), route('wilayah.cetak-warga', $this->w['rw'])];

        foreach ($halaman as $url) {
            $isi = (string) $this->actingAs($this->rw)->get($url)->assertOk()->getContent();
            foreach ($rahasia as $nomor) {
                $this->assertStringNotContainsString($nomor, $isi, $url);
            }
            $this->assertStringContainsString('00001', $isi, $url);
        }
        $this->actingAs($this->rt)->get(route('keluarga.cetak', $kk))->assertSee($rahasia[0])->assertSee($rahasia[1]);
    }

    public function test_admin_rw_tetap_bisa_mengubah_data_tanpa_merusak_nomor(): void
    {
        $kk = $this->kk();
        $anggota = Anggota::where('id_hubungan', 1)->sole();
        $this->actingAs($this->rw);
        Livewire::test(EditKeluarga::class, ['record' => $kk->id])
            ->assertFormFieldIsDisabled('no_kk')
            ->set('data.no_kk', '0000099999999999')
            ->set("data.anggota.record-{$anggota->id}.nik", '0000099999999998')
            ->fillForm(['kode_pos' => '22222'])
            ->call('save')->assertHasNoErrors();
        Livewire::test(EditAnggota::class, ['record' => $anggota->id])->fillForm(['tempat_lahir' => 'Kota Uji'])->call('save')->assertHasNoErrors();
        $this->sahkan($this->rw, $this->desa);

        $this->assertSame(['0000010101000001', '22222'], [$kk->fresh()->no_kk, $kk->fresh()->kode_pos]);
        $this->assertSame(['0000010101900001', 'Kota Uji'], [$anggota->fresh()->nik, $anggota->fresh()->tempat_lahir]);
    }

    public function test_isian_yang_bergantung_umur_menunggu_tanggal_lahir(): void
    {
        $this->actingAs($this->rt);
        $f = Livewire::test(CreateKeluarga::class);
        $k = array_key_first($f->get('data.anggota'));
        $bergantung = ['status_kawin', 'id_pendidikan', 'id_pekerjaan', 'penghasilan_bulanan'];
        foreach ($bergantung as $kolom) {
            $f->assertFormFieldIsDisabled("anggota.{$k}.{$kolom}");
        }
        $f->set("data.anggota.{$k}.nik", '0000010101900001');
        foreach ($bergantung as $kolom) {
            $f->assertFormFieldIsEnabled("anggota.{$k}.{$kolom}");
        }

        $urutan = array_keys($f->instance()->form->getComponent("anggota.{$k}.nik")->getContainer()->getFlatFields(withHidden: true));
        $this->assertSame(['nik', 'nama_lengkap', 'jenis_kelamin', 'tempat_lahir', 'tanggal_lahir', 'status_kependudukan', 'profil.tanggal_meninggal', 'id_hubungan', 'status_kawin', 'id_agama', 'id_pendidikan', 'id_pekerjaan', 'penghasilan_bulanan', 'nama_ayah', 'nama_ibu'], array_slice($urutan, 0, 15));

        $hubungan = RefHubungan::pluck('nama', 'id')->all();
        $this->assertArrayNotHasKey(RefHubungan::ISTRI, AturanKeluarga::pilihan('id_hubungan', $hubungan, ['jenis_kelamin' => 'L'], null));
        $this->assertArrayHasKey(RefHubungan::ISTRI, AturanKeluarga::pilihan('id_hubungan', $hubungan, ['jenis_kelamin' => 'P'], null));
        $this->assertSame(['kawin'], array_keys(AturanKeluarga::pilihan('status_kawin', ['belum_kawin' => '', 'kawin' => ''], ['id_hubungan' => RefHubungan::ISTRI], null)));
    }
}
