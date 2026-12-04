<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Database\Factories\LabelFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Label extends BaseModel
{
    /** @use HasFactory<LabelFactory> */
    use BelongsToWorkspace, HasFactory;

    protected $fillable = ['workspace_id', 'name', 'color'];

    /**
     * @return BelongsToMany<Issue, $this>
     */
    public function issues(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_labels');
    }
}
