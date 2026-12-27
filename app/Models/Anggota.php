<?php

namespace App\Models;

use App\Scopes\WilayahScope;
use App\Support\SensitiveData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

// PRD §8: identitas tersimpan terenkripsi; kepala_lock menegakkan tepat satu
// kepala keluarga di level database (UNIQUE, NULL untuk non-kepala).
class Anggota extends Model
{
    use SoftDeletes;

    protected $table = 'anggota';

    protected $fillable = [
        'profil',
        'id_keluarga', 'nik', 'nama_lengkap', 'tempat_lahir', 'tanggal_lahir',
        'jenis_kelamin', 'status_kawin', 'status_kependudukan', 'id_agama', 'id_pendidikan',
        'id_pekerjaan', 'id_hubungan', 'nama_ayah', 'nama_ibu', 'penghasilan_bulanan',
        'created_by',
    ];

    protected $hidden = ['profil', 'nik', 'nama_lengkap', 'nama_ayah', 'nama_ibu', 'penghasilan_bulanan'];

    protected function casts(): array
    {
        return ['tanggal_lahir' => 'date', 'profil' => 'encrypted:array'];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new WilayahScope);

        // NIK dari pengajuan yang gagal bebas dipakai lagi.
        static::saving(function (Anggota $anggota) {
            if ($anggota->isDirty('nik_hash')) {
                static::denganNik((string) $anggota->nik)->whereKeyNot($anggota->id ?? 0)->get()
                    ->filter(fn (Anggota $bekas): bool => $bekas->pengajuanGagal())
                    ->each(fn (Anggota $bekas) => static::withoutEvents(fn () => $bekas->forceDelete()));
            }
        });

        // Kepalanya sudah digantikan orang lain: anggota lama kembali sebagai famili lain.
        static::restoring(function (Anggota $anggota) {
            if ((int) $anggota->id_hubungan === RefHubungan::KEPALA && $anggota->adaKepalaLain()) {
                $anggota->id_hubungan = RefHubungan::FAMILI_LAIN;
            }
        });

