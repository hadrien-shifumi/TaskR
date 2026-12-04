<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Database\Factories\SavedViewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavedView extends BaseModel
{
    /** @use HasFactory<SavedViewFactory> */
    use BelongsToWorkspace, HasFactory;

    protected $fillable = ['workspace_id', 'name', 'summary', 'filters', 'sort', 'dir', 'created_by'];

    protected $casts = [
        'filters' => 'array',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
