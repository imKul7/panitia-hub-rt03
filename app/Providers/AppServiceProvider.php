<?php

namespace App\Providers;

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // PANITIA HUB uses Indonesian labels for every role and form.
        // Laravel's validator must use the same language, not its default English.
        $this->app->setLocale('id');

        // Prevent background queue workers from mutating DB/files while a
        // restore is running or while an interrupted restore awaits recovery.
        Queue::before(function (JobProcessing $event): void {
            if ($this->app->isDownForMaintenance()
                || Cache::get('rt03:restore_in_progress') === true
                || \App\Support\BackupRestoreService::hasUnresolvedRecovery()) {
                throw new \RuntimeException('Worker diblokir sementara: sistem sedang dalam maintenance atau pemulihan data.');
            }
        });

        // Fail closed *before* RefreshDatabase can touch a real/local database.
        // phpunit.xml is configured to use sqlite :memory:, but a stale
        // config cache or local override must never silently bypass isolation.
        if ($this->app->environment('testing')) {
            $connection = config('database.default');
            $isIsolatedSqlite = $connection === 'sqlite'
                && config('database.connections.sqlite.database') === ':memory:'
                && !filled(config('database.connections.sqlite.url'));

            $mysqlHost = (string) config('database.connections.mysql.host');
            $mysqlDb = (string) config('database.connections.mysql.database');
            $isIsolatedMysql = $connection === 'mysql'
                && env('RT03_ALLOW_MYSQL_TESTING') === '1'
                && in_array($mysqlHost, ['127.0.0.1', 'localhost'], true)
                && str_ends_with($mysqlDb, '_test')
                && !filled(config('database.connections.mysql.url'));

            if (!$isIsolatedSqlite && !$isIsolatedMysql) {
                throw new \RuntimeException(
                    'Pengujian diblokir demi keamanan: database testing harus SQLite :memory: (DB_URL kosong) atau MySQL *_test lokal yang diizinkan secara eksplisit.'
                );
            }
        }
    }
}
