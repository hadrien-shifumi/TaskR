<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Children created before the inheritance rule join the milestone of
     * their parent, level by level, when they carry none and share its
     * project. Archived children are left untouched.
     */
    public function up(): void
    {
        do {
            $orphans = DB::table('issues as child')
                ->join('issues as parent', 'parent.id', '=', 'child.parent_id')
                ->whereNull('child.milestone_id')
                ->whereNull('child.archived_at')
                ->whereNotNull('parent.milestone_id')
                ->whereColumn('parent.project_id', 'child.project_id')
                ->select('child.id', 'parent.milestone_id')
                ->get();

            foreach ($orphans as $orphan) {
                DB::table('issues')->where('id', $orphan->id)->update(['milestone_id' => $orphan->milestone_id]);
            }
        } while ($orphans->isNotEmpty());
    }

    public function down(): void
    {
        //
    }
};