        static::saving(function (Anggota $anggota) {
            if (empty($anggota->status_kependudukan)) {
                $anggota->status_kependudukan = 'menetap';
            }

            $anggota->kepala_lock = (int) $anggota->id_hubungan === RefHubungan::KEPALA
                ? $anggota->id_keluarga
                : null;

            if ($anggota->exists && $anggota->isDirty('profil')) {
                $rawOld = $anggota->getRawOriginal('profil');
                $oldProfil = null;
                if (is_string($rawOld) && $rawOld !== '') {
                    try {
                        $oldProfil = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($rawOld), true);
                    } catch (\Throwable) {
                        $oldProfil = null;
                    }
                }
                $cleanOld = is_array($oldProfil) ? array_filter($oldProfil, fn ($v) => $v !== null && $v !== '') : [];
                $cleanNew = is_array($anggota->profil) ? array_filter($anggota->profil, fn ($v) => $v !== null && $v !== '') : [];
                if ($cleanOld == $cleanNew) {
                    $anggota->setRawAttributes(array_merge($anggota->getAttributes(), ['profil' => $rawOld]));
                }
            }
        });
    }

    /** nik_lock dihitung database dan tidak boleh ikut ditulis ulang saat tiket diterapkan. */
    public function setRawAttributes(array $attributes, $sync = false)
    {
        unset($attributes['nik_lock']);

        return parent::setRawAttributes($attributes, $sync);
    }

    public function setNikAttribute(string $value): void
    {
        if ($this->exists && isset($this->attributes['nik']) && $this->nik === $value) {
            return;
        }

        $this->attributes['nik'] = SensitiveData::encrypt($value);
        $this->attributes['nik_hash'] = SensitiveData::hash(SensitiveData::digits($value));
    }

    public function getNikAttribute(?string $value): ?string
    {
        return SensitiveData::decrypt($value);
    }

    public function getNikMaskedAttribute(): ?string
    {
        return $this->nik === null ? null : SensitiveData::mask($this->nik);
    }

    /** Penuh atau tersamar, sesuai hak pengguna yang sedang masuk. */
    public function nikTampil(): ?string
    {
        return auth()->user()?->bolehLihatDataPenuh() ? $this->nik : $this->nik_masked;
    }

    public function setNamaLengkapAttribute(string $value): void
    {
        if ($this->exists && isset($this->attributes['nama_lengkap']) && $this->nama_lengkap === $value) {
            return;
        }

        $this->attributes['nama_lengkap'] = SensitiveData::encrypt($value);
        // Indeks butir untuk pencarian nama (pendamping nik_hash).
        $this->attributes['nama_tokens'] = implode(' ', SensitiveData::nameTokens($value));
    }

    public function getNamaLengkapAttribute(?string $value): ?string
    {
        return SensitiveData::decrypt($value);
    }

    public function setNamaAyahAttribute(?string $value): void
    {
        $normalized = ($value !== null && $value !== '') ? $value : null;
        if ($this->exists && array_key_exists('nama_ayah', $this->attributes) && $this->nama_ayah === $normalized) {
            return;
        }

        $this->attributes['nama_ayah'] = $normalized === null ? null : SensitiveData::encrypt($normalized);
    }

    public function getNamaAyahAttribute(?string $value): ?string
    {
        return SensitiveData::decrypt($value);
    }

    public function setNamaIbuAttribute(?string $value): void
    {
        $normalized = ($value !== null && $value !== '') ? $value : null;
        if ($this->exists && array_key_exists('nama_ibu', $this->attributes) && $this->nama_ibu === $normalized) {
            return;
        }

        $this->attributes['nama_ibu'] = $normalized === null ? null : SensitiveData::encrypt($normalized);
    }

    public function getNamaIbuAttribute(?string $value): ?string
    {
        return SensitiveData::decrypt($value);
    }

    public function setPenghasilanBulananAttribute($value): void
    {
        $normalized = ($value === null || $value === '') ? null : (string) $value;
        if ($this->exists && array_key_exists('penghasilan_bulanan', $this->attributes) && $this->penghasilan_bulanan === $normalized) {
            return;
        }

        $this->attributes['penghasilan_bulanan'] = $normalized === null
            ? null
            : SensitiveData::encrypt($normalized);
    }

    public function getPenghasilanBulananAttribute(?string $value): ?string
    {
        return SensitiveData::decrypt($value);
    }

    /**
     * Anggota satu KK dalam bentuk yang dipakai App\Support\AturanKeluarga.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function barisAturan(int $idKeluarga): array
    {
        return static::withoutGlobalScopes()
            ->where('id_keluarga', $idKeluarga)
            ->whereNull('deleted_at')
            ->get()
            ->mapWithKeys(fn (Anggota $a): array => [$a->id => [
                ...$a->only(['nik', 'nama_lengkap', 'jenis_kelamin', 'status_kependudukan', 'status_kawin', 'id_agama', 'id_pendidikan', 'id_pekerjaan', 'id_hubungan', 'nama_ayah', 'nama_ibu', 'penghasilan_bulanan', 'profil']),
                'tanggal_lahir' => $a->tanggal_lahir?->format('Y-m-d'),
            ]])
            ->all();
    }

    /** Hanya warga yang datanya sudah sah: KK aktif dan tidak sedang menunggu persetujuan. */
    public function scopeResmi(Builder $query): Builder
    {
        return $query
            ->whereHas('keluarga', fn (Builder $q): Builder => $q->terverifikasi())
            ->whereNotIn('anggota.id', ValidasiPerubahan::query()
                ->select('id_record')
                ->where('nama_tabel', 'anggota')
                ->where('aksi', 'created')
                ->menunggu());
    }

    public function scopeMenetap(Builder $query): Builder
    {
        return $query->where(fn (Builder $q): Builder => $q->where('anggota.status_kependudukan', 'menetap')->orWhereNull('anggota.status_kependudukan'));
    }

    public function adaKepalaLain(): bool
    {
        return static::withoutGlobalScopes()
            ->where('id_keluarga', $this->id_keluarga)
            ->whereKeyNot($this->getKey())
            ->whereNull('deleted_at')
            ->where('id_hubungan', RefHubungan::KEPALA)
            ->exists();
    }

    /** Baris yang ditambahkan lalu ditolak atau dibatalkan; tidak pernah menjadi data resmi. */
    public function pengajuanGagal(): bool
    {
        if ($this->trashed() && Keluarga::tiketHanyaGagal('anggota', (int) $this->id)) {
            return true;
        }

        return (bool) Keluarga::withoutGlobalScopes()->withTrashed()->find($this->id_keluarga)?->pengajuanGagal();
    }

    public function pulihkanTanpaPeristiwa(): void
    {
        $kepala = (int) $this->id_hubungan === RefHubungan::KEPALA;
        $kolom = ['deleted_at' => null, 'updated_at' => now(), 'kepala_lock' => null];
        if ($kepala && $this->adaKepalaLain()) {
            $kolom['id_hubungan'] = RefHubungan::FAMILI_LAIN;
        } elseif ($kepala) {
            $kolom['kepala_lock'] = $this->id_keluarga;
        }
        DB::table('anggota')->where('id', $this->id)->update($kolom);
    }

    /** Melepas kepala KK yang lama tepat sebelum orang lain menggantikannya. */
    public static function lepaskanKepala(int $idKeluarga, int $kecualiId, ?int $hubunganBaru = null): void
    {
        $lain = DB::table('anggota')->where('id_keluarga', $idKeluarga)->where('id', '!=', $kecualiId);
        (clone $lain)->whereNotNull('kepala_lock')->update(['kepala_lock' => null]);
        (clone $lain)->whereNull('deleted_at')->where('id_hubungan', RefHubungan::KEPALA)
            ->update(['id_hubungan' => $hubunganBaru ?? RefHubungan::FAMILI_LAIN, 'updated_at' => now()]);
    }

    /** NIK persis. Bila orangnya pernah pindah desa, data yang masih berlaku lebih dulu. */
    public function scopeNikPersis(Builder $query, string $nik): Builder
    {
        return $query->where('anggota.nik_hash', SensitiveData::hash(SensitiveData::digits($nik)))
            ->orderByRaw("case when anggota.deleted_at is null and anggota.status_kependudukan <> 'pindah' then 0 else 1 end")
            ->orderByDesc('anggota.id');
    }

    /** Semua wilayah, termasuk arsip. */
    public static function denganNik(string $nik): Builder
    {
        return static::withoutGlobalScopes()->nikPersis($nik);
    }

    public static function findByNik(string $nik): ?self
    {
        return static::denganNik($nik)->first();
    }

    /**
     * Alasan NIK tidak bisa dipakai, atau null bila bisa. Warga yang sudah Pindah
     * melepas NIK-nya, supaya bisa didaftarkan di tempat barunya.
     *
     * @param  ?self  $sendiri  data yang sedang diubah, null untuk warga baru
     * @param  ?string  $status  status kependudukannya setelah disimpan
     * @param  ?int  $idKeluarga  KK tempat warga baru ditambahkan
     */
    public static function pesanNikBentrok(string $nik, ?self $sendiri = null, ?string $status = null, ?int $idKeluarga = null): ?string
    {
        if ($sendiri !== null && $status === 'pindah' && $sendiri->nik === $nik) {
            return null;
        }

        $lain = static::denganNik($nik)->whereKeyNot($sendiri?->id ?? 0)->get()->reject(fn (Anggota $a): bool => $a->pengajuanGagal());
        $aktif = $lain->first(fn (Anggota $a): bool => $a->status_kependudukan !== 'pindah');

        return match (true) {
            $aktif?->trashed() => 'NIK ini ada di arsip (terhapus). Pulihkan datanya, jangan dibuat ulang.',
            $aktif !== null => 'NIK sudah terdaftar pada data lain.'.($aktif->status_kependudukan === 'meninggal' ? '' : ' Bila orangnya pindah ke sini, RT asalnya perlu mengajukan Pindah dulu.'),
            $sendiri === null && $idKeluarga !== null && $lain->contains(fn (Anggota $a): bool => (int) $a->id_keluarga === $idKeluarga && ! $a->trashed()) => 'Orang ini sudah ada di keluarga ini dengan status Pindah. Ubah statusnya ke Menetap, tidak perlu ditambah lagi.',
            default => null,
        };
    }

    public function keluarga(): BelongsTo
    {
        return $this->belongsTo(Keluarga::class, 'id_keluarga');
    }

    public function agama(): BelongsTo
    {
        return $this->belongsTo(RefAgama::class, 'id_agama');
    }

    public function pendidikan(): BelongsTo
    {
        return $this->belongsTo(RefPendidikan::class, 'id_pendidikan');
    }

    public function pekerjaan(): BelongsTo
    {
        return $this->belongsTo(RefPekerjaan::class, 'id_pekerjaan');
    }

    public function hubungan(): BelongsTo
    {
        return $this->belongsTo(RefHubungan::class, 'id_hubungan');
    }
}
