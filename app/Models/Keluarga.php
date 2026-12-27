<?php

namespace App\Models;

use App\Scopes\WilayahScope;
use App\Support\SensitiveData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

// PRD §8: no_kk/alamat tersimpan terenkripsi; akses properti mengembalikan
// plaintext sehingga dekripsi penuh hanya terjadi saat record dibaca (§7.5).
// $hidden mencegah plaintext ikut ke serialisasi (log/API/debug).
class Keluarga extends Model
{
    use SoftDeletes;

    protected $table = 'keluarga';

    protected $fillable = ['id_wilayah', 'no_kk', 'alamat', 'alamat_ktp', 'kode_pos', 'is_locked', 'created_by'];

    protected $hidden = ['no_kk', 'alamat', 'alamat_ktp'];

    protected static function booted(): void
    {
        static::addGlobalScope(new WilayahScope);

        // KK dari pengajuan yang gagal digantikan oleh pengajuan ulangnya.
        static::saving(function (Keluarga $keluarga): void {
            if ($keluarga->isDirty('no_kk_hash')) {
                static::denganNoKk((string) $keluarga->no_kk)->whereKeyNot($keluarga->id ?? 0)->get()
                    ->filter(fn (Keluarga $bekas): bool => $bekas->pengajuanGagal())
                    ->each(fn (Keluarga $bekas) => static::withoutEvents(fn () => $bekas->forceDelete()));
            }
        });
    }

    public function setNoKkAttribute(string $value): void
    {
        if ($this->exists && isset($this->attributes['no_kk']) && $this->no_kk === $value) {
            return;
        }

        $this->attributes['no_kk'] = SensitiveData::encrypt($value);
        $this->attributes['no_kk_hash'] = SensitiveData::hash(SensitiveData::digits($value));
    }

    public function getNoKkAttribute(?string $value): ?string
    {
        return SensitiveData::decrypt($value);
    }

    public function getNoKkMaskedAttribute(): ?string
    {
        return $this->no_kk === null ? null : SensitiveData::mask($this->no_kk);
    }

    /** Penuh atau tersamar, sesuai hak pengguna yang sedang masuk. */
    public function noKkTampil(): ?string
    {
        return auth()->user()?->bolehLihatDataPenuh() ? $this->no_kk : $this->no_kk_masked;
    }

    public function setAlamatAttribute(string $value): void
    {
        if ($this->exists && isset($this->attributes['alamat']) && $this->alamat === $value) {
            return;
        }

        $this->attributes['alamat'] = SensitiveData::encrypt($value);
    }

    public function getAlamatAttribute(?string $value): ?string
    {
        return SensitiveData::decrypt($value);
    }

    public function setAlamatKtpAttribute(?string $value): void
    {
        $normalized = ($value !== null && $value !== '') ? $value : null;
        if ($this->exists && array_key_exists('alamat_ktp', $this->attributes)) {
            $currentRaw = $this->attributes['alamat_ktp'];
            $currentDecrypted = ($currentRaw !== null && $currentRaw !== '') ? SensitiveData::decrypt($currentRaw) : null;
            if ($currentDecrypted === $normalized || ($currentDecrypted === null && $normalized === $this->alamat)) {
                return;
            }
        }

        $this->attributes['alamat_ktp'] = $normalized !== null
            ? SensitiveData::encrypt($normalized)
            : null;
    }

    public function getAlamatKtpAttribute(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $this->alamat;
        }

