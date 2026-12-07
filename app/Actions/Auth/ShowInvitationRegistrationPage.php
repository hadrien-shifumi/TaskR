<?php

namespace App\Actions\Auth;

use App\Enums\InstanceMode;
use App\Models\Invitation;
use App\Responders\Auth\InvitationRegistrationPageResponder;
use App\Responders\Auth\RegisterFromInvitationResponder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

class ShowInvitationRegistrationPage
{
    use AsController;
    use AsObject;

    /**
     * The sign-up form of an invitation: the address is the invitation's,
     * the person only chooses a name and a password.
     *
     * @return array{invitation: array{token: string, workspaceName: string, email: string, acceptUrl: string}}
     */
    public function handle(Invitation $invitation): array
    {
        if (! $invitation->isUsable()) {
            abort(410, 'This invitation is no longer valid.');
        }

        return [
            'invitation' => [
                'token' => $invitation->token,
                'workspaceName' => $invitation->workspace->name,
                'email' => $invitation->email,
                'acceptUrl' => route('invitations.accept', $invitation->token, absolute: false),
            ],
        ];
    }

    public function asController(Request $request, Invitation $invitation, InvitationRegistrationPageResponder $responder, RegisterFromInvitationResponder $redirects): RedirectResponse|Response
    {
        // A public instance keeps its ordinary sign-up: the invitation only
        // forwards its acceptance URL as the return target.
        if (! InstanceMode::current()->isPrivate()) {
            return $redirects->ordinaryRegistration($invitation);
        }

        return $responder->toResponse($request, $this->handle($invitation));
    }
}
