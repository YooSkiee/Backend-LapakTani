<?php

namespace App\Providers;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Otomatis jalankan migration di server online jika kolom courier_id belum ada
        try {
            if (Schema::hasTable('orders') && !Schema::hasColumn('orders', 'courier_id')) {
                Artisan::call('migrate', ['--force' => true]);
            }
        } catch (\Throwable $e) {
            // Abaikan jika saat build/CLI belum terkoneksi DB
        }
    }
}