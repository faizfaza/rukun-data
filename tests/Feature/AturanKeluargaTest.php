<?php

namespace Tests\Feature;

use App\Filament\Resources\AnggotaResource\Pages\EditAnggota;
use App\Filament\Resources\KeluargaResource\Pages\CreateKeluarga;
use App\Filament\Resources\KeluargaResource\Pages\EditKeluarga;
use App\Models\Anggota;
use App\Models\Keluarga;
use App\Models\RefHubungan;
use App\Models\RefPendidikan;
use App\Models\ValidasiPerubahan;
use App\Support\AturanKeluarga;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

// Isian otomatis dan aturan antaranggota dalam satu KK. NIK di sini fiktif.
class AturanKeluargaTest extends TestCase
{
    use FixturesRukunData;
    use RefreshDatabase;

    private function buka(): Testable
    {
        $w = $this->seedDasar();
        $this->actingAs($this->makeUser('petugas-rt1', 'admin_rt', $w['rt1']->id));

        return Livewire::test(CreateKeluarga::class);
    }

    private function kunci(Testable $f, int $urutan): string
    {
        return (string) array_keys($f->get('data.anggota'))[$urutan];
    }

    private function tambah(Testable $f): string
    {
        $anggota = $f->get('data.anggota');
        $anggota['baru'.count($anggota)] = ['status_kependudukan' => 'menetap'];
        $f->set('data.anggota', $anggota);

        return (string) array_key_last($f->get('data.anggota'));
    }

    /** @return array<string, mixed> */
    private function orang(array $ubah = []): array
    {
        return [
            'nik' => '0000010101800001', 'nama_lengkap' => 'Budi Uji', 'status_kependudukan' => 'menetap', 'tempat_lahir' => 'Uji', 'tanggal_lahir' => '1980-01-01',
            'jenis_kelamin' => 'L', 'status_kawin' => 'kawin', 'id_agama' => 1, 'id_pendidikan' => 1, 'id_pekerjaan' => 1, 'id_hubungan' => 1, ...$ubah,
        ];
    }

    private function istri(array $ubah = []): array
    {
        return $this->orang(['nik' => '0000014101850002', 'nama_lengkap' => 'Siti Uji', 'tanggal_lahir' => '1985-01-01', 'jenis_kelamin' => 'P', 'id_hubungan' => 2, ...$ubah]);
    }

    private function anak(array $ubah = []): array
    {
        return $this->orang(['nik' => '0000010101150003', 'nama_lengkap' => 'Ani Uji', 'tanggal_lahir' => '2015-01-01', 'status_kawin' => 'belum_kawin', 'id_hubungan' => 3, ...$ubah]);
    }

    public function test_istri_otomatis_perempuan_dan_anak_mendapat_nama_orang_tua(): void
    {
        $f = $this->buka();
        $kepala = $this->kunci($f, 0);
        $f->set("data.anggota.{$kepala}.nama_lengkap", 'Budi Uji')->set("data.anggota.{$kepala}.id_agama", 1);

        $istri = $this->tambah($f);
        $f->set("data.anggota.{$istri}.nama_lengkap", 'Siti Uji')->set("data.anggota.{$istri}.id_hubungan", 2)
            ->assertSet("data.anggota.{$istri}.jenis_kelamin", 'P')
            ->assertSet("data.anggota.{$istri}.status_kawin", 'kawin')
            ->assertSet("data.anggota.{$istri}.id_agama", 1)
            ->assertSet("data.anggota.{$kepala}.jenis_kelamin", 'L')
            ->assertSet("data.anggota.{$kepala}.status_kawin", 'kawin');

        $anak = $this->tambah($f);
        $f->set("data.anggota.{$anak}.id_hubungan", 3)
            ->assertSet("data.anggota.{$anak}.nama_ayah", 'Budi Uji')
            ->assertSet("data.anggota.{$anak}.nama_ibu", 'Siti Uji')
            ->assertSet("data.anggota.{$anak}.status_kawin", 'belum_kawin');

        // Nama kepala dibetulkan: ikut berubah. Nama ibu yang diketik sendiri: dibiarkan.
        $f->set("data.anggota.{$anak}.nama_ibu", 'Ibu Kandung')
            ->set("data.anggota.{$kepala}.nama_lengkap", 'Budi Santosa')
            ->set("data.anggota.{$istri}.nama_lengkap", 'Siti Aminah')
            ->assertSet("data.anggota.{$anak}.nama_ayah", 'Budi Santosa')
            ->assertSet("data.anggota.{$anak}.nama_ibu", 'Ibu Kandung');

        // Salah pilih hubungan: nama ayah hasil isian otomatis dihapus lagi.
        $f->set("data.anggota.{$anak}.id_hubungan", 7)->assertSet("data.anggota.{$anak}.nama_ayah", null)->assertSet("data.anggota.{$anak}.nama_ibu", 'Ibu Kandung');
    }

