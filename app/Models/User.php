<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'identitas',
        'name',
        'username',
        'email',
        'password',
        'role',
        'id_wilayah',
        'is_active',
        'created_by',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['identitas',
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'panduan_selesai_at' => 'datetime',
            'password' => 'hashed',
            'identitas' => 'encrypted:array',
            'role' => Role::class,
            'is_active' => 'boolean',
        ];
    }

    public function wilayah(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'id_wilayah');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function bawahan(): HasMany
    {
        return $this->hasMany(User::class, 'created_by');
    }

    public function setRoleAttribute(mixed $value): void
    {
        if (in_array($value, ['desa', 'kepala_desa'], true)) {
            $value = Role::AdminDesa;
        } elseif ($value === 'rw') {
            $value = Role::AdminRw;
        } elseif ($value === 'rt') {
            $value = Role::AdminRt;
        } elseif (is_string($value)) {
            $value = Role::tryFrom($value) ?? $value;
        }

        $this->attributes['role'] = $value instanceof Role ? $value->value : $value;
    }

    public function isSuperadmin(): bool
    {
        return $this->role === Role::Superadmin;
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    public function isAdminDesa(): bool
    {
        return $this->role === Role::AdminDesa;
    }

    public function isDesa(): bool
    {
        return $this->isAdminDesa();
    }

    public function isAdminRw(): bool
    {
        return $this->role === Role::AdminRw;
    }

    public function isRw(): bool
    {
        return $this->isAdminRw();
    }

    public function isAdminRt(): bool
    {
        return $this->role === Role::AdminRt;
    }

    public function isRt(): bool
    {
        return $this->isAdminRt();
    }

    private ?Wilayah $desaWilayahMemo = null;

    private ?int $desaWilayahMemoForId = null;

    public function desaWilayah(): ?Wilayah
    {
        if (! $this->id_wilayah) {
            return null;
        }

        if ($this->desaWilayahMemoForId === (int) $this->id_wilayah) {
            return $this->desaWilayahMemo;
        }

        $w = $this->relationLoaded('wilayah') ? $this->wilayah : Wilayah::find($this->id_wilayah);
        $this->desaWilayahMemoForId = (int) $this->id_wilayah;
        $this->desaWilayahMemo = $w?->desaInduk();

        return $this->desaWilayahMemo;
    }

    public function bolehLihatDataPenuh(): bool
    {
        return match ($this->role) {
            Role::Superadmin, Role::Admin, Role::AdminDesa, Role::AdminRt => true,
            Role::AdminRw => (bool) ($this->desaWilayah()?->pengaturanDesa('rw_lihat_penuh') ?: config('sensitif.rw_lihat_penuh', false)),
            default => false,
        };
    }

    // Level wilayah yang wajib dimiliki peran ini.
    public function levelWilayahWajib(): ?string
    {
        return $this->role?->levelWilayah();
    }

    // Benar bila peran ini boleh membuat akun peran lain (admin_rt tidak).
    public function bolehMembuatAkun(): bool
    {
        return $this->role->bolehMembuat() !== [];
    }

    // Semua akun dibuat superadmin/admin, tanpa registrasi mandiri (§3).
    // Akun nonaktif atau akun dengan wilayah penugasan yang sedang down tidak boleh masuk panel.
    public function canAccessPanel(Panel $panel): bool
    {
        if ($this->is_active !== true) {
            return false;
        }

        if ($this->id_wilayah !== null && ! $this->wilayah?->aktifEfektif()) {
            return false;
        }

        return true;
    }
}
