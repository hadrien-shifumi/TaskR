<?php

namespace App\Responders\Auth;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class NoWorkspacePageResponder
{
    /**
     * The screen of an account that belongs to no workspace: an
     * explanation, the way out (log out) and, for an instance
     * administrator, the first-workspace creation form. Everything it
     * renders comes from the shared props (auth.user, auth.canCreateWorkspace).
     */
    public function toResponse(Request $request): Response
    {
        return Inertia::render('Auth/NoWorkspace/no-workspace-page')->toResponse($request);
    }
}
