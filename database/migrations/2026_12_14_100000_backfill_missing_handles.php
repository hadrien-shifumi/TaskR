<?php

use App\Models\Project;
use App\Models\User;
use App\Support\HandleGenerator;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Data repair for rows created while the generating model events were
     * bypassed — Project::create(...) calls in the demo seeder run under
     * WithoutModelEvents, so their handle shipped null. Every project or
     * account still missing a usable handle gets exactly the handle a
     * fresh create would derive from its name; valid handles are left
     * untouched. Re-runnable: a repaired table is a no-op.
     */
    public function up(): void
    {
        // Backfill in PHP: handles are unique per workspace, so the
        // collision suffixes resolve within each workspace's rows.
        Project::withoutWorkspaceScope()
            ->orderBy('id')
            ->get()
            ->each(function (Project $project): void {
                if (self::isUsable($project->handle)) {
                    return;
                }

                $project->handle = HandleGenerator::forProject($project->name, (string) $project->workspace_id);
                $project->save();
            });

        User::query()
            ->orderBy('id')
            ->get()
            ->each(function (User $user): void {
                if (self::isUsable($user->handle)) {
                    return;
                }

                $user->handle = HandleGenerator::forUser($user->name);
                $user->save();
            });
    }

    /**
     * Nothing to roll back: the backfill only fills missing values, the
     * previous state is not reconstructible.
     */
    public function down(): void {}

    /**
     * A null, empty or whitespace-only handle is unusable: the client
     * autocomplete crashes matching against it, so it counts as missing.
     */
    private static function isUsable(?string $handle): bool
    {
        return $handle !== null && trim($handle) !== '';
    }
};
