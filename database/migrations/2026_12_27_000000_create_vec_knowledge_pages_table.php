<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return false;
        }

        try {
            DB::selectOne('SELECT vec_version()');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function up(): void
    {
        if (! $this->shouldRun()) {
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
        if (! $this->tableExists($table)) {
            return;
        }

        try {
            DB::selectOne('SELECT vec_version()');
        } catch (\Throwable) {
            throw new \RuntimeException(
                "The vec0 extension is required to roll back {$table}. ".
                'Restore SQLITE_VEC_EXTENSION and retry the rollback.'
            );
        }

        DB::statement('DROP TABLE IF EXISTS '.$table);
    }

    private function tableExists(string $table): bool
    {
        return DB::selectOne(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$table],
        ) !== null;
    }
};
