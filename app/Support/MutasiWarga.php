<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Anggota;
use App\Models\Keluarga;
use App\Models\NotifikasiValidasi;
use App\Models\RefHubungan;
use App\Models\User;
use App\Models\ValidasiPerubahan;
use App\Models\Wilayah;
use Illuminate\Validation\ValidationException;

/**
 * Pindah warga. Antar RT/RW di desa yang sama memindahkan orangnya ke KK di RT
 * tujuan. Keluar desa hanya ditandai Pindah, karena desa lain dikelola orang lain.
 *
 * Bentuk $data (juga tersimpan di tiket sebagai data_pindah):
 * jenis_mutasi keluarga|anggota, id_anggota, id_wilayah_tujuan, alamat_tujuan,
 * cara_kk ada|baru, no_kk_tujuan, id_hubungan_tujuan, id_kepala_pengganti.
 */
final class MutasiWarga
{
    /**
     * Pemeriksaan saat formulir dikirim. Kunci galat = nama isian formulir.
     *
     * @param  array<string, mixed>  $data
     */
    public static function periksaFormulir(array $data, Keluarga $keluarga): void
    {
        $galat = [];
        $tolak = function (string $isian, string $pesan) use (&$galat): void {
            $galat[$isian] ??= $pesan;
        };

        if ($data['jenis_mutasi'] === 'anggota') {
            $anggota = Anggota::find((int) ($data['id_anggota'] ?? 0));
            if ($anggota === null || (int) $anggota->id_keluarga !== (int) $keluarga->id) {
                $tolak('id_anggota', 'Pilih anggota dari KK ini.');
            } else {
                if (($anggota->status_kependudukan ?? 'menetap') !== 'menetap') {
                    $tolak('id_anggota', 'Anggota ini sudah tidak menetap.');
                }
                if ((int) $anggota->id_hubungan === RefHubungan::KEPALA) {
                    if (self::calonKepala($keluarga, (int) $anggota->id) === []) {
                        $tolak('id_anggota', 'Tidak ada anggota lain yang menetap di KK ini. Pilih Pindah Satu Keluarga.');
                    } elseif (blank($data['id_kepala_pengganti'] ?? null)) {
                        $tolak('id_kepala_pengganti', 'Pilih kepala keluarga pengganti untuk KK yang ditinggalkan.');
                    }
                }
                $hubunganBaru = ($data['cara_kk'] ?? null) === 'baru' ? RefHubungan::KEPALA : ($data['id_hubungan_tujuan'] ?? null);
                if (($pesan = AturanKeluarga::mustahil('id_hubungan', $hubunganBaru, ['tanggal_lahir' => $anggota->tanggal_lahir])) !== null) {
                    $tolak(($data['cara_kk'] ?? null) === 'baru' ? 'cara_kk' : 'id_hubungan_tujuan', $pesan);
                }
                if ((int) ($data['id_hubungan_tujuan'] ?? 0) === RefHubungan::ISTRI && $anggota->jenis_kelamin === 'L') {
                    $tolak('id_hubungan_tujuan', 'Istri harus berjenis kelamin Perempuan.');
                }
            }
        }

        if ($galat === [] && ($kendala = self::kendala($data, (int) $keluarga->id)) !== null) {
            $tolak(filled($data['no_kk_tujuan'] ?? null) ? 'no_kk_tujuan' : 'jenis_mutasi', $kendala);
        }

        $menunggu = $keluarga->pengajuanMenunggu()->first(fn (ValidasiPerubahan $t): bool => $t->aksi === 'pindah'
            && ($t->nama_tabel === 'keluarga' || $data['jenis_mutasi'] === 'keluarga' || (int) $t->id_record === (int) ($data['id_anggota'] ?? 0)));
        if ($menunggu !== null) {
            $tolak('jenis_mutasi', "Pengajuan pindahnya sudah ada (tiket #{$menunggu->id}) dan masih menunggu. Tunggu selesai, atau batalkan dulu.");
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }
    }

