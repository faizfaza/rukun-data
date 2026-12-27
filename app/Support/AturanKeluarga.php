<?php

namespace App\Support;

use App\Models\RefHubungan;
use App\Models\RefPekerjaan;
use App\Models\RefPendidikan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Aturan isian anggota dalam satu KK, dipakai formulir keluarga maupun formulir
 * satu anggota. Dari database hanya membaca nama pendidikan dan pekerjaan.
 *
 * - isianOtomatis(): mengisi kotak kosong yang bisa diturunkan dari isian lain.
 * - periksa(): menolak hanya data yang mustahil atau saling bertentangan. Data
 *   yang sekadar tidak lazim diterima, karena keadaan tiap keluarga berbeda.
 *
 * $rows selalu berbentuk [kunci => isian anggota].
 */
final class AturanKeluarga
{
    /** Isian profil yang hanya ada bila orangnya pernah kawin. */
    public const KOLOM_PERKAWINAN = ['tanggal_perkawinan', 'tempat_perkawinan', 'pencatatan_perkawinan', 'nomor_perkawinan'];

    // Batas "mustahil" sengaja longgar: hanya menolak yang tidak mungkin, bukan
    // yang jarang. Ubah angkanya di sini bila perlu.

    /** Kawin, cerai, istri, menantu, orang tua. Di atasnya diterima, karena ada dispensasi kawin. */
    public const UMUR_MINIMAL_KAWIN = 15;

    public const UMUR_MINIMAL_KEPALA = 13;

    /** Bekerja dan punya penghasilan. */
    public const UMUR_MINIMAL_BEKERJA = 13;

    public const UMUR_PNS = 18;

    public const UMUR_MINIMAL_SEKOLAH = 2;

    public const UMUR_PENDIDIKAN = ['SD' => 5, 'SMP' => 10, 'SMA/SMK' => 13, 'Diploma' => 15, 'Sarjana' => 15, 'Pascasarjana' => 18];

    public const UMUR_TERTUA = 130;

    /** Umur saat menikah; dipakai untuk menangkap salah ketik tahun perkawinan. */
    public const UMUR_SAAT_NIKAH = 10;

    /** Kolom yang diperiksa mustahil(). */
    public const KOLOM_UMUR = ['tanggal_lahir', 'jenis_kelamin', 'status_kawin', 'id_pendidikan', 'id_pekerjaan', 'id_hubungan', 'penghasilan_bulanan', 'profil.status_sekolah'];

    /** Di bawah umur ini status kawin yang masih kosong diisi Belum kawin. */
    public const UMUR_KAWIN = 19;

    public const UMUR_BEKERJA = 15;

    public const UMUR_SEKOLAH = 6;

