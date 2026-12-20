<?php

namespace Database\Factories;

use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeExport>
 */
class KnowledgeExportFactory extends Factory
{
    /**
     * A pending request: the ordered snapshot of the pages to render is
     * empty until the requesting action fills it, and every rendering
     * artifact (metrics, count, size, path) is still null.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'project_id' => Project::factory(),
            'requested_by' => User::factory(),
            'status' => KnowledgeExportStatus::Pending,
            'error' => null,
            'page_ids' => [],
            'sections_total' => 0,
            'sections_done' => 0,
            'sections' => null,
            'page_count' => null,
            'file_size' => null,
            'file_path' => null,
        ];
    }

    /**
     * The merged PDF was stored on the private disk: the path and size are
     * set, the progress counters match the snapshot that was rendered. The
     * path is the one the merge job writes — under the export's own
     * workspace, named after the export —, known once the row exists: set
     * right after creation (a `make()` carries no path).
     */
    public function ready(): static
    {
        return $this
            ->state(fn (array $attributes) => [
                'status' => KnowledgeExportStatus::Ready,
                'sections_done' => $attributes['sections_total'],
                'page_count' => count($attributes['page_ids']),
                'file_size' => fake()->numberBetween(2048, 5_000_000),
            ])
            ->afterCreating(function (KnowledgeExport $export): void {
                $export->file_path = 'knowledge-exports/'.$export->workspace_id.'/'.$export->id.'.pdf';
                $export->save();
            });
    }

    /**
     * The rendering crashed: the last error message is kept for the UI.
     */
    public function failed(?string $error = null): static
    {
        return $this->state(fn () => [
            'status' => KnowledgeExportStatus::Failed,
            'error' => $error ?? 'Section rendering failed.',
        ]);
    }
}
