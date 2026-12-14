<?php

namespace App\Responders\Mentions;

use App\Models\Comment;
use App\Models\Issue;
use App\Models\KnowledgePage;
use App\Models\Mention;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;

class MentionRedirectResponder
{
    /**
     * Reading a mention lands on its source: an issue description on its
     * issue, a comment on its issue anchored on the comment row, a page
     * on the page. The caller has already made sure the source is
     * reachable — a source gone meanwhile fails like the mention never
     * existed.
     */
    public function read(Mention $mention): RedirectResponse
    {
        $source = $mention->source()
            ?? throw (new ModelNotFoundException)->setModel(Mention::class, [$mention->getKey()]);

        if ($source instanceof KnowledgePage) {
            return redirect()
                ->route('knowledge.show', $source->getKey())
                ->with('status', __('flash.mention.read'));
        }

        if ($source instanceof Issue) {
            return redirect()
                ->route('issues.show', $source->getKey())
                ->with('status', __('flash.mention.read'));
        }

        // The anchor is the `comment-<id>` DOM id the issue page gives
        // its comment rows (commentAnchorId, on the frontend).
        return redirect()
            ->route('issues.show', $source->issue_id)
            ->withFragment('comment-'.$source->getKey())
            ->with('status', __('flash.mention.read'));
    }

    public function readAll(): RedirectResponse
    {
        return redirect()
            ->route('mentions.index')
            ->with('status', __('flash.mention.read_all'));
    }
}
