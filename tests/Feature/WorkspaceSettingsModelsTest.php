<?php

namespace Tests\Feature;

use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The "load the models" endpoint behind the AI settings screen: the single
 * shared provider lists its models through the OpenAI-standard
 * GET {base_url}/models, with the save flow's exact candidate-pair
 * resolution — a blank write-only key field reuses the stored key. The
 * answer stays structured (never a 500), never contains a key, and a
 * provider that exposes no `data` answers an empty — legitimate — list.
 */
class WorkspaceSettingsModelsTest extends TestCase
{
    use RefreshDatabase;

    private const EMBED_HOST = 'https://workspace-provider.test/v1';

    protected function tearDown(): void
    {
        Http::fake();

        parent::tearDown();
    }

    private function configureInstance(): void
    {
        config()->set('knowledge.embeddings', [
            'base_url' => null,
            'api_key' => null,
            'model' => null,
            'dimensions' => 1024,
        ]);
    }

    /**
     * Fake the save-flow probe: the settings row is the fallback the model
     * listing reuses.
     */
    private function fakeEmbeddingsProbe(): void
    {
        Http::fake([
            self::EMBED_HOST.'/embeddings' => Http::response([
                'data' => [['embedding' => array_fill(0, 1024, 0.5)]],
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function embeddingsSettings(array $overrides = []): array
    {
        return array_merge([
            'base_url' => self::EMBED_HOST,
            'api_key' => 'embeddings-secret-key',
            'model' => 'mistral-embed',
        ], $overrides);
    }

    /**
     * @return array{0: User, 1: Workspace}
     */
    private function setupWorkspace(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    public function test_owner_lists_the_provider_models(): void
    {
        $this->configureInstance();
        [$owner] = $this->setupWorkspace();

        Http::fake([
            self::EMBED_HOST.'/models' => Http::response([
                'object' => 'list',
                'data' => [
                    ['id' => 'mistral-embed', 'object' => 'model'],
                    ['id' => 'alpha-embed', 'object' => 'model'],
                ],
            ]),
        ]);

        $response = $this->actingAs($owner)
            ->postJson(route('settings.embeddings.models'), [
                'base_url' => self::EMBED_HOST,
                'api_key' => 'embeddings-secret-key',
            ])
            ->assertOk()
            ->assertJson(['models' => [
                ['id' => 'alpha-embed'],
                ['id' => 'mistral-embed'],
            ]]);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === self::EMBED_HOST.'/models'
                && $request->method() === 'GET'
                && $request->hasHeader('Authorization', 'Bearer embeddings-secret-key');
        });

        $this->assertStringNotContainsString('embeddings-secret-key', $response->getContent());
    }

    public function test_the_model_list_is_parsed_defensively(): void
    {
        $this->configureInstance();
        [$owner] = $this->setupWorkspace();

        Http::fake([
            self::EMBED_HOST.'/models' => Http::response([
                'object' => 'list',
                'data' => [
                    'not-an-item',
                    ['id' => 42],
                    ['object' => 'model'],
                    ['id' => 'mistral-embed'],
                    ['id' => 'alpha-embed'],
                    ['id' => 'mistral-embed'],
                ],
            ]),
        ]);

        // Non-string and missing ids are filtered out, duplicates fused,
        // the survivors sorted alphabetically — the free-text input stays
        // the fallback for anything else.
        $this->actingAs($owner)
            ->postJson(route('settings.embeddings.models'), [
                'base_url' => self::EMBED_HOST,
                'api_key' => 'embeddings-secret-key',
            ])
            ->assertOk()
            ->assertJson(['models' => [
                ['id' => 'alpha-embed'],
                ['id' => 'mistral-embed'],
            ]]);
    }

    public function test_an_empty_or_dataless_provider_answer_is_a_legitimate_empty_list(): void
    {
        $this->configureInstance();
        [$owner] = $this->setupWorkspace();

        Http::fake([
            self::EMBED_HOST.'/models' => Http::response(['object' => 'list']),
        ]);

        // No `data` key at all: some providers do not expose the listing —
        // an empty menu is the honest answer, never an error.
        $this->actingAs($owner)
            ->postJson(route('settings.embeddings.models'), [
                'base_url' => self::EMBED_HOST,
                'api_key' => 'embeddings-secret-key',
            ])
            ->assertOk()
            ->assertJson(['models' => []]);
    }

    public function test_the_list_falls_back_to_the_stored_key(): void
    {
        $this->configureInstance();
        [$owner] = $this->setupWorkspace();

        $this->fakeEmbeddingsProbe();
        $this->actingAs($owner)
            ->put(route('settings.embeddings.update'), $this->embeddingsSettings())
            ->assertRedirect();

        Http::fake([
            'https://other-provider.test/v1/models' => Http::response([
                'data' => [['id' => 'other-embed']],
            ]),
        ]);

        // The write-only key field left empty: the listing runs with the
        // stored key, exactly like the save-time probe.
        $this->actingAs($owner)
            ->postJson(route('settings.embeddings.models'), [
                'base_url' => 'https://other-provider.test/v1',
                'api_key' => '',
            ])
            ->assertOk()
            ->assertJson(['models' => [['id' => 'other-embed']]]);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://other-provider.test/v1/models'
                && $request->hasHeader('Authorization', 'Bearer embeddings-secret-key');
        });
    }

    public function test_model_route_is_owner_only(): void
    {
        $this->configureInstance();
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);

        $member = User::factory()->create();
        Membership::create(['user_id' => $member->id, 'workspace_id' => $workspace->id, 'role' => 'member']);
        $guest = User::factory()->create();
        Membership::create(['user_id' => $guest->id, 'workspace_id' => $workspace->id, 'role' => 'guest']);

        Http::fake();

        foreach ([$member, $guest] as $user) {
            $this->actingAs($user)
                ->postJson(route('settings.embeddings.models'), ['base_url' => self::EMBED_HOST])
                ->assertForbidden();
        }

        Http::assertNothingSent();
    }

    public function test_provider_failures_answer_structured_errors_without_a_500_or_a_key(): void
    {
        $this->configureInstance();
        [$owner] = $this->setupWorkspace();

        Http::fake([
            self::EMBED_HOST.'/models' => fn (): never => throw new ConnectionException('cURL error 28: Operation timed out'),
        ]);

        // A dead endpoint: a structured refusal, never a 500, and the
        // provider's own words surface in the message.
        $this->actingAs($owner)
            ->postJson(route('settings.embeddings.models'), [
                'base_url' => self::EMBED_HOST,
                'api_key' => 'embeddings-secret-key',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['base_url']);
    }

    public function test_a_provider_refusal_without_any_stored_key_names_the_missing_key(): void
    {
        $this->configureInstance();
        [$owner] = $this->setupWorkspace();

        // Nothing stored anywhere and a blank key field: the explicit "a key
        // is required" refusal, never a 500 and never an empty Authorization
        // header reaching out.
        $this->actingAs($owner)
            ->postJson(route('settings.embeddings.models'), [
                'base_url' => self::EMBED_HOST,
                'api_key' => '',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['api_key']);

        Http::assertNothingSent();
    }

    public function test_unauthenticated_visitors_are_sent_to_login(): void
    {
        // The endpoint answers JSON clients (the screen's fetch): without
        // a session the standard JSON answer is an unauthenticated status,
        // never a payload and never a probe.
        Http::fake();

        $this->postJson(route('settings.embeddings.models'), ['base_url' => self::EMBED_HOST])->assertUnauthorized();

        Http::assertNothingSent();
    }
}
