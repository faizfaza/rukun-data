<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Id mengikuti urutan DatabaseSeeder. Id 1 (kepala keluarga) dipakai aturan
// satu-kepala di model Anggota; sisanya dipakai App\Support\AturanKeluarga.
class RefHubungan extends Model
{
    public const KEPALA = 1;

    public const ISTRI = 2;

    public const ANAK = 3;

    public const MENANTU = 4;

    public const ORANG_TUA = 6;

    public const FAMILI_LAIN = 7;

    protected $table = 'ref_hubungan';

    public $timestamps = false;

    protected $fillable = ['nama'];
}
