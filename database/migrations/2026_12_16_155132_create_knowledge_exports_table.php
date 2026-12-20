<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One asynchronous PDF export request of a project's knowledge base.
        // The row snapshots the ordered pages to render at request time
        // (`page_ids`): the queued jobs consume that frozen list, never the
        // current state of the project. `requested_by` stays nullable — the
        // export outlives the deletion of the requester's account, like the
        // audit journal. The scheduled purge deletes rows physically: no
        // SoftDeletes.
        Schema::create('knowledge_exports', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();

            // users.id is a bigint (auto-increment), not a ULID — every other
            // table references it with foreignId().
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('status', 32)->default('pending');
            // Last failure message, kept for the requester; null while the
            // export renders or succeeded.
            $table->text('error')->nullable();

            // Ordered snapshot of the knowledge page ids at request time.
            $table->json('page_ids');

            // Progress: sections planned vs rendered (per-page PDFs).
            $table->unsignedInteger('sections_total')->default(0);
            $table->unsignedInteger('sections_done')->default(0);
            // Per-section metrics accumulated by the rendering jobs and
            // consumed by the merge:
            // [{ index, pageId, pageCount, anchors: { pageId: anchor } }].
            $table->json('sections')->nullable();

            // Set once the merged PDF is stored on the private disk.
            $table->unsignedInteger('page_count')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('file_path')->nullable();

            $table->timestamps();

            // Project exports list, most recent first.
            $table->index(['workspace_id', 'project_id', 'created_at']);
            // Dedup lookup for the "one active export per project" check.
            $table->index(['project_id', 'status']);
            // Scheduled purge by status and age.
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_exports');
    }
};
