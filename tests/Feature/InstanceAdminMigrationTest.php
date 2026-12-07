<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Existing instances gain the instance administrator role at deployment:
 * the oldest account is promoted, the others stay ordinary accounts, and
 * an instance without accounts stays untouched. From then on, only the
 * taskr:admin command (or the first account of a fresh instance) hands
 * the role over.
 */
class InstanceAdminMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_FILE = '2026_12_07_090000_add_is_instance_admin_to_users_table.php';

    /**
     * Pre-deployment shape: the accounts table carries no administrator
     * column yet.
     */
    private function dropAdministratorColumn(): void
    {
        Schema::table('users', function ($table): void {
            $table->dropColumn('is_instance_admin');
        });
    }

    private function runMigration(): object
    {
        $migration = include database_path('migrations/'.self::MIGRATION_FILE);

        $migration->up();

        return $migration;
    }

    /**
     * @return list<int>
     */
    private function instanceAdministratorIds(): array
    {
        return DB::table('users')
            ->where('is_instance_admin', true)
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    public function test_the_migration_promotes_the_oldest_account_only(): void
    {
        $this->dropAdministratorColumn();

        $oldest = User::factory()->create(['created_at' => now()->subDays(10)]);
        User::factory()->create(['created_at' => now()->subDays(5)]);
        User::factory()->create(['created_at' => now()->subDay()]);

        $this->runMigration();

        $this->assertTrue(Schema::hasColumn('users', 'is_instance_admin'));
        $this->assertSame([$oldest->id], $this->instanceAdministratorIds());
    }

    public function test_the_migration_breaks_a_creation_date_tie_by_the_lowest_id(): void
    {
        $this->dropAdministratorColumn();

        $createdAt = now()->subDays(3);
        $first = User::factory()->create(['created_at' => $createdAt]);
        User::factory()->create(['created_at' => $createdAt]);
        User::factory()->create(['created_at' => $createdAt]);

        $this->runMigration();

        $this->assertSame([$first->id], $this->instanceAdministratorIds());
    }

    public function test_the_migration_promotes_nothing_on_an_instance_without_accounts(): void
    {
        $this->dropAdministratorColumn();

        $this->runMigration();

        $this->assertTrue(Schema::hasColumn('users', 'is_instance_admin'));
        $this->assertSame([], $this->instanceAdministratorIds());
    }

    public function test_new_accounts_default_to_ordinary_accounts(): void
    {
        $this->dropAdministratorColumn();
        User::factory()->create();
        $this->runMigration();

        $newcomer = User::factory()->create();

        $this->assertFalse((bool) DB::table('users')->where('id', $newcomer->id)->value('is_instance_admin'));
    }

    public function test_the_rollback_drops_the_column(): void
    {
        $migration = include database_path('migrations/'.self::MIGRATION_FILE);

        $migration->down();

        $this->assertFalse(Schema::hasColumn('users', 'is_instance_admin'));
    }
}