    /**
     * Alasan perpindahan tidak bisa dijalankan saat ini, atau null bila bisa.
     *
     * @param  array<string, mixed>  $data
     */
    public static function kendala(array $data, ?int $idKeluarga): ?string
    {
        if (! Keluarga::withoutGlobalScopes()->whereKey($idKeluarga)->whereNull('deleted_at')->exists()) {
            return 'KK asalnya sudah tidak aktif.';
        }

        $tujuan = self::rtTujuan($data);
        if (! empty($data['id_wilayah_tujuan']) && ! $tujuan?->aktifEfektif()) {
            return 'RT tujuan sudah tidak aktif.';
        }

        if (($data['jenis_mutasi'] ?? 'keluarga') !== 'anggota') {
            $noKk = Keluarga::withoutGlobalScopes()->findOrFail($idKeluarga)->no_kk;

            return $tujuan !== null && Keluarga::denganNoKk((string) $noKk)->whereKeyNot($idKeluarga)->where('id_wilayah', $tujuan->id)->exists()
                ? 'No KK ini masih punya data lama di '.$tujuan->nama.'. Buka data lama itu dan ubah status anggotanya ke Menetap.'
                : null;
        }

        $anggota = Anggota::withoutGlobalScopes()->whereNull('deleted_at')->find((int) ($data['id_anggota'] ?? 0));
        if ($anggota === null || (int) $anggota->id_keluarga !== (int) $idKeluarga) {
            return 'Anggota ini sudah tidak ada di KK asalnya.';
        }

        if ((int) $anggota->id_hubungan === RefHubungan::KEPALA && filled($data['id_kepala_pengganti'] ?? null)
            && ! array_key_exists((int) $data['id_kepala_pengganti'], self::calonKepala($anggota->keluarga()->withoutGlobalScopes()->first(), (int) $anggota->id))) {
            return 'Kepala keluarga pengganti sudah tidak menetap di KK asal.';
        }

        if ($tujuan === null || blank($data['cara_kk'] ?? null)) {
            return null;
        }

        if ($data['cara_kk'] === 'baru') {
            return Keluarga::pesanNoKkBentrok((string) $data['no_kk_tujuan'], idRt: (int) $tujuan->id) !== null ? 'No KK ini sudah terdaftar. Pakai nomor KK yang baru, atau pilih masuk ke KK yang sudah ada.' : null;
        }

        $kk = self::kkTujuan($data);
        if ($kk === null || $kk->sudahPindah() || $kk->menungguDisahkan()) {
            return 'No KK ini belum terdaftar di '.$tujuan->nama.'. Periksa nomornya, atau pilih buat KK baru.';
        }

        if ((int) $kk->id === (int) $idKeluarga) {
            return 'Ini No KK asalnya. Isi No KK tujuan.';
        }

        return (int) ($data['id_hubungan_tujuan'] ?? 0) === RefHubungan::ISTRI
            && Anggota::withoutGlobalScopes()->whereNull('deleted_at')->where('id_keluarga', $kk->id)->where('id_hubungan', RefHubungan::KEPALA)->value('jenis_kelamin') === 'P'
            ? 'Kepala Keluarga di KK tujuan perempuan, jadi hubungannya tidak bisa Istri.'
            : null;
    }

    /** @param  array<string, mixed>  $data */
    public static function terapkan(array $data, ?int $idKeluarga): void
    {
        $keluarga = Keluarga::withoutGlobalScopes()->findOrFail($idKeluarga);
        $tujuan = self::rtTujuan($data);

        if (($data['jenis_mutasi'] ?? 'keluarga') !== 'anggota') {
            if ($tujuan !== null) {
                $keluarga->forceFill(['id_wilayah' => $tujuan->id] + (filled($data['alamat_tujuan'] ?? null) ? ['alamat' => $data['alamat_tujuan']] : []))->saveQuietly();
            } else {
                // Yang sudah meninggal tetap tercatat meninggal.
                Anggota::withoutGlobalScopes()->whereNull('deleted_at')->where('id_keluarga', $keluarga->id)->menetap()->update(['status_kependudukan' => 'pindah']);
            }

            return;
        }

        $anggota = Anggota::withoutGlobalScopes()->findOrFail((int) $data['id_anggota']);
        $kepalaPergi = (int) $anggota->id_hubungan === RefHubungan::KEPALA && filled($data['id_kepala_pengganti'] ?? null);
        $masukKk = $tujuan !== null && filled($data['cara_kk'] ?? null);

        if ($kepalaPergi) {
            $anggota->id_hubungan = RefHubungan::FAMILI_LAIN;
        }

        if ($masukKk) {
            $baru = $data['cara_kk'] === 'baru';
            $kkTujuan = $baru
                ? Keluarga::create([
                    'id_wilayah' => $tujuan->id,
                    'no_kk' => (string) $data['no_kk_tujuan'],
                    'alamat' => (string) $data['alamat_tujuan'],
                    'alamat_ktp' => (string) $data['alamat_tujuan'],
                    'kode_pos' => (string) ($data['kode_pos_tujuan'] ?? $keluarga->kode_pos),
                ])
                : self::kkTujuan($data);
            $anggota->id_keluarga = $kkTujuan->id;
            $anggota->id_hubungan = $baru ? RefHubungan::KEPALA : (int) $data['id_hubungan_tujuan'];
            $anggota->status_kawin = self::statusKawinBaru($data, $anggota);
        } else {
            $anggota->status_kependudukan = 'pindah';
        }
        $anggota->save();

        if ($kepalaPergi) {
            self::gantiKepala($keluarga->id, (int) $data['id_kepala_pengganti'], (int) $anggota->id);
        }
    }

