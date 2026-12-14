<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The mentions become polymorphic: one table for every source — the
     * comments, the issue descriptions, the knowledge pages. The comment
     * rows are carried over as they stand — same id, dates and read
     * state — under their source alias, with the comment author as the
     * one who mentioned; only then does the legacy table go.
     */
    public function up(): void
    {
        if (! Schema::hasTable('mentions')) {
            Schema::create('mentions', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('workspace_id');
                $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
                // The source — a comment, an issue or a knowledge page —
                // named by its morph-map alias. No foreign key can follow
                // a polymorphic pair: SyncMentions::forget() clears the
                // rows before a source is destroyed.
                $table->string('mentionable_type', 20);
                $table->ulid('mentionable_id');
                // Who wrote the mention: null for an internal write without an actor.
                $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('user_id');
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
                $table->string('type', 10);
                $table->ulid('project_id')->nullable();
                $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
                $table->timestamp('read_at')->nullable();
                $table->timestamps();

                // One row per source and recipient, whatever the mention type.
                $table->unique(['mentionable_type', 'mentionable_id', 'user_id']);
                $table->index(['workspace_id', 'user_id', 'read_at']);
            });
        }

        if (Schema::hasTable('comment_mentions')) {
            $this->carryOverCommentMentions();

            Schema::drop('comment_mentions');
        }
    }

    /**
     * Every legacy row in one statement. The left join keeps a mention
     * whose comment would be missing — the legacy foreign key made that
     * impossible — as a row without an author rather than no row at all.
     */
    private function carryOverCommentMentions(): void
    {
        // 'comment' is the alias of the comment source in the morph map
        // registered by AppServiceProvider, frozen here on purpose.
        DB::table('mentions')->insertUsing(
            ['id', 'workspace_id', 'mentionable_type', 'mentionable_id', 'author_id', 'user_id', 'type', 'project_id', 'read_at', 'created_at', 'updated_at'],
            DB::table('comment_mentions as legacy')
                ->leftJoin('comments', 'comments.id', '=', 'legacy.comment_id')
                ->select(
                    'legacy.id',
                    'legacy.workspace_id',
                    DB::raw("'comment' as mentionable_type"),
                    'legacy.comment_id as mentionable_id',
                    'comments.author_id',
                    'legacy.user_id',
                    'legacy.type',
                    'legacy.project_id',
                    'legacy.read_at',
                    'legacy.created_at',
                    'legacy.updated_at',
                ),
        );
    }

    /**
     * The comment mentions go back to the legacy table. The issue and
     * page ones cannot: the legacy shape has no column for their source,
     * so a rollback past this migration loses them.
     */
    public function down(): void
    {
        if (! Schema::hasTable('mentions')) {
            return;
        }

        Schema::create('comment_mentions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('workspace_id');
            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->ulid('comment_id');
            $table->foreign('comment_id')->references('id')->on('comments')->cascadeOnDelete();
            $table->foreignId('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('type', 10);
            $table->ulid('project_id')->nullable();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['comment_id', 'user_id']);
            $table->index(['workspace_id', 'user_id', 'read_at']);
        });

        DB::table('comment_mentions')->insertUsing(
            ['id', 'workspace_id', 'comment_id', 'user_id', 'type', 'project_id', 'read_at', 'created_at', 'updated_at'],
            DB::table('mentions')
                ->where('mentionable_type', 'comment')
                ->select(
                    'id',
                    'workspace_id',
                    'mentionable_id as comment_id',
                    'user_id',
                    'type',
                    'project_id',
                    'read_at',
                    'created_at',
                    'updated_at',
                ),
        );

        Schema::dropIfExists('mentions');
    }
};
