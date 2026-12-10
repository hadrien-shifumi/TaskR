<?php

namespace App\Actions\Issues;

use App\Actions\Audit\RecordActivity;
use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Actions\Milestones\SetIssueMilestone;
use App\Enums\AuditEventType;
use App\Models\Issue;
use App\Models\User;
use App\Responders\Issues\IssueRedirectResponder;
use App\Support\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;

class SetIssueParent
{
    use AsController;
    use AsObject;
    use AuthorizesWorkspaceAccess;

    public function authorize(): bool
    {
        return $this->currentUserCanUseWorkspace();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'parent_id' => [
                'nullable', 'ulid',
                Rule::exists('issues', 'id')->where('workspace_id', app(WorkspaceContext::class)->id()),
            ],
        ];
    }

    /**
     * Soft hierarchy: any issue of the workspace can become the parent,
     * except one of the issue's own descendants (cycle). A guest may
     * only link within their perimeter.
     */
    public function handle(Issue $issue, ?string $parentId, ?User $user = null): Issue
    {
        // Out-of-scope issues and project-guest actors fail exactly like
        // non-existent ones. Without an explicit user this is a trusted
        // internal object run: HTTP and MCP callers always pass the actor.
        if ($user !== null) {
            app(WorkspaceContext::class)->abortUnlessIssueContributor($user, $issue);
        }

        if ($parentId !== null) {
            if ($parentId === $issue->id) {
                abort(422, 'An issue cannot be its own parent.');
            }

            $parent = (new Issue)->withoutWorkspaceScope()->findOrFail($parentId);

            if ($user !== null
                && app(WorkspaceContext::class)->accessibleProjectIds($user) !== null
                && ! app(WorkspaceContext::class)->canAccessIssue($user, $parent)) {
                throw ValidationException::withMessages([
                    'parent_id' => [__('validation.issue.parent_out_of_scope')],
                ]);
            }

            if (in_array($issue->id, $parent->ancestorIds(), true)) {
                abort(422, 'This parent would create a cycle in the hierarchy.');
            }
        }

        $beforeParentId = $issue->parent_id;

        $issue->update(['parent_id' => $parentId]);

        if ($parentId !== null && $parentId !== $beforeParentId) {
            RecordActivity::run(AuditEventType::IssueParentSet, $issue, $user, [
                'parent_id' => ['before' => $beforeParentId, 'after' => $parentId],
            ]);

            $this->inheritParentMilestone($issue, $parent, $user);
        } elseif ($parentId === null && $beforeParentId !== null) {
            RecordActivity::run(AuditEventType::IssueParentRemoved, $issue, $user, [
                'parent_id' => ['before' => $beforeParentId, 'after' => null],
            ]);
        }

        return $issue->refresh();
    }

    /**
     * A child of a parent sitting in a milestone joins that milestone,
     * unless it already carries its own or lives in another project
     * (a milestone belongs to a single project).
     */
    private function inheritParentMilestone(Issue $issue, Issue $parent, ?User $user): void
    {
        if ($parent->milestone_id === null
            || $issue->milestone_id !== null
            || $parent->project_id !== $issue->project_id) {
            return;
        }

        SetIssueMilestone::run($issue, $parent->milestone_id, $user);
    }

    public function asController(ActionRequest $request, Issue $issue, IssueRedirectResponder $responder): RedirectResponse
    {
        $issue = $this->handle($issue, $request->validated('parent_id'), $request->user());

        return $responder->updated($issue);
    }
}
