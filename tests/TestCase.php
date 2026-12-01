<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Pengaman keras: cegah PHPUnit menyentuh database MySQL produksi/lokal
        // apabila config:cache sempat aktif.
        if (config('database.default') !== 'sqlite') {
            throw new \RuntimeException(
                'PHPUnit dihentikan demi keamanan: database.default = "'.config('database.default').'". Jalankan `php artisan config:clear` sebelum menjalankan test.'
            );
        }
    }
}
