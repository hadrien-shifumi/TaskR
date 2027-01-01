<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class SqliteVectorMode
{
    /**
     * Whether the knowledge base stores and ranks embeddings through the
     * sqlite-vector engine: preloaded by the image's PHP module, or loaded
     * from a downloaded binary. PostgreSQL ranks through pgvector instead.
     */
    public static function enabled(): bool
    {
        $connection = DB::getDefaultConnection();
        $driver = config("database.connections.{$connection}.driver");

        return $driver === 'sqlite' && (self::preloaded() || self::downloaded());
    }

    /**
     * The image's mode: its sqlite_vector_auto module registered the engine
     * on every SQLite connection of the process at startup, so nothing is
     * loaded per connection — which is exactly what FrankenPHP's worker
     * threads refuse.
     */
    public static function preloaded(): bool
    {
        return config('sqlite-vector.preloaded') === true;
    }

    /**
     * The downloaded-binary mode (development, CLI): the connector loads the
     * engine on each new connection.
     */
    public static function downloaded(): bool
    {
        return self::extensionPath() !== null;
    }

    /**
     * The binary the connector loads on each new connection, when one is
     * configured.
     */
    public static function extensionPath(): ?string
    {
        $extensionPath = config('sqlite-vector.extension_path');

        return is_string($extensionPath) && $extensionPath !== '' ? $extensionPath : null;
    }
}
