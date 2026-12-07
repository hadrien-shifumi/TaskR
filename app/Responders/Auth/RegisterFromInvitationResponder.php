<?php

namespace App\Responders\Auth;

use App\Models\Invitation;
use Illuminate\Http\RedirectResponse;

class RegisterFromInvitationResponder
{
    /**
     * Public instances keep their ordinary sign-up: the invitation only
     * forwards its acceptance URL as the return target.
     */
    public function ordinaryRegistration(Invitation $invitation): RedirectResponse
    {
        return redirect()->route('register', ['redirect' => $this->acceptUrl($invitation)]);
    }

    /**
     * The account exists and is signed in: the acceptance replays for it,
     * exactly like after a login from the invitation landing page.
     */
    public function registered(Invitation $invitation): RedirectResponse
    {
        return redirect()->to($this->acceptUrl($invitation));
    }

    private function acceptUrl(Invitation $invitation): string
    {
        return route('invitations.accept', $invitation->token, absolute: false);
    }
}