    /**
     * Isian yang bisa diturunkan dari perubahan satu kolom. Hanya mengisi kotak
     * kosong atau nilai yang sebelumnya memang hasil isian otomatis.
     *
     * @param  array<array-key, array<string, mixed>>  $rows  keadaan sesudah perubahan
     * @param  mixed  $lama  nilai kolom itu sebelum diubah
     * @param  array{tidak_bekerja?: ?int, tidak_sekolah?: ?int}  $acuan
     * @return array<string, mixed> ["kunci.kolom" => nilai]
     */
    public static function isianOtomatis(array $rows, string|int $kunci, string $kolom, mixed $lama = null, array $acuan = []): array
    {
        if (! isset($rows[$kunci])) {
            return [];
        }

        $sebelum = $rows;
        $sebelum[$kunci][$kolom] = $lama;
        $hasil = [];
        $isi = function (string|int $k, string $kol, mixed $nilai, bool $paksa = false) use (&$rows, &$hasil): void {
            if (blank($nilai) || (! $paksa && filled($rows[$k][$kol] ?? null)) || ($rows[$k][$kol] ?? null) === $nilai) {
                return;
            }
            $rows[$k][$kol] = $nilai;
            $hasil["{$k}.{$kol}"] = $nilai;
        };

        if ($kolom === 'nik' && ($lahir = self::bacaNik((string) ($rows[$kunci]['nik'] ?? '')))) {
            $isi($kunci, 'tanggal_lahir', $lahir['tanggal_lahir']);
            $isi($kunci, 'jenis_kelamin', $lahir['jenis_kelamin']);
        }

        $hubungan = self::hubungan($rows[$kunci]);
        $kunciKepala = self::kunciKepala($rows);

        if ($kolom === 'id_hubungan' && $hubungan === RefHubungan::ISTRI) {
            $isi($kunci, 'jenis_kelamin', 'P', true);
            $isi($kunci, 'status_kawin', 'kawin');
            if ($kunciKepala !== null) {
                $isi($kunciKepala, 'jenis_kelamin', 'L');
                $isi($kunciKepala, 'status_kawin', 'kawin');
            }
        }

        if ($kolom === 'id_hubungan' && $hubungan === RefHubungan::ANAK) {
            $isi($kunci, 'status_kawin', 'belum_kawin');
        }

        if ($kolom === 'id_hubungan' && $hubungan === RefHubungan::MENANTU) {
            $isi($kunci, 'status_kawin', 'kawin');
        }

        // Agama kepala baru dipilih belakangan: istri dan anak yang masih kosong ikut terisi.
        if ($kolom === 'id_agama' && $hubungan === RefHubungan::KEPALA) {
            foreach ($rows as $k => $row) {
                if (in_array(self::hubungan($row), [RefHubungan::ISTRI, RefHubungan::ANAK], true)) {
                    $isi($k, 'id_agama', $rows[$kunci]['id_agama'] ?? null);
                }
            }
        }

        if ($kolom === 'id_hubungan' && $kunciKepala !== null && in_array($hubungan, [RefHubungan::ISTRI, RefHubungan::ANAK], true)) {
            $isi($kunci, 'id_agama', $rows[$kunciKepala]['id_agama'] ?? null);
        }

        // Pasangan yang meninggal membuat pasangannya berstatus cerai mati.
        if ($kolom === 'status_kependudukan' && ($rows[$kunci]['status_kependudukan'] ?? null) === 'meninggal' && $kunciKepala !== null) {
            $istriHidup = array_filter($rows, fn (array $r): bool => self::hubungan($r) === RefHubungan::ISTRI && ($r['status_kependudukan'] ?? 'menetap') !== 'meninggal');
            if ($hubungan === RefHubungan::ISTRI && $istriHidup === [] && ($rows[$kunciKepala]['status_kawin'] ?? null) === 'kawin') {
                $isi($kunciKepala, 'status_kawin', 'cerai_mati', true);
            }
            if ($hubungan === RefHubungan::KEPALA) {
                foreach (array_keys($istriHidup) as $k) {
                    if (($rows[$k]['status_kawin'] ?? null) === 'kawin') {
                        $isi($k, 'status_kawin', 'cerai_mati', true);
                    }
                }
            }
        }

        // Belum kawin: data perkawinannya dikosongkan, isiannya juga terkunci.
        if ($kolom === 'status_kawin' && ! self::pernahKawin($rows[$kunci]['status_kawin'] ?? null)) {
            foreach (self::KOLOM_PERKAWINAN as $kol) {
                if (filled($rows[$kunci]['profil'][$kol] ?? null)) {
                    $hasil["{$kunci}.profil.{$kol}"] = null;
                }
            }
        }

        $umur = self::umur($rows[$kunci]['tanggal_lahir'] ?? null);
        if ($umur !== null && in_array($kolom, ['nik', 'tanggal_lahir', 'id_hubungan'], true) && $hubungan !== RefHubungan::KEPALA) {
            if ($umur < self::UMUR_KAWIN && $hubungan !== RefHubungan::ISTRI) {
                $isi($kunci, 'status_kawin', 'belum_kawin');
            }
            if ($umur < self::UMUR_BEKERJA) {
                $isi($kunci, 'id_pekerjaan', $acuan['tidak_bekerja'] ?? null);
            }
            if ($umur < self::UMUR_SEKOLAH) {
                $isi($kunci, 'id_pendidikan', $acuan['tidak_sekolah'] ?? null);
            }
        }

        // Nama ayah dan ibu setiap Anak mengikuti Kepala Keluarga dan Istri. Yang sudah
        // terisi hanya ikut saat namanya dibetulkan, bukan saat kepalanya berganti orang.
        $dibetulkan = in_array($kolom, ['nama_lengkap', 'jenis_kelamin'], true);
        $dulu = self::orangTua($sebelum);
        $kini = self::orangTua($rows);
        foreach ($rows as $k => $row) {
            $anak = self::hubungan($row) === RefHubungan::ANAK;
            $bekasAnak = ! $anak && self::hubungan($sebelum[$k]) === RefHubungan::ANAK;
            if (! $anak && ! $bekasAnak) {
                continue;
            }
            foreach (['nama_ayah', 'nama_ibu'] as $kol) {
                $sekarang = Str::squish((string) ($row[$kol] ?? ''));
                $baru = $anak ? $kini[$kol] : '';
                if ($sekarang === $baru || ($sekarang !== '' && ($sekarang !== $dulu[$kol] || ! ($dibetulkan || $bekasAnak)))) {
                    continue;
                }
                $hasil["{$k}.{$kol}"] = $baru === '' ? null : $baru;
            }
        }

        return $hasil;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return array<string, string> ["kunci.kolom" => pesan]
     */
    public static function periksa(array $rows): array
    {
        $galat = [];
        $kunciKepala = self::kunciKepala($rows);
        $kepala = $kunciKepala !== null ? $rows[$kunciKepala] : null;
        $kepalaHidup = $kepala !== null && ($kepala['status_kependudukan'] ?? 'menetap') !== 'meninggal';

        $nikTerpakai = [];
        foreach ($rows as $k => $row) {
            $nik = trim((string) ($row['nik'] ?? ''));
            if ($nik !== '' && isset($nikTerpakai[$nik])) {
                $galat["{$k}.nik"] = 'NIK ini sudah dipakai anggota lain di KK ini.';
            }
            $nikTerpakai[$nik] = true;

            $hubungan = self::hubungan($row);
            $lahir = self::tanggal($row['tanggal_lahir'] ?? null);
            $kawin = $row['status_kawin'] ?? null;

            if ($hubungan === RefHubungan::ISTRI) {
                if (($kepala['jenis_kelamin'] ?? null) === 'P') {
                    $galat["{$kunciKepala}.jenis_kelamin"] = 'Kepala Keluarga yang memiliki istri harus berjenis kelamin Laki-laki.';
                }
                if (($row['status_kependudukan'] ?? 'menetap') === 'menetap') {
                    if (filled($kawin) && $kawin !== 'kawin' && self::mustahil('id_hubungan', RefHubungan::ISTRI, $row) === null && ($kepalaHidup || $kawin !== 'cerai_mati')) {
                        $galat["{$k}.status_kawin"] = 'Istri yang masih menetap harus berstatus Kawin. Bila sudah bercerai, ubah juga Hubungan atau Status Kependudukannya.';
                    }
                    if ($kepalaHidup && filled($kepala['status_kawin'] ?? null) && $kepala['status_kawin'] !== 'kawin') {
                        $galat["{$kunciKepala}.status_kawin"] = 'Masih ada istri yang menetap di KK ini, jadi status kawin Kepala Keluarga harus Kawin. Bila sudah bercerai, sesuaikan juga data istrinya di formulir keluarga.';
                    }
                }
            }

            foreach (self::KOLOM_UMUR as $kol) {
                if (($pesan = self::mustahil($kol, data_get($row, $kol), $row)) !== null) {
                    $galat["{$k}.{$kol}"] = $pesan;
                }
            }

            $nikah = self::tanggal($row['profil']['tanggal_perkawinan'] ?? null);
            $cerai = $kawin === 'cerai_hidup' ? self::tanggal($row['profil']['tanggal_perceraian'] ?? null) : null;
            if ($nikah !== null && $lahir !== null && $nikah->lessThanOrEqualTo($lahir)) {
                $galat["{$k}.profil.tanggal_perkawinan"] = 'Tanggal perkawinan harus sesudah tanggal lahir.';
            } elseif ($nikah !== null && $lahir !== null && $lahir->diffInYears($nikah) < self::UMUR_SAAT_NIKAH) {
                $galat["{$k}.profil.tanggal_perkawinan"] = 'Pada tanggal itu umurnya belum '.self::UMUR_SAAT_NIKAH.' tahun. Periksa tanggalnya.';
            }
            $wafat = ($row['status_kependudukan'] ?? null) === 'meninggal' ? self::tanggal($row['profil']['tanggal_meninggal'] ?? null) : null;
            if ($wafat !== null && $lahir !== null && $wafat->lessThan($lahir)) {
                $galat["{$k}.profil.tanggal_meninggal"] = 'Tanggal meninggal tidak boleh sebelum tanggal lahir.';
            }
            if ($nikah !== null && $cerai !== null && $cerai->lessThan($nikah)) {
                $galat["{$k}.profil.tanggal_perceraian"] = 'Tanggal perceraian tidak boleh sebelum tanggal perkawinan.';
            }
        }

        return $galat;
    }

    /**
     * Hubungan anggota lain setelah seorang anggota menggantikan Kepala Keluarga.
     * Bila penggantinya Istri, hubungan yang lain tetap benar.
     */
    public static function hubunganSetelahGantiKepala(int $hubunganPengganti, int $hubungan): int
    {
        if ($hubunganPengganti === RefHubungan::ISTRI) {
            return $hubungan;
        }

        return $hubunganPengganti === RefHubungan::ANAK && $hubungan === RefHubungan::ISTRI ? RefHubungan::ORANG_TUA : RefHubungan::FAMILI_LAIN;
    }

    /**
     * NIK memuat tanggal lahir (digit 7-12, HHBBTT); tanggal perempuan ditambah 40.
     *
     * @return array{tanggal_lahir: string, jenis_kelamin: string}|null
     */
    public static function bacaNik(string $nik): ?array
    {
        if (! preg_match('/^\d{6}(\d{2})(\d{2})(\d{2})\d{4}$/', $nik, $m)) {
            return null;
        }

        $hari = (int) $m[1];
        $perempuan = $hari > 40;
        $hari -= $perempuan ? 40 : 0;
        $tahun = 2000 + (int) $m[3];
        if (! checkdate((int) $m[2], $hari, $tahun) || Carbon::createFromDate($tahun, (int) $m[2], $hari)->startOfDay()->isFuture()) {
            $tahun -= 100;
        }
        if (! checkdate((int) $m[2], $hari, $tahun)) {
            return null;
        }

        return [
            'tanggal_lahir' => sprintf('%04d-%02d-%02d', $tahun, (int) $m[2], $hari),
            'jenis_kelamin' => $perempuan ? 'P' : 'L',
        ];
    }

    public static function pernahKawin(?string $statusKawin): bool
    {
        return filled($statusKawin) && $statusKawin !== 'belum_kawin';
    }

    /**
     * Alasan sebuah isian mustahil untuk umur orangnya, atau null bila mungkin.
     * Dipakai untuk menyembunyikan pilihan di formulir dan menolak saat disimpan.
     *
     * @param  array<string, mixed>  $row
     */
    public static function mustahil(string $kolom, mixed $nilai, array $row): ?string
    {
        if (blank($nilai)) {
            return null;
        }

        if ($kolom === 'jenis_kelamin') {
            return $nilai === 'L' && self::hubungan($row) === RefHubungan::ISTRI ? 'Istri harus berjenis kelamin Perempuan.' : null;
        }

        $umur = self::umurOrang($row);
        if ($umur === null) {
            return null;
        }

        if ($kolom === 'tanggal_lahir') {
            return $umur > self::UMUR_TERTUA ? 'Umurnya lebih dari '.self::UMUR_TERTUA.' tahun. Periksa tahun lahirnya.' : null;
        }

        [$minimal, $sebutan] = match ($kolom) {
            'status_kawin' => [self::pernahKawin((string) $nilai) ? self::UMUR_MINIMAL_KAWIN : 0, 'berstatus kawin atau cerai'],
            'id_pendidikan' => [self::UMUR_PENDIDIKAN[self::namaPendidikan()[$nilai] ?? ''] ?? 0, 'berpendidikan '.(self::namaPendidikan()[$nilai] ?? '')],
            'id_pekerjaan' => [match (self::namaPekerjaan()[$nilai] ?? 'Tidak Bekerja') {
                'Tidak Bekerja' => 0,
                'PNS' => self::UMUR_PNS,
                default => self::UMUR_MINIMAL_BEKERJA,
            }, 'bekerja sebagai '.(self::namaPekerjaan()[$nilai] ?? '')],
            'penghasilan_bulanan' => [(float) $nilai > 0 ? self::UMUR_MINIMAL_BEKERJA : 0, 'punya penghasilan'],
            'id_hubungan' => [match ((int) $nilai) {
                RefHubungan::KEPALA => self::UMUR_MINIMAL_KEPALA,
                RefHubungan::ISTRI, RefHubungan::MENANTU, RefHubungan::ORANG_TUA => self::UMUR_MINIMAL_KAWIN,
                default => 0,
            }, 'menjadi '.([RefHubungan::KEPALA => 'Kepala Keluarga', RefHubungan::ISTRI => 'Istri', RefHubungan::MENANTU => 'Menantu', RefHubungan::ORANG_TUA => 'Orang Tua'][(int) $nilai] ?? '')],
            'profil.status_sekolah' => [$nilai === 'bersekolah' ? self::UMUR_MINIMAL_SEKOLAH : 0, 'bersekolah'],
            default => [0, ''],
        };

        return $umur < $minimal ? "Umur di bawah {$minimal} tahun belum bisa {$sebutan}. Periksa juga tanggal lahirnya." : null;
    }

    /**
     * Pilihan yang masuk akal untuk umurnya. Nilai yang sedang terpilih tetap
     * ditampilkan, supaya data lama bisa dibuka lalu dibetulkan.
     *
     * @param  array<array-key, string>  $pilihan
     * @param  array<string, mixed>  $row
     * @return array<array-key, string>
     */
    public static function pilihan(string $kolom, array $pilihan, array $row, mixed $terpilih): array
    {
        return array_filter(
            $pilihan,
            fn (string|int $nilai): bool => (string) $nilai === (string) $terpilih
                || (self::mustahil($kolom, $nilai, $row) === null && ! self::bertentangan($kolom, $nilai, $row)),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Pilihan yang bertentangan dengan isian di atasnya pada formulir.
     *
     * @param  array<string, mixed>  $row
     */
    private static function bertentangan(string $kolom, string|int $nilai, array $row): bool
    {
        return match ($kolom) {
            'id_hubungan' => (int) $nilai === RefHubungan::ISTRI && ($row['jenis_kelamin'] ?? null) === 'L',
            'status_kawin' => $nilai === 'belum_kawin' && self::hubungan($row) === RefHubungan::ISTRI,
            default => false,
        };
    }

    /** @return array<int, string> */
    public static function namaPendidikan(): array
    {
        return once(fn (): array => RefPendidikan::orderBy('id')->pluck('nama', 'id')->all());
    }

    /** @return array<int, string> */
    public static function namaPekerjaan(): array
    {
        return once(fn (): array => RefPekerjaan::orderBy('id')->pluck('nama', 'id')->all());
    }

    /**
     * Umur sekarang, atau umur saat meninggal.
     *
     * @param  array<string, mixed>  $row
     */
    public static function umurOrang(array $row): ?int
    {
        $lahir = self::tanggal($row['tanggal_lahir'] ?? null);
        $wafat = ($row['status_kependudukan'] ?? null) === 'meninggal' ? self::tanggal($row['profil']['tanggal_meninggal'] ?? null) : null;

        return $lahir !== null && $wafat !== null && $wafat->greaterThanOrEqualTo($lahir) ? (int) $lahir->diffInYears($wafat) : self::umur($lahir);
    }

    public static function umur(mixed $tanggalLahir): ?int
    {
        $lahir = self::tanggal($tanggalLahir);

        return $lahir === null || $lahir->isFuture() ? null : (int) $lahir->diffInYears(now());
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return array{nama_ayah: string, nama_ibu: string}
     */
    private static function orangTua(array $rows): array
    {
        $kunciKepala = self::kunciKepala($rows);
        $kepala = $kunciKepala !== null ? $rows[$kunciKepala] : [];
        $nama = Str::squish((string) ($kepala['nama_lengkap'] ?? ''));
        $istri = array_values(array_filter($rows, fn (array $r): bool => self::hubungan($r) === RefHubungan::ISTRI));

        return match ($kepala['jenis_kelamin'] ?? null) {
            'P' => ['nama_ayah' => '', 'nama_ibu' => $nama],
            // Dengan lebih dari satu istri, ibunya tidak bisa ditebak.
            'L' => ['nama_ayah' => $nama, 'nama_ibu' => count($istri) === 1 ? Str::squish((string) ($istri[0]['nama_lengkap'] ?? '')) : ''],
            default => ['nama_ayah' => '', 'nama_ibu' => ''],
        };
    }

    /** @param  array<array-key, array<string, mixed>>  $rows */
    private static function kunciKepala(array $rows): string|int|null
    {
        foreach ($rows as $k => $row) {
            if (self::hubungan($row) === RefHubungan::KEPALA) {
                return $k;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $row */
    private static function hubungan(array $row): int
    {
        return (int) ($row['id_hubungan'] ?? 0);
    }

    private static function tanggal(mixed $nilai): ?Carbon
    {
        if (blank($nilai)) {
            return null;
        }

        try {
            return Carbon::parse($nilai)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
