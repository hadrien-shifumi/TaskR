<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The instance administrator sits above the workspaces: on a private
     * instance, only they may create workspaces. Existing instances get
     * their first one here — the oldest account (lowest id on a tie), the
     * one who set the instance up. Every other account stays ordinary.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_instance_admin')->default(false)->after('current_workspace_id');
        });

        $oldest = DB::table('users')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($oldest === null) {
            return;
        }

        DB::table('users')
            ->where('id', $oldest->id)
            ->update(['is_instance_admin' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_instance_admin');
        });
    }
};
