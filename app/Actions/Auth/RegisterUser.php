<?php

namespace App\Actions\Auth;

use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\InstanceMode;
use App\Models\User;
use App\Responders\Auth\RegisterResponder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RegisterUser
{
    use AsController;
    use AsObject;

    /**
     * Serializes the first-account window: two simultaneous sign-ups on an
     * empty instance must not both decide they are first.
     */
    public const FIRST_ACCOUNT_LOCK = 'taskr:registration:first-account';

    private const FIRST_ACCOUNT_LOCK_SECONDS = 10;

    /**
     * The public sign-up serves everyone on a public instance, and only the
     * very first account of a private one — the bootstrap window: that
     * account becomes the instance administrator, then the sign-up closes.
     */
    public static function publicRegistrationIsOpen(): bool
    {
        return ! InstanceMode::current()->isPrivate() || User::doesntExist();
    }

    public function authorize(): bool
    {
        return self::publicRegistrationIsOpen();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            'workspace_name' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Creates the account with its workspace. The first account ever
     * created on the instance is its administrator, whatever the mode —
     * the only moment a sign-up takes a lock.
     *
     * @param  array{name: string, email: string, password: string, workspace_name?: string|null}  $data
     */
    public function handle(array $data): User
    {
        // Hashed outside the critical section: bcrypt costs hundreds of
        // milliseconds, and nothing in it needs the lock or the transaction.
        $password = Hash::make($data['password']);

        // The lock serializes the first-account window only: the decision
        // "this account is the instance administrator" must never be taken
        // twice. A sign-up on an instance that already has an account takes
        // no lock at all, whatever the mode.
        $lock = User::doesntExist() ? $this->acquireFirstAccountLock() : null;

        try {
            return DB::transaction(function () use ($data, $password): User {
                // Object-level mirror of authorize(), re-checked under the
                // lock: a sign-up that passed authorize() while the instance
                // was still empty lands here after the first account
                // committed. Refused before a single row is written.
                if (! self::publicRegistrationIsOpen()) {
                    throw new AuthorizationException('Public registration is closed on this instance.');
                }

                $isFirstAccount = User::doesntExist();

                $user = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $password,
                ]);

                if ($isFirstAccount) {
                    $user->forceFill(['is_instance_admin' => true])->save();
                }

                CreateWorkspace::run($user, [
                    'name' => $data['workspace_name'] ?? "{$data['name']}'s Workspace",
                ]);

                return $user;
            });
        } finally {
            $lock?->release();
        }
    }

    public function asController(Request $request, RegisterResponder $responder): RedirectResponse
    {
        $user = $this->handle($request->all());

        Auth::login($user);
        $request->session()->regenerate();

        return $responder->toResponse($request, $user);
    }

    /**
     * Takes the first-account lock for the duration of the critical section.
     * Only called while the instance has no account (see handle()): the lock
     * exists to serialize the "first account becomes the instance
     * administrator" decision, and the sign-ups that follow never touch it.
     * A cache store without lock support (file) skips it — the window then
     * only relies on the transaction, an accepted degradation for such
     * single-server setups.
     *
     * @throws HttpException 429 when another first-account sign-up is in progress
     */
    private function acquireFirstAccountLock(): ?Lock
    {
        if (! Cache::store()->getStore() instanceof LockProvider) {
            return null;
        }

        $lock = Cache::lock(self::FIRST_ACCOUNT_LOCK, self::FIRST_ACCOUNT_LOCK_SECONDS);

        if (! $lock->get()) {
            throw new HttpException(429, 'Another registration is in progress. Please try again.');
        }

        return $lock;
    }
}
