<?php

namespace App\Console\Commands;

use App\Knowledge\Vectors\Vec0Rebuilder;
use App\Knowledge\Vectors\Vec0RebuildException;
use App\Knowledge\Vectors\Vec0RebuildResult;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('knowledge:rebuild-vector-index
    {--workspace= : ULID of a single workspace to rebuild (defaults to every workspace)}
    {--alter-dimensions : Accept a dimension change: swap the vec0 table at the configured dimension and purge incompatible JSON embeddings (global, cannot be combined with --workspace)}')]
#[Description('Rebuild the vec0 vector index from the stored JSON embeddings, without calling the embeddings provider. Unlike knowledge:reembed — which recomputes vectors through the provider — this command only copies existing vectors into the secondary index.')]
class RebuildVectorIndex extends Command
{
    public function handle(Vec0Rebuilder $rebuilder): int
    {
        $workspaceId = $this->option('workspace');
        $alterDimensions = (bool) $this->option('alter-dimensions');

        if ($alterDimensions && $workspaceId !== null) {
            $this->error('--alter-dimensions swaps the whole index and cannot be combined with --workspace.');

            return self::FAILURE;
        }

        try {
            $result = $rebuilder->rebuild(
                $workspaceId === null ? null : (string) $workspaceId,
                $alterDimensions,
            );
        } catch (Vec0RebuildException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->render($result);

        return self::SUCCESS;
    }

    private function render(Vec0RebuildResult $result): void
    {
        if ($result->dimensionsChanged) {
            $this->info(sprintf(
                'Vector index swapped to dimension %d (was %d).',
                $result->dimensions,
                $result->previousDimensions,
            ));

            if ($result->purgedIncompatibleJson > 0) {
                $this->warn(sprintf(
                    '%d page(s) held embeddings at the old dimension: their JSON embedding was purged. Run php artisan knowledge:reembed to recompute them through the provider.',
                    $result->purgedIncompatibleJson,
                ));
            }
        } elseif ($result->tableCreated) {
            $this->info("Vector index created at dimension {$result->dimensions}.");
        } else {
            $this->info("Vector index rebuilt at dimension {$result->dimensions}.");
        }

        $this->line("Backfilled: {$result->backfilled} page(s). Purged: {$result->purgedOrphans} orphan(s). Rejected: {$result->rejected} page(s).");

        if ($result->rejected > 0) {
            $this->warn('Rejected pages were left out of the index; see the log for the per-page reasons.');
        }
    }
}
