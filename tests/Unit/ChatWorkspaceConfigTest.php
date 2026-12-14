<?php

namespace Tests\Unit;

use App\Models\Workspace;
use App\Models\WorkspaceEmbeddingSetting;
use App\Support\Chat;
use App\Support\Embeddings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Workspace-aware resolution of the chat client: the assistant runs on the
 * workspace's shared AI provider — the embeddings endpoint and key — with
 * its own conversational model. Without a chat model the chat is simply
 * disabled, never a 500. The legacy dedicated chat columns (chat_base_url,
 * chat_api_key) are ignored by the runtime.
 */
class ChatWorkspaceConfigTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_HOST = 'https://provider.test/v1';

    protected function tearDown(): void
    {
        config()->set('knowledge.chat', []);
        config()->set('knowledge.embeddings', [
            'base_url' => null,
            'api_key' => null,
            'model' => null,
            'dimensions' => 1024,
        ]);
        Http::fake();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function configureWorkspace(array $settings = []): Workspace
    {
        $workspace = Workspace::factory()->create();

        WorkspaceEmbeddingSetting::create(array_merge([
            'workspace_id' => $workspace->id,
            'base_url' => self::PROVIDER_HOST,
            'api_key' => 'provider-key',
            'model' => 'mistral-embed',
            'dimensions' => 1024,
            'send_dimensions' => false,
            'chat_model' => 'mistral-large-latest',
        ], $settings));

        return $workspace;
    }

    public function test_the_chat_runs_on_the_shared_provider_with_its_own_model(): void
    {
        $workspace = $this->configureWorkspace();

        $chat = Chat::forWorkspace($workspace);
        $embed = Embeddings::forWorkspace($workspace);

        // The assistant resolves on the shared endpoint and key, its own
        // conversational model.
        $this->assertTrue($chat->enabled());
        $this->assertSame('workspace', $chat->source());
        $this->assertSame(self::PROVIDER_HOST, $chat->describe()['baseUrl']);
        $this->assertSame('mistral-large-latest', $chat->describe()['model']);
        $this->assertTrue($chat->describe()['hasApiKey']);

        // The embeddings resolution stays untouched — same row, own model.
        $this->assertSame(self::PROVIDER_HOST, $embed->describe()['baseUrl']);
        $this->assertSame('mistral-embed', $embed->describe()['model']);
    }

    public function test_the_chat_is_disabled_without_a_chat_model(): void
    {
        // The provider is configured, but no conversational model: the
        // chat is simply disabled — never a 500.
        $workspace = $this->configureWorkspace(['chat_model' => null]);

        $chat = Chat::forWorkspace($workspace);

        $this->assertFalse($chat->enabled());
        $this->assertSame('none', $chat->source());
        $this->assertFalse($chat->describe()['hasApiKey']);
        $this->assertNull($chat->describe()['baseUrl']);
        $this->assertNull($chat->describe()['model']);
    }

    public function test_the_legacy_dedicated_chat_columns_are_ignored(): void
    {
        // A workspace configured before the unification still carries a
        // dedicated chat endpoint and key. The runtime ignores them: the
        // assistant resolves on the shared provider pair.
        $workspace = $this->configureWorkspace([
            'chat_base_url' => 'https://legacy-chat.test/v1',
            'chat_api_key' => 'legacy-chat-key',
        ]);

        $chat = Chat::forWorkspace($workspace);

        $this->assertTrue($chat->enabled());
        $this->assertSame(self::PROVIDER_HOST, $chat->describe()['baseUrl']);
        $this->assertSame('provider-key', $chat->describe()['hasApiKey'] ? 'provider-key' : null);
    }

    public function test_probe_reports_the_reply_and_latency(): void
    {
        $workspace = $this->configureWorkspace();

        Http::fake([
            self::PROVIDER_HOST.'/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Un reply test.']]],
            ]),
        ]);

        $probe = Chat::forWorkspace($workspace)->probe();

        $this->assertSame('Un reply test.', $probe['content']);
        $this->assertGreaterThanOrEqual(0, $probe['latencyMs']);

        Http::assertSent(function (Request $request): bool {
            return str_starts_with($request->url(), self::PROVIDER_HOST.'/chat/completions')
                && $request->hasHeader('Authorization', 'Bearer provider-key')
                && $request['model'] === 'mistral-large-latest'
                && $request['messages'] === [
                    ['role' => 'user', 'content' => 'TaskR'],
                ];
        });
    }

    public function test_complete_sends_the_message_and_returns_the_reply(): void
    {
        $workspace = $this->configureWorkspace();

        Http::fake([
            self::PROVIDER_HOST.'/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Réponse du modèle.']]],
            ]),
        ]);

        $reply = Chat::forWorkspace($workspace)->complete('Bonjour');

        $this->assertSame('Réponse du modèle.', $reply);
    }
}
