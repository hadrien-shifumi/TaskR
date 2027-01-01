<?php

return [

    /*
    |--------------------------------------------------------------------------
    | sqlite-vector engine (knowledge base semantic search on SQLite)
    |--------------------------------------------------------------------------
    |
    | How a SQLite connection gets the vector engine that ranks the knowledge
    | pages' embeddings. The package (hadrien-shifumi/sqlite-vector) ships
    | only `extension_path`; this file is the whole `sqlite-vector`
    | configuration, the package's own being merged under it.
    |
    | `extension_path` — the downloaded-binary mode, for a development
    | machine or a CLI, where the per-connection load works: the release's
    | vector.so, loaded by the connector on each new connection. FrankenPHP's
    | worker threads refuse that load, so the Docker image leaves it empty;
    | SQLITE_VECTOR_BINARY keeps it available outside the image.
    |
    | `preloaded` — the image's mode. Its sqlite_vector_auto PHP module
    | registers the engine on every SQLite connection of the process at
    | startup, FrankenPHP's workers and the CLI alike, so nothing is loaded
    | per connection. The image sets SQLITE_VECTOR_PRELOADED=1, read here
    | each time the configuration is cached — at every container boot. The
    | flag counts only when the module really is loaded: set without it, the
    | mode stays off and the search falls back to PHP, exactly as the
    | image's preflight announces it.
    |
    */

    'extension_path' => env('SQLITE_VECTOR_BINARY'),

    'preloaded' => (bool) env('SQLITE_VECTOR_PRELOADED', false) && extension_loaded('sqlite_vector_auto'),

];
