<?php

namespace App\Support;

use App\Models\User;
use App\Models\Wilayah;

// Fase 2.2: menerjemahkan peran + wilayah pengguna menjadi daftar id wilayah
// tingkat RT yang boleh dibaca, memakai `path` (LIKE prefix) bukan rekursi.
// null = tanpa batas (superadmin), array kosong = tidak berhak atas RT mana pun.
final class WilayahAccess
{
    /** @var array<string, list<int>|null> */
    private static array $rtIdsCache = [];

    /** @var array<string, list<int>|null> */
    private static array $wilayahIdsCache = [];

    public static function flushCache(): void
    {
        self::$rtIdsCache = [];
        self::$wilayahIdsCache = [];
    }

    /**
     * @return list<int>|null
     */
    public static function allowedRtIds(?User $user): ?array
    {
        // Tanpa pengguna login (seeder, console, queue): tanpa batas.
        if ($user === null) {
            return null;
        }

        if ($user->isSuperadmin() || $user->isAdmin()) {
            return null;
        }

        if ($user->id_wilayah === null) {
            return [];
        }

        $cacheKey = $user->id.':'.($user->role?->value ?? '').':'.$user->id_wilayah;
        if (array_key_exists($cacheKey, self::$rtIdsCache)) {
            return self::$rtIdsCache[$cacheKey];
        }

        $root = Wilayah::find($user->id_wilayah);

        if ($root === null) {
            return self::$rtIdsCache[$cacheKey] = [];
        }

        if ($root->level === 'rt') {
            return self::$rtIdsCache[$cacheKey] = [$root->id];
        }

        // Semua RT di seluruh keturunan wilayah pengguna (prefix path).
        return self::$rtIdsCache[$cacheKey] = Wilayah::where('level', 'rt')
            ->where('path', 'like', $root->path.'%')
            ->pluck('id')
            ->all();
    }

    // Semua id wilayah (semua level) di dalam subtree pengguna, termasuk
    // wilayah pengguna sendiri. Dipakai untuk membatasi pilihan wilayah saat
    // membuat akun. null = tanpa batas (superadmin dan admin).
    /**
     * @return list<int>|null
     */
    public static function allowedWilayahIds(?User $user): ?array
    {
        if ($user === null || $user->isSuperadmin() || $user->isAdmin()) {
            return null;
        }

        if ($user->id_wilayah === null) {
            return [];
        }

        $cacheKey = $user->id.':'.($user->role?->value ?? '').':'.$user->id_wilayah;
        if (array_key_exists($cacheKey, self::$wilayahIdsCache)) {
            return self::$wilayahIdsCache[$cacheKey];
        }

        $root = Wilayah::find($user->id_wilayah);

        if ($root === null) {
            return self::$wilayahIdsCache[$cacheKey] = [];
        }

        return self::$wilayahIdsCache[$cacheKey] = Wilayah::where('path', 'like', $root->path.'%')
            ->pluck('id')
            ->all();
    }
}