    public function test_nik_mengisi_tanggal_lahir_dan_jenis_kelamin_yang_masih_kosong(): void
    {
        $f = $this->buka();
        $k = $this->kunci($f, 0);
        $f->set("data.anggota.{$k}.nik", '0000017007890021')
            ->assertSet("data.anggota.{$k}.tanggal_lahir", '1989-07-30')
            ->assertSet("data.anggota.{$k}.jenis_kelamin", 'P')
            ->set("data.anggota.{$k}.nik", '0000011403860020')
            ->assertSet("data.anggota.{$k}.tanggal_lahir", '1989-07-30');

        $this->assertNull(AturanKeluarga::bacaNik('0000019913860020'));
        $this->assertNull(AturanKeluarga::bacaNik('123'));
        $this->assertSame('2015-01-01', AturanKeluarga::bacaNik('0000010101150003')['tanggal_lahir']);
    }

    public function test_anak_kecil_otomatis_tidak_bekerja(): void
    {
        $f = $this->buka();
        $k = $this->tambah($f);
        $f->set("data.anggota.{$k}.tanggal_lahir", now()->subYears(4)->format('Y-m-d'))
            ->assertSet("data.anggota.{$k}.status_kawin", 'belum_kawin')
            ->assertSet("data.anggota.{$k}.id_pekerjaan", 1);
    }

    private function simpan(array ...$anggota): Testable
    {
        return Livewire::test(CreateKeluarga::class)
            ->fillForm(['no_kk' => '0000010101000001', 'alamat' => 'Jl. Uji', 'kode_pos' => '00000'])
            ->set('data.anggota', collect($anggota)->mapWithKeys(fn (array $a, int $i): array => ["a{$i}" => $a])->all())
            ->call('create');
    }

    /** Isian anak kecil yang masuk akal. @return array<string, mixed> */
    private function balita(int $umur, array $ubah = []): array
    {
        return $this->anak(['tanggal_lahir' => now()->subYears($umur)->format('Y-m-d'), 'id_pendidikan' => $this->idPendidikan('Tidak Sekolah'), ...$ubah]);
    }

    private function idPendidikan(string $nama): int
    {
        return RefPendidikan::firstOrCreate(['nama' => $nama])->id;
    }

