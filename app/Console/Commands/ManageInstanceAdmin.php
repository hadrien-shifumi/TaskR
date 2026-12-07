<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

#[Signature('taskr:admin
            {user : E-mail address (or numeric id) of the account}
            {--revoke : Remove the instance administrator role instead of granting it}')]
#[Description('Grant or revoke the instance administrator role — the account level above workspaces, the only one allowed to create workspaces on a private instance. The last administrator can never be revoked.')]
class ManageInstanceAdmin extends Command
{
    public function handle(): int
    {
        $identifier = trim((string) $this->argument('user'));

        $user = $this->resolveAccount($identifier);

        if ($user === null) {
            $this->components->error("No account matches [{$identifier}].");

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            return $this->revoke($user);
        }

        return $this->grant($user);
    }

    private function grant(User $user): int
    {
        if ($user->isInstanceAdmin()) {
            $this->components->info("{$user->email} is already an instance administrator.");

            return self::SUCCESS;
        }

        $user->forceFill(['is_instance_admin' => true])->save();

        $this->components->info("{$user->name} ({$user->email}) is now an instance administrator.");

        return self::SUCCESS;
    }

    /**
     * Serialized on the administrators' rows: two concurrent revocations
     * must not each believe another administrator remains.
     */
    private function revoke(User $user): int
    {
        return DB::transaction(function () use ($user): int {
            /** @var User $account */
            $account = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if (! $account->isInstanceAdmin()) {
                $this->components->error("{$account->email} is not an instance administrator.");

                return self::FAILURE;
            }

            $remaining = User::query()
                ->where('is_instance_admin', true)
                ->lockForUpdate()
                ->count();

            if ($remaining <= 1) {
                $this->components->error('Cannot revoke the last instance administrator: grant the role to another account first.');

                return self::FAILURE;
            }

            $account->forceFill(['is_instance_admin' => false])->save();

            $this->components->info("{$account->name} ({$account->email}) is no longer an instance administrator.");

            return self::SUCCESS;
        });
    }

    /**
     * The account designated by a numeric id, or by its address (whatever
     * the case). Null when none — or several case variants — match.
     */
    private function resolveAccount(string $identifier): ?User
    {
        if (ctype_digit($identifier)) {
            return User::find((int) $identifier);
        }

        /** @var Collection<int, User> $matches */
        $matches = User::query()
            ->whereRaw('lower(email) = lower(?)', [$identifier])
            ->orderBy('id')
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
