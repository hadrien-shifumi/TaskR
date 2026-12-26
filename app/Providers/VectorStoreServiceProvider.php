<?php

namespace App\Providers;

use App\Knowledge\Vectors\VectorStoreManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class VectorStoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(VectorStoreManager::class);
    }

    public function boot(): void
    {
        // sqlite-vec's vec0 must be loaded on the SQLite connection before
        // its first statement: ConnectionEstablished is the only reliable
        // hook, and the DatabaseManager caches the connection afterwards so
        // the listener runs once per connection lifecycle (per test on
        // :memory:, once in production).
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $connection = $event->connection;

            if ($connection->getDriverName() !== 'sqlite') {
                return;
            }

            $path = config('knowledge.vectors.sqlite_vec.extension');

            if (! is_string($path) || $path === '' || ! is_file($path)) {
                return;
            }

            $pdo = $connection->getPdo();

            // PHP 8.4 exposes loadExtension() on Pdo\Sqlite, not on the base
            // PDO class; some builds (Debian) don't register the subclass.
            if (! method_exists($pdo, 'loadExtension')) {
                return;
            }

            try {
                $pdo->loadExtension($path);
            } catch (\Throwable) {
                // Deliberately silent: VectorStoreManager::sqliteVecAvailable()
                // probes with SELECT vec_version(), the auto driver degrades
                // to the exact PHP cosine, and an explicit sqlite-vec driver
                // fails at resolution time with a plain message.
            }
        });
    }
}