    public function test_isian_yang_mustahil_untuk_umurnya_ditolak(): void
    {
        $f = $this->buka();
        foreach (['Tidak Sekolah', 'SMP', 'Diploma', 'Pascasarjana'] as $nama) {
            $this->idPendidikan($nama);
        }
        foreach (['Menantu', 'Cucu', 'Orang Tua', 'Famili Lain'] as $nama) {
            RefHubungan::firstOrCreate(['nama' => $nama]);
        }
        Once::flush(); // Daftar pendidikan diingat selama satu permintaan.
        $periksa = fn (array ...$r): array => array_keys(AturanKeluarga::periksa($r));
        $salah = fn (int $umur, array $ubah): array => $periksa($this->orang(), $this->balita($umur, $ubah));

        $this->assertSame([], $salah(0, []));
        foreach (['kawin', 'cerai_hidup', 'cerai_mati'] as $status) {
            $this->assertSame(['1.status_kawin'], $salah(0, ['status_kawin' => $status]));
        }
        $this->assertSame([['1.status_kawin'], []], [$salah(14, ['status_kawin' => 'kawin']), $salah(15, ['status_kawin' => 'kawin'])]);
        foreach (['SD' => 5, 'SMP' => 10, 'SMA/SMK' => 13, 'Diploma' => 15, 'Sarjana' => 15, 'Pascasarjana' => 18] as $nama => $umur) {
            $id = ['id_pendidikan' => $this->idPendidikan($nama)];
            $this->assertSame([['1.id_pendidikan'], []], [$salah($umur - 1, $id), $salah($umur, $id)], $nama);
        }
        $this->assertSame([['1.id_pekerjaan'], []], [$salah(12, ['id_pekerjaan' => 2]), $salah(13, ['id_pekerjaan' => 2])]);
        $this->assertSame([['1.id_pekerjaan'], []], [$salah(17, ['id_pekerjaan' => 3]), $salah(18, ['id_pekerjaan' => 3])]);
        $this->assertSame([['1.penghasilan_bulanan'], []], [$salah(12, ['penghasilan_bulanan' => '5000']), $salah(12, ['penghasilan_bulanan' => '0'])]);
        $this->assertSame(['1.profil.status_sekolah'], $salah(0, ['profil' => ['status_sekolah' => 'bersekolah']]));
        $this->assertSame(['1.id_hubungan'], $salah(5, ['id_hubungan' => 2, 'jenis_kelamin' => 'P']));
        $this->assertSame([['1.id_hubungan'], []], [$salah(5, ['id_hubungan' => 6]), $salah(5, ['id_hubungan' => 5])]);
        $this->assertSame(['0.id_hubungan'], $periksa($this->balita(3, ['id_hubungan' => 1])));
        $this->assertSame(['0.tanggal_lahir'], $periksa($this->orang(['tanggal_lahir' => '1826-01-01'])));
        // Yang meninggal dinilai dari umurnya saat meninggal.
        $this->assertSame(['1.status_kawin'], $periksa($this->orang(), $this->anak(['tanggal_lahir' => '1990-01-01', 'status_kependudukan' => 'meninggal', 'status_kawin' => 'kawin', 'id_pendidikan' => $this->idPendidikan('Tidak Sekolah'), 'profil' => ['tanggal_meninggal' => '1993-01-01']])));
        $this->assertSame(['0.profil.tanggal_perkawinan'], $periksa($this->orang(['profil' => ['tanggal_perkawinan' => '1985-01-01']])));

        $this->simpan($this->orang(), $this->balita(0, ['status_kawin' => 'kawin']))->assertHasErrors(['data.anggota.a1.status_kawin' => 'Umur di bawah 15 tahun belum bisa berstatus kawin atau cerai. Periksa juga tanggal lahirnya.']);
        $this->assertSame(0, Keluarga::count());
    }

    public function test_pilihan_yang_mustahil_tidak_ditampilkan(): void
    {
        $f = $this->buka();
        $this->idPendidikan('Tidak Sekolah');
        Once::flush();
        $k = $this->tambah($f);
        $pilihan = fn (string $kolom): array => array_values($f->instance()->form->getFlatFields(withHidden: true)["anggota.{$k}.{$kolom}"]->getOptions());

        $this->assertCount(4, $pilihan('status_kawin'));
        $f->set("data.anggota.{$k}.tanggal_lahir", now()->subDays(2)->format('Y-m-d'));
        $this->assertSame([['Belum kawin'], ['Tidak Sekolah'], ['Tidak Bekerja'], ['Anak']], array_map($pilihan, ['status_kawin', 'id_pendidikan', 'id_pekerjaan', 'id_hubungan']));
        $f->assertFormFieldDisabled("anggota.{$k}.penghasilan_bulanan")->assertFormFieldDisabled("anggota.{$k}.profil.nama_sekolah");
        $f->set("data.anggota.{$k}.tanggal_lahir", '1990-01-01')->assertFormFieldEnabled("anggota.{$k}.penghasilan_bulanan");
        $this->assertSame(['SD', 'SMA/SMK', 'Sarjana', 'Tidak Sekolah'], $pilihan('id_pendidikan'));

        // Tanggal lahir diisi belakangan: isian yang jadi mustahil langsung ditandai, tidak dihapus diam-diam.
        $f->set("data.anggota.{$k}.status_kawin", 'kawin')->set("data.anggota.{$k}.tanggal_lahir", now()->subDays(2)->format('Y-m-d'))
            ->assertHasErrors(["data.anggota.{$k}.status_kawin"])->assertSet("data.anggota.{$k}.status_kawin", 'kawin')
            ->set("data.anggota.{$k}.status_kawin", 'belum_kawin')->assertHasNoErrors(["data.anggota.{$k}.status_kawin"]);
    }

