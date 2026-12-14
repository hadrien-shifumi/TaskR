<?php

namespace App\Providers;

use App\Chat\BroadcastChatPublisher;
use App\Chat\ChatPublisher;
use App\Mcp\Support\MemberRoles;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\KnowledgePage;
use App\Models\Status;
use App\Observers\StatusObserver;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(WorkspaceContext::class);
        $this->app->scoped(MemberRoles::class);

        // The assistant's streaming publications: tests swap a recording
        // fake, production goes through the Mercure broadcaster.
        $this->app->singleton(ChatPublisher::class, BroadcastChatPublisher::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Status::observe(StatusObserver::class);

        // The mentions point at their source through a short, stable
        // alias — never a class name in the database, whatever the
        // namespaces become. Declared, not enforced: an enforced map
        // refuses every unmapped model, and the API tokens that
        // authenticate the agents are a polymorphic relation on the
        // users. Only the three sources below ever reach the table.
        Relation::morphMap([
            'comment' => Comment::class,
            'issue' => Issue::class,
            'knowledge_page' => KnowledgePage::class,
        ]);
    }
}
