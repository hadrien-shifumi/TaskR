<?php

namespace Tests\Feature;

use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceEmbeddingSetting;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The assistant side of the unified AI settings: the "test the chat"
 * probe runs a minimal message on the shared provider (the submitted
 * endpoint, the stored key when the write-only field is left empty) with
 * the submitted conversational model. It reports the reply and the
 * latency, never echoes the key, and stays owner-only.
 */
class WorkspaceChatSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_HOST = 'https://provider.test/v1';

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
     * @return array{0: User, 1: Workspace}
     */
    private function setupWorkspace(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    public function test_test_chat_reports_content_and_latency_without_the_key(): void
    {
        $this->configureInstance();
        [$owner] = $this->setupWorkspace();

        Http::fake([
            'https://probe-chat.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Un reply test.']]],
            ]),
        ]);

        $response = $this->actingAs($owner)
            ->post(route('settings.embeddings.test-chat'), [
                'base_url' => 'https://probe-chat.test/v1',
                'api_key' => 'probe-key',
                'chat_model' => 'mistral-large-latest',
            ])
            ->assertOk()
            ->assertJsonStructure(['content', 'latencyMs']);

        $payload = $response->json();
        $this->assertIsInt($payload['latencyMs']);
        $this->assertGreaterThanOrEqual(0, $payload['latencyMs']);
        $this->assertSame('Un reply test.', $payload['content']);
        $this->assertStringNotContainsString('probe-key', $response->getContent());

        Http::assertSent(function (Request $request): bool {
            return str_starts_with($request->url(), 'https://probe-chat.test/v1/chat/completions')
                && $request->hasHeader('Authorization', 'Bearer probe-key')
                && $request['model'] === 'mistral-large-latest'
                && $request['messages'] === [['role' => 'user', 'content' => 'TaskR']];
        });
    }

    public function test_test_chat_falls_back_to_the_stored_key_when_the_field_is_left_empty(): void
    {
        $this->configureInstance();
        [$owner, $workspace] = $this->setupWorkspace();

        WorkspaceEmbeddingSetting::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'base_url' => self::PROVIDER_HOST,
            'api_key' => 'stored-key',
            'model' => 'mistral-embed',
            'dimensions' => 1024,
            'send_dimensions' => false,
        ]);

        Http::fake([
            'https://other-probe.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Le stocké aussi.']]],
            ]),
        ]);

        $response = $this->actingAs($owner)
            ->post(route('settings.embeddings.test-chat'), [
                'base_url' => 'https://other-probe.test/v1',
                'api_key' => '',
                'chat_model' => 'other-chat-model',
            ])
            ->assertOk()
            ->assertJsonStructure(['content', 'latencyMs']);

        $this->assertSame('Le stocké aussi.', $response->json('content'));

        Http::assertSent(function (Request $request): bool {
            return str_starts_with($request->url(), 'https://other-probe.test/v1/chat/completions')
                && $request->hasHeader('Authorization', 'Bearer stored-key')
                && $request['model'] === 'other-chat-model';
        });
    }

    public function test_test_chat_refuses_when_no_key_is_available(): void
    {
        $this->configureInstance();
        [$owner] = $this->setupWorkspace();

        // Nothing stored and a blank key field: an explicit refusal, never
        // a 500 and never an empty Authorization header reaching out.
        $this->actingAs($owner)
            ->post(route('settings.embeddings.test-chat'), [
                'base_url' => self::PROVIDER_HOST,
                'api_key' => '',
                'chat_model' => 'mistral-large-latest',
            ])
            ->assertSessionHasErrors('api_key');

        Http::assertNothingSent();
    }

    public function test_member_and_guest_cannot_test_the_chat(): void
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
            $this->actingAs($user)->post(route('settings.embeddings.test-chat'), [
                'base_url' => self::PROVIDER_HOST,
                'api_key' => 'key',
                'chat_model' => 'mistral-large-latest',
            ])->assertForbidden();
        }

        Http::assertNothingSent();
    }

    public function test_unauthenticated_visitors_are_sent_to_login(): void
    {
        $this->post(route('settings.embeddings.test-chat'), [
            'base_url' => self::PROVIDER_HOST,
            'api_key' => 'key',
            'chat_model' => 'mistral-large-latest',
        ])->assertRedirect(route('login'));
    }
}
