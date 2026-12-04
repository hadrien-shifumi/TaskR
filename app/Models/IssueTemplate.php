<?php

namespace App\Models;

use App\Enums\Priority;
use App\Models\Concerns\BelongsToWorkspace;
use Database\Factories\IssueTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class IssueTemplate extends BaseModel
{
    /** @use HasFactory<IssueTemplateFactory> */
    use BelongsToWorkspace, HasFactory;

    protected $fillable = ['workspace_id', 'name', 'description', 'priority'];

    protected $casts = [
        'priority' => Priority::class,
    ];

    /**
     * @return BelongsToMany<Label, $this>
     */
    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class, 'issue_template_labels');
    }
}
