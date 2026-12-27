<?php

namespace App\Models;

use App\Support\AuditFormatter;
use App\Support\MutasiWarga;
use App\Support\SensitiveData;
use App\Support\WilayahAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class ValidasiPerubahan extends Model
{
    public const STATUS_MENUNGGU_RW = 'menunggu_rw';

    public const STATUS_MENUNGGU_DESA = 'menunggu_desa';

    public const STATUS_DISETUJUI = 'disetujui';

    public const STATUS_DITOLAK = 'ditolak';

    public const STATUS_DIBATALKAN = 'dibatalkan';

    public const STATUS_MENUNGGU = [self::STATUS_MENUNGGU_RW, self::STATUS_MENUNGGU_DESA];

    /** Pengajuan yang tidak pernah menjadi data resmi. */
    public const STATUS_GAGAL = [self::STATUS_DITOLAK, self::STATUS_DIBATALKAN];

    protected $table = 'validasi_perubahan';

    protected $fillable = [
        'id_pengguna',
        'peran_pengaju',
        'aksi',
        'nama_tabel',
        'id_record',
        'id_keluarga',
        'id_wilayah_rt',
        'id_wilayah_rw',
        'id_wilayah_desa',
        'id_wilayah_tujuan',
        'status',
        'ringkasan',
        'catatan_pengaju',
        'payload',
        'id_verifikator_rw',
        'waktu_verifikasi_rw',
        'catatan_rw',
        'id_verifikator_desa',
        'waktu_verifikasi_desa',
        'catatan_desa',
    ];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'waktu_verifikasi_rw' => 'datetime',
            'waktu_verifikasi_desa' => 'datetime',
        ];
    }

    public function setPayloadAttribute(mixed $value): void
    {
        if ($value === null || $value === '' || $value === []) {
            $this->attributes['payload'] = null;

            return;
        }

        $json = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE);
        $this->attributes['payload'] = $json ? SensitiveData::encrypt($json) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayloadDataAttribute(): array
    {
        $raw = $this->attributes['payload'] ?? null;
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decrypted = SensitiveData::decrypt($raw);
        if (! is_string($decrypted) || $decrypted === '') {
            return [];
        }

        $decoded = json_decode($decrypted, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function pengaju(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_pengguna');
    }

    public function keluarga(): BelongsTo
    {
        return $this->belongsTo(Keluarga::class, 'id_keluarga')->withTrashed();
    }

    public function wilayahRt(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'id_wilayah_rt');
    }

    public function wilayahRw(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'id_wilayah_rw');
    }

    public function wilayahDesa(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'id_wilayah_desa');
    }

    public function wilayahTujuan(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'id_wilayah_tujuan');
    }

    public function verifikatorRw(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_verifikator_rw');
    }

    public function verifikatorDesa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_verifikator_desa');
    }

    public static function labelStatus(string $status): string
    {
        return match ($status) {
            self::STATUS_MENUNGGU_RW => 'Menunggu Verifikasi RW',
            self::STATUS_MENUNGGU_DESA => 'Menunggu Verifikasi Desa',
            self::STATUS_DISETUJUI => 'Disetujui (Terverifikasi Desa)',
            self::STATUS_DITOLAK => 'Ditolak (Dikembalikan)',
            self::STATUS_DIBATALKAN => 'Dibatalkan pengaju',
            default => ucfirst($status),
        };
    }

    public static function warnaStatus(string $status): string
    {
        return match ($status) {
            self::STATUS_MENUNGGU_RW => 'warning',
            self::STATUS_MENUNGGU_DESA => 'info',
            self::STATUS_DISETUJUI => 'success',
            self::STATUS_DITOLAK => 'danger',
            default => 'gray',
        };
    }

    public static function labelAksi(string $aksi): string
    {
        return match ($aksi) {
            'pindah' => 'Mutasi / Pindah',
            'created' => 'Penambahan Data',
            'updated' => 'Perubahan Data',
            'deleted' => 'Penghapusan / Arsip',
            'restored' => 'Pemulihan Arsip',
            default => ucfirst($aksi),
        };
    }

    public function bolehDiverifikasiRwOleh(User $user): bool
    {
        if ($this->status !== self::STATUS_MENUNGGU_RW) {
            return false;
        }

        if ($user->isSuperadmin() || $user->isAdmin()) {
            return true;
        }

        if ($user->isAdminRw()) {
            if ($this->id_wilayah_rw && $user->id_wilayah === $this->id_wilayah_rw) {
                return true;
            }
            $allowedRt = WilayahAccess::allowedRtIds($user) ?? [];

            return $this->id_wilayah_rt !== null && in_array($this->id_wilayah_rt, $allowedRt, true);
        }

        return false;
    }

    public function bolehDiverifikasiDesaOleh(User $user): bool
    {
        // Jaga rantai komando (chain of command):
        // Pengajuan Admin RT wajib lewat verifikasi Admin RW (status menjadi menunggu_desa) terlebih dahulu.
        if ($this->status !== self::STATUS_MENUNGGU_DESA) {
            return false;
        }

        if ($user->isSuperadmin() || $user->isAdmin()) {
            return true;
        }

        if ($user->isAdminDesa()) {
            if ($this->id_wilayah_desa && $user->id_wilayah === $this->id_wilayah_desa) {
                return true;
            }
            $allowedRt = WilayahAccess::allowedRtIds($user) ?? [];

            return $this->id_wilayah_rt !== null && in_array($this->id_wilayah_rt, $allowedRt, true);
        }

        return false;
    }

    public function bolehDitolakOleh(User $user): bool
    {
        if (! in_array($this->status, [self::STATUS_MENUNGGU_RW, self::STATUS_MENUNGGU_DESA], true)) {
            return false;
        }

        return $this->bolehDiverifikasiRwOleh($user) || $this->bolehDiverifikasiDesaOleh($user);
    }

    /** Pengaju boleh menarik pengajuannya sendiri selama belum disahkan Desa. */
    public function bolehDibatalkanOleh(User $user): bool
    {
        return in_array($this->status, self::STATUS_MENUNGGU, true) && (int) $this->id_pengguna === (int) $user->id;
    }

    /** KK baru yang gagal disahkan bisa dibetulkan lalu diajukan ulang tanpa mengetik dari awal. */
    public function bolehDiperbaikiOleh(User $user): bool
    {
        return $this->nama_tabel === 'keluarga'
            && $this->aksi === 'created'
            && in_array($this->status, self::STATUS_GAGAL, true)
            && (int) $this->id_pengguna === (int) $user->id
            && (bool) Keluarga::withoutGlobalScopes()->withTrashed()->find($this->id_record)?->pengajuanGagal();
    }

    public function scopeMenunggu(Builder $query): Builder
    {
        return $query->whereIn('status', self::STATUS_MENUNGGU);
    }

    public function batalkan(User $user): void
    {
        if (! $this->bolehDibatalkanOleh($user)) {
            throw new \LogicException('Pengajuan ini sudah selesai diproses, jadi tidak bisa dibatalkan.');
        }

        DB::transaction(function (): void {
            $this->update(['status' => self::STATUS_DIBATALKAN]);
            $this->rollbackPerubahan();
        });
    }

    public function setujuiOlehRw(User $user, ?string $catatan = null): void
    {
        if ($this->status !== self::STATUS_MENUNGGU_RW) {
            throw new \LogicException('Pengajuan ini sudah tidak menunggu verifikasi RW.');
        }

        $this->update([
            'status' => self::STATUS_MENUNGGU_DESA,
            'id_verifikator_rw' => $user->id,
            'waktu_verifikasi_rw' => now(),
            'catatan_rw' => $catatan,
        ]);

        $labelKk = $this->labelKeluargaTerkait();
        $tautanDetail = '/admin/konfirmasi-pengajuan?tiket='.$this->id;
        $catatanText = filled($catatan) ? " Catatan RW: {$catatan}" : '';

        // 1. Notifikasi ke pengaju (Admin RT)
        if ($this->id_pengguna && $this->id_pengguna !== $user->id) {
            NotifikasiValidasi::kirim(
                $this->id_pengguna,
                $this->id,
                NotifikasiValidasi::JENIS_DISETUJUI_RW,
                'Disetujui Admin RW · Diteruskan ke Desa',
                "Pengajuan {$labelKk} telah diverifikasi oleh {$user->name} (Admin RW) dan diteruskan ke Kepala Desa untuk pengesahan akhir.{$catatanText}",
                $tautanDetail,
            );
        }

        // 2. Notifikasi ke Admin Desa / Kepala Desa terkait
        if ($this->id_wilayah_desa) {
            $adminDesaIds = User::query()
                ->where('role', \App\Enums\Role::AdminDesa->value)
                ->where('id_wilayah', $this->id_wilayah_desa)
                ->where('is_active', true)
                ->pluck('id');

            foreach ($adminDesaIds as $desaUserId) {
                if ((int) $desaUserId === $user->id) {
                    continue;
                }
                NotifikasiValidasi::kirim(
                    (int) $desaUserId,
                    $this->id,
                    NotifikasiValidasi::JENIS_SIAP_DISAHKAN_DESA,
                    'Siap Disahkan · Lolos Verifikasi RW',
                    "Pengajuan {$labelKk} telah diverifikasi oleh {$user->name} (Admin RW) dan kini menunggu pengesahan akhir Desa.",
                    '/admin/validasi-perubahan',
                );
            }
        }
    }

    public function setujuiOlehDesa(User $user, ?string $catatan = null): void
    {
        if ($this->status !== self::STATUS_MENUNGGU_DESA) {
            throw new \LogicException('Pengajuan harus diverifikasi oleh Admin RW terlebih dahulu sebelum disahkan oleh Desa.');
        }

        if (($kendala = $this->kendalaPengesahan()) !== null) {
            throw new \LogicException($kendala);
        }

        $verifikatorRwSebelumnya = $this->id_verifikator_rw;

        $updates = [
            'status' => self::STATUS_DISETUJUI,
            'id_verifikator_desa' => $user->id,
            'waktu_verifikasi_desa' => now(),
            'catatan_desa' => $catatan,
        ];

        if ($this->id_verifikator_rw === null) {
            $updates['id_verifikator_rw'] = $user->id;
            $updates['waktu_verifikasi_rw'] = now();
            $updates['catatan_rw'] = $this->catatan_rw ?: 'Diajukan pada tingkat RW (langsung ke Desa)';
        }

        // Satu transaksi: status Disetujui tidak pernah tersimpan tanpa datanya.
        DB::transaction(function () use ($updates): void {
            $this->update($updates);
            $this->terapkanPerubahanSaatDisahkan();
            $this->terapkanDataPindahJikaAda();
        });

        $labelKk = $this->labelKeluargaTerkait();
        $tautanDetail = '/admin/konfirmasi-pengajuan?tiket='.$this->id;
        $catatanText = filled($catatan) ? " Catatan Desa: {$catatan}" : '';

        // 1. Notifikasi ke pengaju (Admin RT atau Admin RW) bahwa perubahan sudah resmi masuk database
        if ($this->id_pengguna && $this->id_pengguna !== $user->id) {
            NotifikasiValidasi::kirim(
                $this->id_pengguna,
                $this->id,
                NotifikasiValidasi::JENIS_DISETUJUI_DESA,
                'Verifikasi Berhasil · Perubahan Sudah Masuk',
                "Pengajuan {$labelKk} telah disahkan oleh {$user->name} (Desa). Perubahan kini resmi tersimpan di data utama.{$catatanText}",
                $tautanDetail,
            );
        }

        // 2. Notifikasi ke Admin RW verifikator (jika berbeda dari pengaju & verifikator Desa)
        if ($verifikatorRwSebelumnya && $verifikatorRwSebelumnya !== $this->id_pengguna && $verifikatorRwSebelumnya !== $user->id) {
            NotifikasiValidasi::kirim(
                $verifikatorRwSebelumnya,
                $this->id,
                NotifikasiValidasi::JENIS_DISETUJUI_DESA,
                'Pengajuan RT Disahkan Desa · Data Masuk',
                "Pengajuan {$labelKk} yang Anda verifikasi telah resmi disahkan oleh {$user->name} (Desa) dan perubahan sudah masuk ke database.{$catatanText}",
                $tautanDetail,
            );
        }
    }

    /**
     * Menerapkan perubahan tertunda (staged) ke data resmi tepat setelah disahkan oleh Kepala Desa.
     */
    protected function terapkanPerubahanSaatDisahkan(): void
    {
        $payload = $this->payloadData;
        $rawAfter = $payload['raw_after'] ?? null;

        if ($this->aksi === 'created') {
            return;
        }

        $model = match ($this->nama_tabel) {
            'keluarga' => Keluarga::withoutGlobalScopes()->withTrashed()->find($this->id_record),
            'anggota' => Anggota::withoutGlobalScopes()->withTrashed()->find($this->id_record),
            'aset_keluarga' => AsetKeluarga::withoutGlobalScopes()->find($this->id_record),
            'ekonomi_keluarga' => EkonomiKeluarga::withoutGlobalScopes()->find($this->id_record),
            default => null,
        };

        if (! $model) {
            return;
        }

        if ($this->aksi === 'deleted') {
            Model::withoutEvents(fn () => $model->delete());

            return;
        }

        if ($this->aksi === 'restored') {
            if ($model instanceof Anggota) {
                $model->pulihkanTanpaPeristiwa();
            } elseif ($model instanceof Keluarga) {
                Model::withoutEvents(fn () => $model->restore());
            }

            return;
        }

        if (! in_array($this->aksi, ['updated', 'pindah'], true) || ! is_array($rawAfter) || $rawAfter === []) {
            return;
        }

        $kolom = $this->kolomBerubah();
        if ($model instanceof Anggota) {
            $kolom = $this->siapkanGantiKepala($model, $kolom);
        }
        if ($kolom === []) {
            return;
        }

        if ($model->usesTimestamps() && $model->getUpdatedAtColumn()) {
            $kolom[$model->getUpdatedAtColumn()] = now();
        }

        DB::table($model->getTable())
            ->where($model->getKeyName(), $model->getKey())
            ->update($kolom);
    }

    /**
     * Hanya kolom yang memang diubah pengaju. Kolom lain dibiarkan mengikuti data
     * resmi saat ini, supaya dua pengajuan untuk orang yang sama tidak saling menimpa.
     *
     * @return array<string, mixed>
     */
    private function kolomBerubah(): array
    {
        $payload = $this->payloadData;
        $sebelum = $payload['raw_before'] ?? [];
        $sesudah = $payload['raw_after'] ?? [];
        $seragam = fn (mixed $v): string => is_bool($v) ? (string) (int) $v : (string) preg_replace('/^(\d{4}-\d{2}-\d{2}) 00:00:00$/', '$1', (string) $v);

        $kolom = array_filter(
            $sesudah,
            fn (mixed $nilai, string $k): bool => ! array_key_exists($k, $sebelum) || $seragam($nilai) !== $seragam($sebelum[$k]),
            ARRAY_FILTER_USE_BOTH,
        );

        // Profil tambahan tersimpan dalam satu kolom, jadi digabung per isian.
        if (array_key_exists('profil', $kolom)) {
            $lama = self::bukaProfil($sebelum['profil'] ?? null);
            $baru = self::bukaProfil($kolom['profil']);
            $kini = self::bukaProfil(DB::table('anggota')->where('id', $this->id_record)->value('profil'));
            foreach (array_keys($lama + $baru) as $k) {
                if (($lama[$k] ?? null) !== ($baru[$k] ?? null)) {
                    $kini[$k] = $baru[$k] ?? null;
                }
            }
            $kini = array_filter($kini, fn (mixed $v): bool => filled($v));
            $kolom['profil'] = $kini === [] ? null : Crypt::encryptString((string) json_encode($kini, JSON_UNESCAPED_UNICODE));
        }

        return $kolom;
    }

    /** @return array<string, mixed> */
    private static function bukaProfil(mixed $mentah): array
    {
        if (! is_string($mentah) || $mentah === '') {
            return [];
        }

        try {
            $isi = json_decode(Crypt::decryptString($mentah), true);
        } catch (\Throwable) {
            return [];
        }

        return is_array($isi) ? $isi : [];
    }

    /**
     * Kepala lama dan kepala baru berganti bersamaan, sehingga KK selalu punya
     * tepat satu kepala dalam urutan persetujuan apa pun.
     *
     * @param  array<string, mixed>  $kolom
     * @return array<string, mixed>
     */
    private function siapkanGantiKepala(Anggota $model, array $kolom): array
    {
        if (! array_key_exists('id_hubungan', $kolom)) {
            return $kolom;
        }

        if ((int) $kolom['id_hubungan'] !== RefHubungan::KEPALA) {
            if ((int) $model->id_hubungan === RefHubungan::KEPALA) {
                unset($kolom['id_hubungan'], $kolom['kepala_lock']);
            }

            return $kolom;
        }

        $lama = $this->payloadData['kepala_lama'] ?? [];
        Anggota::lepaskanKepala((int) $model->id_keluarga, (int) $model->id, isset($lama['id_hubungan']) ? (int) $lama['id_hubungan'] : null);
        $kolom['kepala_lock'] = $model->id_keluarga;

        return $kolom;
    }

    /** Alasan pengajuan ini tidak bisa disahkan sekarang, atau null bila aman. */
    public function kendalaPengesahan(): ?string
    {
        $payload = $this->payloadData;

        if (is_array($payload['data_pindah'] ?? null)) {
            return MutasiWarga::kendala($payload['data_pindah'], $this->id_keluarga);
        }

        if (! in_array($this->nama_tabel, ['keluarga', 'anggota'], true) || ! in_array($this->aksi, ['updated', 'pindah'], true)) {
            return null;
        }

        $kolom = $this->kolomBerubah();
        if ($this->nama_tabel === 'keluarga') {
            $keluarga = Keluarga::withoutGlobalScopes()->find($this->id_record);
            $bentrok = $keluarga !== null && isset($kolom['no_kk_hash'])
                && Keluarga::pesanNoKkBentrok((string) SensitiveData::decrypt($kolom['no_kk']), $keluarga, ! $keluarga->sudahPindah(), (int) $keluarga->id_wilayah) !== null;
        } else {
            $anggota = Anggota::withoutGlobalScopes()->find($this->id_record);
            $status = $kolom['status_kependudukan'] ?? $anggota?->status_kependudukan;
            $bentrok = $anggota !== null && (isset($kolom['nik_hash']) || isset($kolom['status_kependudukan']))
                && Anggota::pesanNikBentrok((string) (isset($kolom['nik']) ? SensitiveData::decrypt($kolom['nik']) : $anggota->nik), $anggota, $status) !== null;
        }

        return $bentrok
            ? ($this->nama_tabel === 'keluarga' ? 'No KK' : 'NIK').' ini sudah dipakai data lain. Tolak pengajuan ini agar pengaju bisa memeriksanya.'
            : null;
    }

    public function tolak(User $user, string $alasan): void
    {
        if (! in_array($this->status, self::STATUS_MENUNGGU, true)) {
            throw new \LogicException('Pengajuan ini sudah selesai diproses.');
        }

        $ditolakRw = $this->status === self::STATUS_MENUNGGU_RW && $user->isAdminRw();
        $verifikatorRwSebelumnya = $this->id_verifikator_rw;

        $updates = [
            'status' => self::STATUS_DITOLAK,
        ];

        if ($ditolakRw) {
            $updates['id_verifikator_rw'] = $user->id;
            $updates['waktu_verifikasi_rw'] = now();
            $updates['catatan_rw'] = $alasan;
        } else {
            $updates['id_verifikator_desa'] = $user->id;
            $updates['waktu_verifikasi_desa'] = now();
            $updates['catatan_desa'] = $alasan;
        }

        DB::transaction(function () use ($updates): void {
            $this->update($updates);
            $this->rollbackPerubahan();
        });

        $labelKk = $this->labelKeluargaTerkait();
        $tautanDetail = '/admin/konfirmasi-pengajuan?tiket='.$this->id;

        if ($this->id_pengguna && $this->id_pengguna !== $user->id) {
            NotifikasiValidasi::kirim(
                $this->id_pengguna,
                $this->id,
                $ditolakRw ? NotifikasiValidasi::JENIS_DITOLAK_RW : NotifikasiValidasi::JENIS_DITOLAK_DESA,
                $ditolakRw ? 'Pengajuan Ditolak oleh Admin RW' : 'Pengajuan Ditolak oleh Desa',
                "Pengajuan {$labelKk} ditolak oleh {$user->name}. Alasan: {$alasan}. Data utama tidak berubah.",
                $tautanDetail,
            );
        }

        if (! $ditolakRw && $verifikatorRwSebelumnya && $verifikatorRwSebelumnya !== $this->id_pengguna && $verifikatorRwSebelumnya !== $user->id) {
            NotifikasiValidasi::kirim(
                $verifikatorRwSebelumnya,
                $this->id,
                NotifikasiValidasi::JENIS_DITOLAK_DESA,
                'Pengajuan RT Ditolak oleh Desa',
                "Pengajuan {$labelKk} yang Anda teruskan ditolak pada tahap Desa oleh {$user->name}. Alasan: {$alasan}.",
                $tautanDetail,
            );
        }
    }

    protected function terapkanDataPindahJikaAda(): void
    {
        $dataPindah = $this->payloadData['data_pindah'] ?? null;

        if (is_array($dataPindah)) {
            MutasiWarga::terapkan($dataPindah, $this->id_keluarga);
            MutasiWarga::beriTahuRtTujuan($this, $dataPindah);
        }
    }

    public function rollbackPerubahan(): void
    {
        $payload = $this->payloadData;
        $rawBefore = $payload['raw_before'] ?? null;

        // Jika perubahan memang ditahan (deferred) dan belum pernah diterapkan ke data utama,
        // hanya aksi 'created' (record baru yang masih tersembunyi) yang perlu dihapus/diarsipkan.
        if (! empty($payload['deferred']) && $this->aksi !== 'created') {
            return;
        }

        if ($this->nama_tabel === 'keluarga') {
            $model = Keluarga::withoutGlobalScopes()->withTrashed()->find($this->id_record);
            if (! $model) {
                return;
            }
            if ($this->aksi === 'created') {
                Model::withoutEvents(fn () => $model->delete());
            } elseif ($this->aksi === 'deleted') {
                Model::withoutEvents(fn () => $model->restore());
            } elseif (is_array($rawBefore) && $rawBefore !== []) {
                DB::table($model->getTable())
                    ->where($model->getKeyName(), $model->getKey())
                    ->update($rawBefore);
            }

            return;
        }

        if ($this->nama_tabel === 'anggota') {
            $model = Anggota::withoutGlobalScopes()->withTrashed()->find($this->id_record);
            if (! $model) {
                return;
            }
            if ($this->aksi === 'created') {
                Model::withoutEvents(fn () => $model->delete());
            } elseif ($this->aksi === 'deleted') {
                Model::withoutEvents(fn () => $model->restore());
            } elseif (is_array($rawBefore) && $rawBefore !== []) {
                DB::table($model->getTable())
                    ->where($model->getKeyName(), $model->getKey())
                    ->update($rawBefore);
            }

            return;
        }

        if ($this->nama_tabel === 'aset_keluarga') {
            $model = AsetKeluarga::withoutGlobalScopes()->find($this->id_record);
            if ($this->aksi === 'created' && $model) {
                Model::withoutEvents(fn () => $model->delete());
            } elseif ($this->aksi === 'deleted' && ! $model && is_array($rawBefore) && $rawBefore !== []) {
                DB::table('aset_keluarga')->insert($rawBefore);
            } elseif (is_array($rawBefore) && $rawBefore !== [] && $model) {
                DB::table($model->getTable())
                    ->where($model->getKeyName(), $model->getKey())
                    ->update($rawBefore);
            }

            return;
        }

        if ($this->nama_tabel === 'ekonomi_keluarga') {
            $model = EkonomiKeluarga::withoutGlobalScopes()->find($this->id_record);
            if ($this->aksi === 'created' && $model) {
                Model::withoutEvents(fn () => $model->delete());
            } elseif ($this->aksi === 'deleted' && ! $model && is_array($rawBefore) && $rawBefore !== []) {
                DB::table('ekonomi_keluarga')->insert($rawBefore);
            } elseif (is_array($rawBefore) && $rawBefore !== [] && $model) {
                DB::table($model->getTable())
                    ->where($model->getKeyName(), $model->getKey())
                    ->update($rawBefore);
            }
        }
    }

    /**
     * Anggota yang diajukan bersama KK baru. Tiket lama yang belum menyimpan
     * daftarnya memakai data anggota KK saat ini.
     *
     * @return list<array<string, string>>
     */
    public function anggotaDiajukan(): array
    {
        if ($this->nama_tabel !== 'keluarga' || $this->aksi !== 'created') {
            return [];
        }

        return $this->payloadData['anggota_diajukan'] ?? AuditFormatter::ringkasanAnggota((int) $this->id_record);
    }

    public function labelKeluargaTerkait(): string
    {
        $payload = $this->payloadData;
        $konteks = $payload['konteks'] ?? [];
        $sesudah = $payload['sesudah'] ?? [];
        $sebelum = $payload['sebelum'] ?? [];

        if (! empty($sesudah['Kartu Keluarga (Kepala)'])) {
            return 'KK '.$sesudah['Kartu Keluarga (Kepala)'];
        }
        if (! empty($sesudah['Milik Keluarga (Kepala KK)'])) {
            return 'KK '.$sesudah['Milik Keluarga (Kepala KK)'];
        }
        if (! empty($sesudah['Kepala Keluarga'])) {
            return 'KK '.$sesudah['Kepala Keluarga'];
        }
        if (! empty($sebelum['Kepala Keluarga'])) {
            return 'KK '.$sebelum['Kepala Keluarga'];
        }
        if (! empty($konteks['nama_subjek'])) {
            return (string) $konteks['nama_subjek'];
        }

        return $this->id_keluarga ? 'KK #'.$this->id_keluarga : 'Data #'.$this->id_record;
    }
}

