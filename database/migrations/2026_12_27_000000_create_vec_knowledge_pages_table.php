<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The sqlite-vec secondary index of knowledge_pages.embedding. No-op
     * on PostgreSQL (pgvector lives in the embedding column itself) and on
     * SQLite without the vec0 extension (the PHP cosine driver covers it).
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        // Guaranteed loaded before migrations run by the
        // VectorStoreServiceProvider listener; still probe: a build whose
        // PDO cannot load extensions is expected and supported.
        try {
            DB::selectOne('SELECT vec_version()');
        } catch (\Throwable) {
            return;
        }

        $dimensions = (int) config('knowledge.embeddings.dimensions', 1024);
        $table = (string) config('knowledge.vectors.sqlite_vec.table', 'vec_knowledge_pages');

        DB::statement(
            'CREATE VIRTUAL TABLE IF NOT EXISTS '.$table.' USING vec0(
                page_id text primary key,
                workspace_id text partition key,
                embedding float['.$dimensions.'] distance_metric=cosine
            )'
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        $table = (string) config('knowledge.vectors.sqlite_vec.table', 'vec_knowledge_pages');

        try {
            DB::selectOne('SELECT vec_version()');
        } catch (\Throwable) {
            return;
        }

        DB::statement('DROP TABLE IF EXISTS '.$table);
    }
};
