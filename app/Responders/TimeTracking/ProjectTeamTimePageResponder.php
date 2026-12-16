<?php

namespace App\Responders\TimeTracking;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ProjectTeamTimePageResponder
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function toResponse(Request $request, array $data): Response
    {
        return Inertia::render('MyTime/Project/project-page', $data)->toResponse($request);
    }
}
