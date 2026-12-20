<?php

namespace App\Models;

use App\Enums\KnowledgeExportStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Database\Factories\KnowledgeExportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A knowledge base PDF export request for a project.
 *
 * The row snapshots the ordered list of pages to render at request time
 * (`page_ids`): the queued jobs consume that frozen list, never the current
 * state of the project. `sections` accumulates the per-section metrics
 * written by the rendering jobs and consumed by the merge. On success the
 * row carries the relative path of the stored PDF on the private disk; on
 * failure, the last error message. The scheduled purge deletes rows
 * physically — no SoftDeletes.
 *
 * @property KnowledgeExportStatus $status
 */
class KnowledgeExport extends BaseModel
{
    /** @use HasFactory<KnowledgeExportFactory> */
    use BelongsToWorkspace, HasFactory;

    protected $fillable = [
        'workspace_id',
        'project_id',
        'requested_by',
        'status',
        'error',
        'page_ids',
        'sections_total',
        'sections_done',
        'sections',
        'page_count',
        'file_size',
        'file_path',
    ];

    protected $casts = [
        'status' => KnowledgeExportStatus::class,
        'page_ids' => 'array',
        'sections' => 'array',
    ];

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The user who requested the export. Nullable reference: the export
     * survives the deletion of the account, like the audit journal.
     *
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