        return SensitiveData::decrypt($value);
    }

    public function isLocked(): bool
    {
        return (bool) ($this->is_locked ?? false);
    }

    /**
     * Hanya menampilkan keluarga yang sudah lolos verifikasi berjenjang
     * (menyembunyikan pengajuan KK baru yang masih berstatus menunggu_rw / menunggu_desa).
     */
    public function scopeTerverifikasi(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('validasi_perubahan')) {
                return $query;
            }
        } catch (\Throwable) {
            return $query;
        }

        return $query->whereNotIn('keluarga.id', function ($sq): void {
            $sq->select('id_record')
                ->from('validasi_perubahan')
                ->where('nama_tabel', 'keluarga')
                ->where('aksi', 'created')
                ->whereIn('status', [
                    ValidasiPerubahan::STATUS_MENUNGGU_RW,
                    ValidasiPerubahan::STATUS_MENUNGGU_DESA,
                ]);
        });
    }

    /** Melewati KK arsip yang berasal dari pengajuan ditolak atau dibatalkan. */
    public function scopeTanpaPengajuanGagal(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(fn ($q) => $q->whereNull('keluarga.deleted_at')
            ->orWhereNotIn('keluarga.id', ValidasiPerubahan::query()->select('id_record')
                ->where('nama_tabel', 'keluarga')->where('aksi', 'created')->whereIn('status', ValidasiPerubahan::STATUS_GAGAL)));
    }

    /** Pernah diajukan sebagai data baru dan belum pernah disahkan. */
    public static function tiketHanyaGagal(string $tabel, int $id): bool
    {
        $tiket = ValidasiPerubahan::where('nama_tabel', $tabel)->where('id_record', $id)->get(['aksi', 'status']);

        return $tiket->contains(fn (ValidasiPerubahan $t): bool => $t->aksi === 'created' && in_array($t->status, ValidasiPerubahan::STATUS_GAGAL, true))
            && ! $tiket->contains(fn (ValidasiPerubahan $t): bool => $t->status === ValidasiPerubahan::STATUS_DISETUJUI);
    }

    /** KK baru yang ditolak atau dibatalkan; nomornya bebas dipakai untuk mengajukan ulang. */
    public function pengajuanGagal(): bool
    {
        return $this->trashed() && self::tiketHanyaGagal('keluarga', (int) $this->id);
    }

    public function menungguDisahkan(): bool
    {
        return ValidasiPerubahan::where('nama_tabel', 'keluarga')->where('id_record', $this->id)->where('aksi', 'created')->menunggu()->exists();
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, ValidasiPerubahan> */
    public function pengajuanMenunggu(): \Illuminate\Database\Eloquent\Collection
    {
        return ValidasiPerubahan::with('pengaju')->where('id_keluarga', $this->id)->menunggu()->oldest('id')->get();
    }

    // Pencarian persis via hash (PRD F7), termasuk baris soft-deleted agar
    // input ulang dapat menawarkan pemulihan (§8a), bukan duplikat baru.
    public static function findByNoKk(string $noKk): ?self
    {
        return static::denganNoKk($noKk)->first();
    }

    /** No KK persis. Bila keluarganya pernah pindah desa, KK yang masih ditinggali lebih dulu. */
    public function scopeNoKkPersis(\Illuminate\Database\Eloquent\Builder $query, string $noKk): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('keluarga.no_kk_hash', SensitiveData::hash(SensitiveData::digits($noKk)))
            ->orderByRaw('case when keluarga.deleted_at is null then 0 else 1 end')
            ->orderByRaw("case when exists (select 1 from anggota where anggota.id_keluarga = keluarga.id and anggota.deleted_at is null and anggota.status_kependudukan = 'menetap') then 0 else 1 end")
            ->orderByDesc('keluarga.id');
    }

    /** Semua wilayah, termasuk arsip. */
    public static function denganNoKk(string $noKk): \Illuminate\Database\Eloquent\Builder
    {
        return static::withoutGlobalScopes()->noKkPersis($noKk);
    }

    /** Tidak ada lagi yang menetap karena penghuninya pindah. */
    public function sudahPindah(): bool
    {
        $status = Anggota::withoutGlobalScopes()->where('id_keluarga', $this->id)
            ->when(! $this->trashed(), fn ($q) => $q->whereNull('deleted_at'))
            ->pluck('status_kependudukan');

        return $status->contains('pindah') && ! $status->contains('menetap');
    }

    /**
     * Alasan No KK tidak bisa dipakai, atau null bila bisa. KK yang seluruh
     * keluarganya sudah Pindah melepas nomornya untuk RT lain.
     *
     * @param  ?self  $sendiri  KK yang sedang diubah, null untuk KK baru
     * @param  bool  $masihMenetap  ada anggota yang menetap setelah disimpan
     */
    public static function pesanNoKkBentrok(string $noKk, ?self $sendiri = null, bool $masihMenetap = true, ?int $idRt = null): ?string
    {
        $lain = static::denganNoKk($noKk)->whereKeyNot($sendiri?->id ?? 0)->get()->reject(fn (Keluarga $k): bool => $k->pengajuanGagal());
        if ($idRt !== null && $lain->contains(fn (Keluarga $k): bool => (int) $k->id_wilayah === $idRt && ! $k->trashed() && $k->sudahPindah())) {
            return 'No KK ini sudah ada di RT ini dengan status Pindah. Buka data lamanya, lalu ubah status anggotanya ke Menetap.';
        }

        if ($sendiri !== null && ! $masihMenetap && $sendiri->no_kk === $noKk) {
            return null;
        }

        $aktif = $lain->first(fn (Keluarga $k): bool => ! $k->sudahPindah() || ($k->trashed() && (int) $k->id_wilayah === $idRt));

        return match (true) {
            $aktif === null => null,
            $aktif->trashed() => 'No KK ini ada di arsip (terhapus). Pulihkan dulu lewat filter Sampah di daftar, lalu edit.',
            default => 'No KK sudah terdaftar. Buka data keluarga yang ada untuk melihat atau mengubahnya. Bila keluarganya pindah ke sini, RT asalnya perlu mengajukan Pindah dulu.',
        };
    }

    public function wilayah(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'id_wilayah');
    }

    public function anggota(): HasMany
    {
        return $this->hasMany(Anggota::class, 'id_keluarga');
    }

    public function anggotaTrashed(): HasMany
    {
        return $this->hasMany(Anggota::class, 'id_keluarga')->onlyTrashed();
    }

    // Dipakai kolom "Kepala keluarga" di daftar (id_hubungan kepala = 1).
    public function kepala(): HasOne
    {
        return $this->hasOne(Anggota::class, 'id_keluarga')
            ->where('id_hubungan', RefHubungan::KEPALA);
    }

    public function ekonomi(): HasMany
    {
        return $this->hasMany(EkonomiKeluarga::class, 'id_keluarga');
    }

    public function aset(): HasMany
    {
        return $this->hasMany(AsetKeluarga::class, 'id_keluarga');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function riwayatAktivitas(): \Illuminate\Database\Eloquent\Builder
    {
        $anggotaIds = Anggota::withoutGlobalScopes()->withTrashed()->where('id_keluarga', $this->id)->pluck('id')->all();
        $asetIds = AsetKeluarga::withoutGlobalScopes()->where('id_keluarga', $this->id)->pluck('id')->all();
        $ekonomiIds = EkonomiKeluarga::withoutGlobalScopes()->where('id_keluarga', $this->id)->pluck('id')->all();

        return AuditLog::with(['pengguna.wilayah'])
            ->where(function ($query) use ($anggotaIds, $asetIds, $ekonomiIds) {
                $query->where(function ($q) {
                    $q->where('nama_tabel', 'keluarga')
                        ->where('id_record', $this->id);
                });

                if (! empty($anggotaIds)) {
                    $query->orWhere(function ($q) use ($anggotaIds) {
                        $q->where('nama_tabel', 'anggota')
                            ->whereIn('id_record', $anggotaIds);
                    });
                }

                if (! empty($asetIds)) {
                    $query->orWhere(function ($q) use ($asetIds) {
                        $q->where('nama_tabel', 'aset_keluarga')
                            ->whereIn('id_record', $asetIds);
                    });
                }

                if (! empty($ekonomiIds)) {
                    $query->orWhere(function ($q) use ($ekonomiIds) {
                        $q->where('nama_tabel', 'ekonomi_keluarga')
                            ->whereIn('id_record', $ekonomiIds);
                    });
                }
            })
            ->orderBy('waktu', 'desc')
            ->orderBy('id', 'desc');
    }
}
