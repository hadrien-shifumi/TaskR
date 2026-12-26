<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Knowledge base embeddings (instance-wide default)
    |--------------------------------------------------------------------------
    | Any OpenAI-compatible embeddings endpoint works: point base_url at the
    | provider root (e.g. https://api.openai.com/v1), pick a model and set
    | the API key. The vector dimension must match what the chosen model
    | returns — set KNOWLEDGE_EMBEDDINGS_DIMENSIONS BEFORE running
    | `php artisan migrate`: production runs on PostgreSQL and sizes the
    | pgvector column (vector(N) + ivfflat cosine index) from it. Changing
    | the model or dimensions on an existing instance requires the resize
    | procedure documented in the README plus `php artisan knowledge:reembed`.
    |
    | This is the fallback for every workspace without its own provider:
    | workspace owners configure theirs from Settings → Semantic search
    | (workspace_embedding_settings, one row per workspace), under the same
    | fixed instance dimension.
    |
    */

    'embeddings' => [
        'base_url' => env('KNOWLEDGE_EMBEDDINGS_BASE_URL'),
        'api_key' => env('KNOWLEDGE_EMBEDDINGS_API_KEY'),
        'model' => env('KNOWLEDGE_EMBEDDINGS_MODEL'),
        'dimensions' => (int) env('KNOWLEDGE_EMBEDDINGS_DIMENSIONS', 1024),
    ],

    /*
    |--------------------------------------------------------------------------
    | Vector search backend
    |--------------------------------------------------------------------------
    | KNOWLEDGE_VECTOR_DRIVER picks the VectorStore implementation:
    |
    | - auto (default): pgvector on PostgreSQL; on SQLite, sqlite-vec when
    |   the extension, table, columns and dimension are usable, exact PHP
    |   cosine otherwise with the cause written to the log.
    | - pgvector: requires DB_CONNECTION=pgsql.
    | - sqlite-vec: requires DB_CONNECTION=sqlite, PHP >= 8.4 with
    |   Pdo\Sqlite::loadExtension(), and a compatible vec0 table. Fails at
    |   resolution with an actionable message when configuration is invalid.
    | - php: exact cosine in PHP over the JSON column, works everywhere,
    |   including PHP 8.3 when sqlite-vec cannot load.
    |
    | On SQLite, knowledge_pages.embedding stays the source of truth: the
    | vec0 table below is a secondary index maintained by the store, so a
    | missing extension degrades to the PHP driver without re-embedding.
    | `knowledge:rebuild-vector-index` rebuilds that index from the JSON
    | without calling the provider; `knowledge:reembed` recomputes the
    | vectors themselves through the provider.
    |
    | The oversample factors bound the vec0 KNN, which ignores the project
    | perimeter: search() pulls limit x oversample candidates (capped),
    | re-applies the scoped Eloquent filters, then truncates to the limit.
    | When a full window leaves fewer survivors than the limit, out-of-scope
    | pages may have crowded visible ones out: search() then falls back to
    | the exact PHP cosine over the same perimeter (logged) so no visible
    | page is lost silently. That fallback scans the perimeter in PHP — the
    | price of guaranteed recall, paid only on crowded windows.
    |
    */

    'vectors' => [
        'driver' => env('KNOWLEDGE_VECTOR_DRIVER', 'auto'),

        'sqlite_vec' => [
            'extension' => env('SQLITE_VEC_EXTENSION', '/app/bin/vec0.so'),
            'table' => 'vec_knowledge_pages',
            'oversample' => 25,
            'oversample_cap' => 500,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Knowledge base PDF exports (scheduled purge)
    |--------------------------------------------------------------------------
    | The daily `knowledge:prune-exports` command sweeps what the finished
    | exports leave behind: a merged PDF stays downloadable for
    | `retention_days`, a failed request keeps its trace for
    | `failed_retention_hours` — both counted from the moment the export
    | was requested. Active exports stuck for more than 24 hours are failed
    | first, and orphan chunks follow the same 24-hour window (a fixed
    | constant of the command).
    |
    */

    'export' => [
        'retention_days' => (int) env('KNOWLEDGE_EXPORT_RETENTION_DAYS', 7),
        'failed_retention_hours' => (int) env('KNOWLEDGE_EXPORT_FAILED_RETENTION_HOURS', 48),
    ],

];