    public function test_yang_tidak_lazim_tetap_diterima_tanpa_peringatan(): void
    {
        $this->buka();
        $lahir = now()->subYears(16)->format('Y-m-d');
        $this->simpan($this->orang(['tanggal_lahir' => $lahir, 'status_kawin' => 'kawin']), $this->anak(['tanggal_lahir' => '1979-01-01']))->assertHasNoErrors();

        $tiket = ValidasiPerubahan::where('nama_tabel', 'keluarga')->sole();
        $this->assertStringNotContainsString('Perlu Diperiksa', view('filament.modals.validasi-perubahan-detail', ['record' => $tiket])->render());
    }

    public function test_data_perkawinan_terkunci_selama_belum_kawin(): void
    {
        $f = $this->buka();
        $k = $this->kunci($f, 0);
        $isian = "anggota.{$k}.profil.tanggal_perkawinan";
        $f->assertFormFieldDisabled($isian)
            ->set("data.anggota.{$k}.status_kawin", 'kawin')->assertFormFieldEnabled($isian)
            ->set("data.{$isian}", '2010-01-01')
            ->set("data.anggota.{$k}.status_kawin", 'belum_kawin')->assertFormFieldDisabled($isian)->assertSet("data.{$isian}", null);

        // Dipaksa lewat luar formulir pun tidak tersimpan; isian profil lain tetap ada.
        $this->simpan($this->orang(['status_kawin' => 'belum_kawin', 'profil' => ['tanggal_perkawinan' => '2010-01-01', 'nama_sekolah' => 'SD Uji']]))->assertHasNoErrors();
        $a = Anggota::sole();
        $this->assertSame([null, 'SD Uji'], [$a->profil['tanggal_perkawinan'] ?? null, $a->profil['nama_sekolah'] ?? null]);

        // Perubahan oleh RT menunggu persetujuan, jadi bagian ini memakai admin.
        $this->actingAs($this->makeUser('admin', 'admin', null));
        $a->update(['status_kawin' => 'kawin', 'profil' => ['tanggal_perkawinan' => '2010-01-01']]);
        $this->assertSame('2010-01-01', $a->fresh()->profil['tanggal_perkawinan']);
        $a->fresh()->update(['status_kawin' => 'belum_kawin']);
        $this->assertArrayNotHasKey('tanggal_perkawinan', $a->fresh()->profil);
    }

    public function test_tanggal_kawin_di_data_lama_tidak_hilang_diam_diam(): void
    {
        $w = $this->seedDasar();
        $this->actingAs($this->makeUser('petugas-rt1', 'admin_rt', $w['rt1']->id));
        $kk = Keluarga::create(['id_wilayah' => $w['rt1']->id, 'no_kk' => '0000010101000001', 'alamat' => 'Jl. Uji', 'kode_pos' => '00000']);
        $a = Anggota::create([...$this->orang(['profil' => ['tanggal_perkawinan' => '2010-01-01']]), 'id_keluarga' => $kk->id]);
        DB::table('anggota')->where('id', $a->id)->update(['status_kawin' => 'belum_kawin']);
        ValidasiPerubahan::query()->delete();

        Livewire::test(EditKeluarga::class, ['record' => $kk->id])->set('data.alamat', 'Jl. Baru')->call('save')->assertHasNoErrors();
        $this->assertSame('2010-01-01', $a->fresh()->profil['tanggal_perkawinan']);
        $this->assertSame(0, ValidasiPerubahan::where('nama_tabel', 'anggota')->count());

        $this->actingAs($this->makeUser('admin', 'admin', null));
        Livewire::test(EditAnggota::class, ['record' => $a->id])->set('data.profil.nama_sekolah', 'SD Uji')->call('save')->assertHasNoErrors();
        $this->assertEquals(['tanggal_perkawinan' => '2010-01-01', 'nama_sekolah' => 'SD Uji'], array_filter($a->fresh()->profil));
    }