    private static function gantiKepala(int $idKeluarga, int $idPengganti, int $idLama): void
    {
        $pengganti = Anggota::withoutGlobalScopes()->findOrFail($idPengganti);
        $hubunganPengganti = (int) $pengganti->id_hubungan;
        Anggota::lepaskanKepala($idKeluarga, $idPengganti);
        $pengganti->update(['id_hubungan' => RefHubungan::KEPALA]);

        Anggota::withoutGlobalScopes()->whereNull('deleted_at')->where('id_keluarga', $idKeluarga)->whereNotIn('id', [$idPengganti, $idLama])->get()
            ->each(fn (Anggota $a) => $a->update(['id_hubungan' => AturanKeluarga::hubunganSetelahGantiKepala($hubunganPengganti, (int) $a->id_hubungan)]));
    }

    /**
     * Baris Sebelum/Sesudah untuk tiket, supaya RW dan Desa tahu apa yang disahkan.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{label: string, sebelum: string, sesudah: string}>
     */
    public static function perubahan(array $data, Keluarga $keluarga): array
    {
        $asal = $keluarga->wilayah?->alamatLengkap() ?? '—';
        $tujuan = self::labelTujuan($data);
        $hub = fn (int $id): string => RefHubungan::find($id)?->nama ?? '—';

        if ($data['jenis_mutasi'] === 'keluarga') {
            return [
                ['label' => 'Wilayah / Status Domisili KK', 'sebelum' => $asal, 'sesudah' => $tujuan],
                ['label' => 'Alamat Domisili', 'sebelum' => $keluarga->alamat ?: '—', 'sesudah' => $data['alamat_tujuan'] ?: '—'],
            ];
        }

        $anggota = Anggota::findOrFail((int) $data['id_anggota']);
        $baris = [['label' => 'Alamat / Wilayah Tujuan', 'sebelum' => $asal, 'sesudah' => $tujuan]];

        if (filled($data['cara_kk'] ?? null)) {
            $baru = $data['cara_kk'] === 'baru';
            $baris[] = [
                'label' => 'Kartu Keluarga',
                'sebelum' => (string) $keluarga->no_kk_masked,
                'sesudah' => SensitiveData::mask((string) $data['no_kk_tujuan']).($baru ? ' (KK baru)' : ''),
            ];
            $baris[] = ['label' => 'Hubungan Keluarga', 'sebelum' => $hub((int) $anggota->id_hubungan), 'sesudah' => $hub($baru ? RefHubungan::KEPALA : (int) $data['id_hubungan_tujuan'])];
            $kawin = self::statusKawinBaru($data, $anggota);
            if ($kawin !== $anggota->status_kawin) {
                $baris[] = ['label' => 'Status Perkawinan', 'sebelum' => AuditFormatter::labelStatusKawin($anggota->status_kawin), 'sesudah' => AuditFormatter::labelStatusKawin($kawin)];
            }
        } else {
            array_unshift($baris, ['label' => 'Status Kependudukan', 'sebelum' => AuditFormatter::labelStatusKependudukan($anggota->status_kependudukan), 'sesudah' => 'Pindah']);
        }

        if ((int) $anggota->id_hubungan === RefHubungan::KEPALA && filled($data['id_kepala_pengganti'] ?? null)) {
            $pengganti = Anggota::findOrFail((int) $data['id_kepala_pengganti']);
            $baris[] = ['label' => 'Kepala Keluarga di KK asal', 'sebelum' => $anggota->nama_lengkap, 'sesudah' => $pengganti->nama_lengkap];
            foreach ($keluarga->anggota()->whereKeyNot([$anggota->id, $pengganti->id])->get() as $a) {
                $sesudah = AturanKeluarga::hubunganSetelahGantiKepala((int) $pengganti->id_hubungan, (int) $a->id_hubungan);
                if ($sesudah !== (int) $a->id_hubungan) {
                    $baris[] = ['label' => "Hubungan Keluarga ({$a->nama_lengkap})", 'sebelum' => $hub((int) $a->id_hubungan), 'sesudah' => $hub($sesudah)];
                }
            }
        }

        return $baris;
    }

