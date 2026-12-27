<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Warga yang sudah Pindah boleh didaftarkan lagi di desa barunya dengan NIK dan
// No KK yang sama. nik_lock dihitung sendiri oleh database: berisi nik_hash
// selama warganya belum Pindah, jadi NIK warga yang masih aktif tetap tidak bisa
// ganda. No KK yang sama tetap ditolak di RT yang sama; di RT lain diperiksa
// aplikasi (Keluarga::pesanNoKkBentrok). rtrim diperlukan MariaDB untuk kolom char.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('anggota', function (Blueprint $table) {
            $table->dropUnique(['nik_hash']);
            $table->index('nik_hash');
            $table->char('nik_lock', 64)->nullable()->virtualAs("case when status_kependudukan = 'pindah' then null else rtrim(nik_hash) end");
        });
        Schema::table('anggota', fn (Blueprint $table) => $table->unique('nik_lock'));

        Schema::table('keluarga', function (Blueprint $table) {
            $table->dropUnique(['no_kk_hash']);
            $table->unique(['no_kk_hash', 'id_wilayah']);
        });
    }

    // Hanya bisa dibatalkan selama belum ada nomor yang tercatat di dua desa.
    public function down(): void
    {
        Schema::table('keluarga', function (Blueprint $table) {
            $table->unique('no_kk_hash');
            $table->dropUnique(['no_kk_hash', 'id_wilayah']);
        });

        Schema::table('anggota', fn (Blueprint $table) => $table->dropUnique(['nik_lock']));
        Schema::table('anggota', function (Blueprint $table) {
            $table->dropColumn('nik_lock');
            $table->dropIndex(['nik_hash']);
            $table->unique('nik_hash');
        });
    }
};
