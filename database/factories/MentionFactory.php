<?php

namespace Database\Factories;

use App\Enums\MentionType;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\KnowledgePage;
use App\Models\Mention;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * @extends Factory<Mention>
 */
class MentionFactory extends Factory
{
    /**
     * A mention written on a comment, by default.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'mentionable_type' => Relation::getMorphAlias(Comment::class),
            'mentionable_id' => Comment::factory(),
            'author_id' => null,
            'user_id' => User::factory(),
            'type' => MentionType::User,
            'project_id' => null,
            'read_at' => null,
        ];
    }

    public function read(): static
    {
        return $this->state(fn () => ['read_at' => now()]);
    }

    public function projectMention(): static
    {
        return $this->state(fn () => [
            'type' => MentionType::Project,
            'project_id' => Project::factory(),
        ]);
    }

    /** A mention written on an issue description. */
    public function forIssue(): static
    {
        return $this->state(fn () => [
            'mentionable_type' => Relation::getMorphAlias(Issue::class),
            'mentionable_id' => Issue::factory(),
        ]);
    }

    /** A mention written on a knowledge page. */
    public function forKnowledgePage(): static
    {
        return $this->state(fn () => [
            'mentionable_type' => Relation::getMorphAlias(KnowledgePage::class),
            'mentionable_id' => KnowledgePage::factory(),
        ]);
    }
}
