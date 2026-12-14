<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Milestones\CreateMilestone;
use App\Actions\Milestones\SetIssueMilestone;
use App\Models\Issue;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;

/**
 * The pagebar back button is a real "back": it returns to the referring
 * page through the browser history when the user navigated inside the
 * app, and falls back to the canonical parent route on a fresh visit
 * (deep link, reload) where there is no in-app history to return to.
 */

/**
 * Seeds one milestone carrying one open issue; returns the fixtures.
 *
 * @return array{owner: User, workspace: Workspace, project: Project, milestone: Milestone, issue: Issue}
 */
function seedBackButtonScenario(): array
{
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);

    $milestone = CreateMilestone::run($project, ['title' => 'Version 1'], $owner);
    $issue = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Design notification preferences screen',
    ]);
    SetIssueMilestone::run($issue, $milestone->id, $owner);

    return compact('owner', 'workspace', 'project', 'milestone', 'issue');
}

it('returns to the referring milestone when going back from an issue fiche', function () {
    ['owner' => $owner, 'milestone' => $milestone, 'issue' => $issue] = seedBackButtonScenario();
    $this->actingAs($owner);

    $page = visit('/milestones/'.$milestone->id);
    $page->click('[data-test="milestone-issues"] a');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/issues/'.$issue->id);

    $page->click('@back');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/milestones/'.$milestone->id);

    $page->assertNoSmoke();
});

it('falls back to the issues list when the issue fiche is opened fresh', function () {
    ['owner' => $owner, 'issue' => $issue] = seedBackButtonScenario();
    $this->actingAs($owner);

    $page = visit('/issues/'.$issue->id);
    $page->click('@back');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/issues');

    $page->assertNoSmoke();
});

it('returns to the project milestones tab when going back from a milestone', function () {
    ['owner' => $owner, 'project' => $project, 'milestone' => $milestone] = seedBackButtonScenario();
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/milestones');
    $page->click('[data-test="milestone-title-link"]:has-text("Version 1")');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/milestones/'.$milestone->id);

    $page->click('@back');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/projects/'.$project->id.'/milestones');

    $page->assertNoSmoke();
});

it('falls back to the milestones tab when a milestone is opened fresh', function () {
    ['owner' => $owner, 'project' => $project, 'milestone' => $milestone] = seedBackButtonScenario();
    $this->actingAs($owner);

    $page = visit('/milestones/'.$milestone->id);
    $page->click('@back');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/projects/'.$project->id.'/milestones');

    $page->assertNoSmoke();
});
