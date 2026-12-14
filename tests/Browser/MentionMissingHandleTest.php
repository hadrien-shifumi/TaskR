<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Projects\CreateProject;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * A project (or account) still carrying a null handle — rows written while
 * the generating model events were bypassed, as the demo seeder does — used
 * to crash the @ autocomplete with `TypeError: Cannot read properties of
 * null (reading 'normalize')` on any typed fragment. The broken rows stay
 * excluded from the options, the valid ones keep working, nothing throws.
 */
function addBrokenHandleProject(Workspace $workspace, User $owner, string $name): Project
{
    $project = CreateProject::run($workspace, $owner, ['name' => $name]);

    // Raw write: the Eloquent hooks would regenerate the handle, while the
    // broken rows in real installations were written without one.
    DB::table('projects')->where('id', $project->id)->update(['handle' => null]);

    return $project;
}

it('test_mention_autocomplete_survives_a_project_without_handle', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $member = User::factory()->create(['name' => 'Bob Martin']);
    Membership::create([
        'user_id' => $member->id,
        'workspace_id' => $workspace->id,
        'role' => 'member',
    ]);
    ProjectMember::create([
        'workspace_id' => $workspace->id,
        'project_id' => $project->id,
        'user_id' => $member->id,
        'role' => 'member',
    ]);
    addBrokenHandleProject($workspace, $owner, 'Projet Fantôme');
    $issueId = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Page de profil',
    ])->id;
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);

    // The comments accordion folds by default: open it to reach the box.
    $page->click('[data-test="comments-accordion-trigger"]');

    // Typing any fragment loads the deferred mentionables and matches them
    // against their handles — this is where the null handle crashed before.
    $page->fill('[data-test="comment-body"]', '@Mar');
    $page->assertVisible('[data-test="mention-autocomplete"]');
    $page->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');

    // No option can carry an empty reference id: the broken project is
    // dropped instead of proposing a taskr://project/ insertion.
    $page->assertNotPresent('[data-test="mention-option"][data-ref-id=""]');

    // Picking the option writes the unified taskr:// reference, menu closed.
    $page->click('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');
    $page->assertValue('[data-test="comment-body"]', '[@Bob Martin](taskr://user/'.$member->handle.') ')
        ->assertNotPresent('[data-test="mention-autocomplete"]');

    // The regression gate: no console error of any kind during the flow.
    $page->assertNoSmoke();
});