    public function test_nomor_ganda_langsung_diberi_tahu_walau_milik_wilayah_lain(): void
    {
        $w = $this->seedDasar();
        $lain = Keluarga::create(['id_wilayah' => $w['rt2']->id, 'no_kk' => '0000010101000009', 'alamat' => 'Jl. Lain', 'kode_pos' => '00009']);
        Anggota::create([...$this->orang(), 'id_keluarga' => $lain->id]);
        $this->actingAs($this->makeUser('petugas-rt1', 'admin_rt', $w['rt1']->id));

        $f = Livewire::test(CreateKeluarga::class)->assertSet('data.kode_pos', null);
        $k = $this->kunci($f, 0);
        $f->set('data.no_kk', '0000010101000009')->assertHasErrors(['data.no_kk'])
            ->set("data.anggota.{$k}.nik", '0000010101800001')->assertHasErrors(["data.anggota.{$k}.nik"])
            ->set("data.anggota.{$k}.nik", '0000010101800002')->assertHasNoErrors(["data.anggota.{$k}.nik"]);

        // Kode pos mengikuti KK terakhir di RT yang sama.
        Keluarga::create(['id_wilayah' => $w['rt1']->id, 'no_kk' => '0000010101000002', 'alamat' => 'Jl. Uji', 'kode_pos' => '00001']);
        Livewire::test(CreateKeluarga::class)->assertSet('data.kode_pos', '00001');
    }

    public function test_agama_kepala_mengisi_yang_kosong_dan_spasi_nama_dirapikan(): void
    {
        $f = $this->buka();
        $f->set('data.anggota', ['a' => $this->orang(['id_agama' => null, 'nama_lengkap' => '  Budi   Uji ']), 'b' => $this->istri(['id_agama' => null]), 'c' => $this->anak(['id_agama' => 2])])
            ->set('data.anggota.a.id_agama', 1)->assertSet('data.anggota.b.id_agama', 1)->assertSet('data.anggota.c.id_agama', 2);
        $f->fillForm(['no_kk' => '0000010101000001', 'alamat' => 'Jl. Uji', 'kode_pos' => '00000'])->call('create')->assertHasNoErrors();
        $this->assertSame('Budi Uji', Anggota::where('id_hubungan', 1)->sole()->nama_lengkap);
    }

    public function test_aturan_pasangan_cerai_dan_umur(): void
    {
        $periksa = fn (array ...$r): array => array_keys(AturanKeluarga::periksa($r));

        $this->assertSame([], $periksa($this->orang(), $this->istri(), $this->anak()));
        $this->assertSame(['1.nik'], $periksa($this->orang(), $this->anak(['nik' => '0000010101800001'])));
        $this->assertSame(['1.jenis_kelamin'], $periksa($this->orang(), $this->istri(['jenis_kelamin' => 'L'])));
        $this->assertSame(['0.jenis_kelamin'], $periksa($this->orang(['jenis_kelamin' => 'P']), $this->istri()));
        // Cerai hidup, tetapi istrinya masih tercatat menetap di KK.
        $this->assertSame(['0.status_kawin'], $periksa($this->orang(['status_kawin' => 'cerai_hidup']), $this->istri()));
        $this->assertSame(['1.status_kawin'], $periksa($this->orang(), $this->istri(['status_kawin' => 'cerai_hidup'])));
        $this->assertSame([], $periksa($this->orang(['status_kawin' => 'cerai_hidup']), $this->istri(['status_kawin' => 'cerai_hidup', 'status_kependudukan' => 'pindah'])));
        // Cerai mati, dari kedua sisi.
        $this->assertSame([], $periksa($this->orang(['status_kawin' => 'cerai_mati']), $this->istri(['status_kependudukan' => 'meninggal'])));
        $this->assertSame([], $periksa($this->orang(['status_kependudukan' => 'meninggal']), $this->istri(['status_kawin' => 'cerai_mati'])));
        $this->assertSame(['0.profil.tanggal_perceraian'], $periksa($this->orang(['status_kawin' => 'cerai_hidup', 'profil' => ['tanggal_perkawinan' => '2010-01-01', 'tanggal_perceraian' => '2009-01-01']])));
        $this->assertSame(['0.profil.tanggal_perkawinan'], $periksa($this->orang(['profil' => ['tanggal_perkawinan' => '1979-01-01']])));
    }

