<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class SqliteVectorMode
{
    public static function enabled(): bool
    {
        $connection = DB::getDefaultConnection();
        $driver = config("database.connections.{$connection}.driver");
        $extensionPath = config('sqlite-vector.extension_path');

        return $driver === 'sqlite' && is_string($extensionPath) && $extensionPath !== '';
    }
}
