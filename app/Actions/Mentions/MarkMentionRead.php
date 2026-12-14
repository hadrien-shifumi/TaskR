<?php

namespace App\Actions\Mentions;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Mention;
use App\Models\User;
use App\Responders\Mentions\MentionRedirectResponder;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;

class MarkMentionRead
{
    use AsController;
    use AuthorizesWorkspaceAccess;

    public function authorize(): bool
    {
        return $this->currentUserCanUseWorkspace();
    }

    public function asController(ActionRequest $request, Mention $mention, MentionRedirectResponder $responder): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        // Anti-probing: a mention of another account fails exactly like
        // a non-existent one.
        if ($mention->user_id !== $user->getKey()) {
            throw (new ModelNotFoundException)->setModel(Mention::class, [$mention->getKey()]);
        }

        // Same refusal, same answer, for a source the account cannot open
        // any more: destroyed, a shrunken roster, a page in the trash, a
        // transverse page for a guest. A trashed page already answers
        // null: its soft-delete scope rides the morph relation.
        $source = $mention->source()
            ?? throw (new ModelNotFoundException)->setModel(Mention::class, [$mention->getKey()]);

        $context = app(WorkspaceContext::class);

        if ($source instanceof Comment || $source instanceof Issue) {
            $context->abortUnlessIssueAccessible($user, $source instanceof Comment ? $source->issue : $source);
        } else {
            $context->abortUnlessKnowledgePageAccessible($user, $source);
        }

        if ($mention->read_at === null) {
            $mention->update(['read_at' => now()]);
        }

        return $responder->read($mention);
    }
}
