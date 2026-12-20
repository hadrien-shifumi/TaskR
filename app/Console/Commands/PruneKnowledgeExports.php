<?php

namespace App\Console\Commands;

use App\Actions\Knowledge\DeleteKnowledgeExport;
use App\Enums\KnowledgeExportStatus;
use App\Models\KnowledgeExport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

#[Signature('knowledge:prune-exports
            {--dry-run : Show what would be purged without deleting}')]
#[Description('Purge old knowledge exports: exports stuck in an active state are failed, ready and failed exports past their retention are deleted with their file, orphan chunks are cleaned.')]
class PruneKnowledgeExports extends Command
{
    /**
     * Exports actifs figés et chunks orphelins : 24 heures. Aucune
     * variable d'environnement : l'issue n'en prévoit que deux.
     */
    public const STALE_HOURS = 24;

    public function handle(DeleteKnowledgeExport $delete): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $stale = $this->failStaleExports($dryRun);
        $ready = $this->purgeByStatus($dryRun, KnowledgeExportStatus::Ready, Carbon::now()->subDays($this->retentionDays()), $delete);
        $failed = $this->purgeByStatus($dryRun, KnowledgeExportStatus::Failed, Carbon::now()->subHours($this->failedRetentionHours()), $delete);
        $orphans = $this->cleanOrphanChunks($dryRun);

        $this->info("Pruned knowledge exports: {$stale} stale active export(s) marked failed, {$ready} ready purged, {$failed} failed purged, {$orphans} orphan chunk folder(s) removed.");

        return self::SUCCESS;
    }

    private function retentionDays(): int
    {
        return (int) config('knowledge.export.retention_days', 7);
    }

    private function failedRetentionHours(): int
    {
        return (int) config('knowledge.export.failed_retention_hours', 48);
    }

    /**
     * The active exports nobody has progressed for a day are dead: the
     * machine restarted between the commit and the dispatch, or the jobs
     * were lost. The project stays blocked until the row leaves the active
     * state — the update flips it only from that state, like the jobs do,
     * and the scratch chunks go away. These rows then follow the normal
     * failed-retention cycle.
     */
    private function failStaleExports(bool $dryRun): int
    {
        $stale = KnowledgeExport::withoutWorkspaceScope()
            ->whereIn('status', [KnowledgeExportStatus::Pending->value, KnowledgeExportStatus::Rendering->value])
            ->where('created_at', '<=', Carbon::now()->subHours(self::STALE_HOURS))
            ->get();

        $stale->each(function (KnowledgeExport $export) use ($dryRun): void {
            if ($dryRun) {
                $this->line("  - [DRY RUN] {$export->id} stuck in {$export->status->value} since {$export->created_at?->toDateTimeString()} would be marked failed.");

                return;
            }

            KnowledgeExport::withoutWorkspaceScope()
                ->whereKey($export->getKey())
                ->whereIn('status', [KnowledgeExportStatus::Pending->value, KnowledgeExportStatus::Rendering->value])
                ->update([
                    'status' => KnowledgeExportStatus::Failed->value,
                    'error' => 'Export interrompu : aucune progression depuis plus de 24 heures.',
                ]);

            Storage::disk('tmp')->deleteDirectory('knowledge-exports/'.$export->getKey());
        });

        return $stale->count();
    }

    /**
     * The settled exports past their retention, ready or failed, each
     * deleted through the same routine as the user-facing delete: the
     * stored file, the scratch chunks and the record go away together.
     */
    private function purgeByStatus(bool $dryRun, KnowledgeExportStatus $status, Carbon $cutoff, DeleteKnowledgeExport $delete): int
    {
        $query = KnowledgeExport::withoutWorkspaceScope()
            ->where('status', $status->value)
            ->where('created_at', '<=', $cutoff);

        if ($dryRun) {
            $count = $query->count();
            $query->cursor()->each(fn (KnowledgeExport $export) => $this->line("  - [DRY RUN] {$export->id} {$status->value} since {$export->created_at?->toDateTimeString()} would be purged."));

            return $count;
        }

        $purged = 0;
        $query->cursor()->each(function (KnowledgeExport $export) use ($delete, &$purged): void {
            $delete->handle($export);
            $purged++;
        });

        return $purged;
    }

    /**
     * The scratch folders on the tmp disk no record claims anymore: an
     * interrupted job left its chunks behind. Only a folder whose newest
     * file is older than the stale window goes away — the chunks of a
     * running export are younger than that, and a folder in use belongs
     * to a record.
     */
    private function cleanOrphanChunks(bool $dryRun): int
    {
        $disk = Storage::disk('tmp');
        $cutoff = Carbon::now()->subHours(self::STALE_HOURS)->getTimestamp();
        $removed = 0;

        foreach ($disk->directories('knowledge-exports') as $directory) {
            $id = basename($directory);

            if (KnowledgeExport::withoutWorkspaceScope()->whereKey($id)->exists()) {
                continue;
            }

            $latest = 0;
            foreach ($disk->listContents($directory, true) as $attributes) {
                if ($attributes->isFile()) {
                    $latest = max($latest, $attributes->lastModified());
                }
            }

            if ($latest > $cutoff) {
                continue;
            }

            if ($dryRun) {
                $this->line("  - [DRY RUN] orphan chunks {$directory} would be removed.");

                continue;
            }

            $disk->deleteDirectory($directory);
            $removed++;
        }

        return $removed;
    }
}