    /** @param  array<string, mixed>  $data */
    public static function labelTujuan(array $data): string
    {
        return self::rtTujuan($data)?->alamatLengkap() ?? (filled($data['alamat_tujuan'] ?? null) ? (string) $data['alamat_tujuan'] : 'Keluar Desa');
    }

    /**
     * Anggota menetap yang bisa menggantikan kepala keluarga.
     *
     * @return array<int, string>
     */
    public static function calonKepala(?Keluarga $keluarga, int $kecualiId): array
    {
        if ($keluarga === null) {
            return [];
        }

        return Anggota::withoutGlobalScopes()->whereNull('deleted_at')->where('id_keluarga', $keluarga->id)->whereKeyNot($kecualiId)->menetap()
            ->orderBy('id_hubungan')->orderBy('tanggal_lahir')->get()
            ->filter(fn (Anggota $a): bool => AturanKeluarga::mustahil('id_hubungan', RefHubungan::KEPALA, ['tanggal_lahir' => $a->tanggal_lahir]) === null)
            ->mapWithKeys(fn (Anggota $a): array => [$a->id => $a->nama_lengkap.' ('.($a->hubungan?->nama ?? '—').')'])
            ->all();
    }

    /** @param  array<string, mixed>  $data */
    public static function beriTahuRtTujuan(ValidasiPerubahan $tiket, array $data): void
    {
        $tujuan = self::rtTujuan($data);
        if ($tujuan === null || (int) $tujuan->id === (int) $tiket->id_wilayah_rt) {
            return;
        }

        $kk = filled($data['cara_kk'] ?? null) ? self::kkTujuan($data) : Keluarga::withoutGlobalScopes()->find($tiket->id_keluarga);
        $penerima = User::where('role', Role::AdminRt->value)->where('id_wilayah', $tujuan->id)->where('is_active', true)->pluck('id');
        foreach ($penerima as $id) {
            NotifikasiValidasi::kirim(
                (int) $id,
                $tiket->id,
                NotifikasiValidasi::JENIS_DISETUJUI_DESA,
                'Warga baru di '.$tujuan->nama,
                "{$tiket->ringkasan} Datanya sekarang ada di RT Anda.",
                $kk ? '/admin/keluarga/'.$kk->id : null,
            );
        }
    }

    /** @param  array<string, mixed>  $data */
    private static function rtTujuan(array $data): ?Wilayah
    {
        return empty($data['id_wilayah_tujuan']) ? null : Wilayah::withoutGlobalScopes()->find((int) $data['id_wilayah_tujuan']);
    }

    /** @param  array<string, mixed>  $data */
    private static function kkTujuan(array $data): ?Keluarga
    {
        return Keluarga::denganNoKk((string) $data['no_kk_tujuan'])->whereNull('keluarga.deleted_at')->where('id_wilayah', (int) $data['id_wilayah_tujuan'])->first();
    }

    /**
     * Masuk KK lain sebagai istri atau menantu berarti sudah kawin.
     *
     * @param  array<string, mixed>  $data
     */
    private static function statusKawinBaru(array $data, Anggota $anggota): string
    {
        return ($data['cara_kk'] ?? null) === 'ada' && in_array((int) $data['id_hubungan_tujuan'], [RefHubungan::ISTRI, RefHubungan::MENANTU], true)
            ? 'kawin'
            : (string) $anggota->status_kawin;
    }
}