    public function test_data_lama_yang_salah_tidak_mengunci_perubahan_lain(): void
    {
        $w = $this->seedDasar();
        $this->actingAs($this->makeUser('admin', 'admin', null));
        $kk = Keluarga::create(['id_wilayah' => $w['rt1']->id, 'no_kk' => '0000010101000001', 'alamat' => 'Jl. Uji', 'kode_pos' => '00000']);
        $kepala = Anggota::create([...$this->orang(['status_kawin' => 'cerai_hidup']), 'id_keluarga' => $kk->id]);
        Anggota::create([...$this->istri(), 'id_keluarga' => $kk->id]);

        $f = Livewire::test(EditKeluarga::class, ['record' => $kk->id])->set('data.alamat', 'Jl. Baru')->call('save')->assertHasNoErrors();
        $this->assertSame('Jl. Baru', $kk->fresh()->alamat);
        $f->set('data.anggota.record-'.$kepala->id.'.jenis_kelamin', 'P')->call('save')->assertHasErrors(['data.anggota.record-'.$kepala->id.'.jenis_kelamin']);
    }

    public function test_istri_meninggal_membuat_kepala_cerai_mati(): void
    {
        $f = $this->buka();
        $f->set('data.anggota', ['a' => $this->orang(), 'b' => $this->istri()])
            ->set('data.anggota.b.status_kependudukan', 'meninggal')
            ->assertSet('data.anggota.a.status_kawin', 'cerai_mati');
    }

    public function test_ubah_keluarga_dan_ubah_anggota_memakai_aturan_yang_sama(): void
    {
        $w = $this->seedDasar();
        $admin = $this->makeUser('admin', 'admin', null);
        $this->actingAs($admin);
        $kk = Keluarga::create(['id_wilayah' => $w['rt1']->id, 'no_kk' => '0000010101000001', 'alamat' => 'Jl. Uji', 'kode_pos' => '00000']);
        [$kepala, $istri, $anak] = array_map(fn (array $a): Anggota => Anggota::create([...$a, 'id_keluarga' => $kk->id]), [$this->orang(), $this->istri(), $this->anak()]);

        $f = Livewire::test(EditKeluarga::class, ['record' => $kk->id]);
        $f->set('data.anggota.record-'.$kepala->id.'.status_kawin', 'cerai_hidup')->call('save')->assertHasErrors(['data.anggota.record-'.$kepala->id.'.status_kawin']);
        $f->set('data.anggota.record-'.$istri->id.'.status_kependudukan', 'pindah')->set('data.anggota.record-'.$istri->id.'.status_kawin', 'cerai_hidup')->call('save')->assertHasNoErrors();
        $this->assertSame('cerai_hidup', $kepala->fresh()->status_kawin);

        Livewire::test(EditAnggota::class, ['record' => $istri->id])->fillForm(['jenis_kelamin' => 'L'])->call('save')->assertHasErrors(['data.jenis_kelamin']);
        Livewire::test(EditAnggota::class, ['record' => $anak->id])->set('data.tanggal_lahir', '1970-01-01')->call('save')->assertHasNoErrors();
        Livewire::test(EditAnggota::class, ['record' => $anak->id])->set('data.nik', '0000010101800001')->assertHasErrors(['data.nik']);
        Livewire::test(EditAnggota::class, ['record' => $anak->id])->set('data.nama_ayah', null)->set('data.id_hubungan', 7)->set('data.id_hubungan', 3)->assertSet('data.nama_ayah', 'Budi Uji')->assertSet('data.nama_ibu', 'Siti Uji')->call('save')->assertHasNoErrors();
    }
}
