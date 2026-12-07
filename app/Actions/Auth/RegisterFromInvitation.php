<?php

namespace App\Actions\Auth;

use App\Enums\InstanceMode;
use App\Models\Invitation;
use App\Models\User;
use App\Responders\Auth\RegisterFromInvitationResponder;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;

class RegisterFromInvitation
{
    use AsController;
    use AsObject;

    /**
     * A dead link answers 410 before anything is validated — the same
     * refusal as its landing page — so no form ever gets a chance against
     * an expired or already accepted invitation.
     */
    public function prepareForValidation(ActionRequest $request): void
    {
        $invitation = $request->route('invitation');

        if ($invitation instanceof Invitation && ! $invitation->isUsable()) {
            abort(410, 'This invitation is no longer valid.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $invitation = request()->route('invitation');

        return [
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            // The address is never chosen by the caller: the account gets
            // the invitation's. A submitted one may only repeat it.
            'email' => [
                'nullable',
                'string',
                'email',
                function (string $attribute, mixed $value, Closure $fail) use ($invitation): void {
                    if (! $invitation instanceof Invitation || strcasecmp((string) $value, $invitation->email) !== 0) {
                        $fail(__('validation.invitation.email_imposed'));
                    }
                },
            ],
        ];
    }

    /**
     * Creates an ordinary account with the invitation's address — never an
     * instance administrator, never a personal workspace: the acceptance
     * that follows adds the invited workspace, and only that one.
     *
     * @param  array{name: string, password: string}  $data
     */
    public function handle(Invitation $invitation, array $data): User
    {
        if (! $invitation->isUsable()) {
            abort(410, 'This invitation is no longer valid.');
        }

        // Object-level mirror of the validation rule: an address that
        // already has an account logs in instead, no second account opens.
        if (self::addressHasAccount($invitation->email)) {
            throw ValidationException::withMessages([
                'email' => __('validation.invitation.account_exists'),
            ]);
        }

        try {
            return DB::transaction(function () use ($invitation, $data): User {
                return User::create([
                    'name' => $data['name'],
                    'email' => $invitation->email,
                    'password' => Hash::make($data['password']),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // A double submission slipped past the check above: the address
            // is unique in the database, the loser gets the same answer.
            throw ValidationException::withMessages([
                'email' => __('validation.invitation.account_exists'),
            ]);
        }
    }

    public function asController(ActionRequest $request, Invitation $invitation, RegisterFromInvitationResponder $responder): RedirectResponse
    {
        // A public instance keeps its ordinary sign-up (with its personal
        // workspace): the invitation only forwards its acceptance URL.
        if (! InstanceMode::current()->isPrivate()) {
            return $responder->ordinaryRegistration($invitation);
        }

        $user = $this->handle($invitation, $request->validated());

        Auth::login($user);
        $request->session()->regenerate();

        return $responder->registered($invitation);
    }

    /**
     * Whether an account already exists for the address (case-insensitive,
     * like the acceptance check).
     */
    public static function addressHasAccount(string $email): bool
    {
        return User::query()
            ->whereRaw('lower(email) = lower(?)', [$email])
            ->exists();
    }
}
