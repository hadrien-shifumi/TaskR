<?php

namespace Tests\Feature\Chat;

use App\Chat\ChatCompletionLoop;
use App\Chat\ChatPublisher;
use App\Enums\ChatMessageStatus;
use App\Jobs\ChatCompletion;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceEmbeddingSetting;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The queued half of a chat turn when the provider refuses: the turn
 * settles failed with the displayable line, and the technical detail
 * reaches the logs — whatever the hub does afterwards. A worker that
 * cannot publish must never be the reason the real cause stays
 * invisible.
 */
class ChatCompletionJobTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://chat-provider.test/v1/chat/completions';

    protected function tearDown(): void
    {
        Http::fake();

        parent::tearDown();
    }

    /**
     * A pending assistant turn on a workspace whose chat provider is
     * configured (the job reads the stored settings, as the worker does).
     *
     * @return array{ChatThread, ChatMessage}
     */
    private function pendingTurn(): array
    {
        $workspace = Workspace::factory()->create();
        $owner = User::factory()->create();

        WorkspaceEmbeddingSetting::create([
            'workspace_id' => $workspace->id,
            'base_url' => 'https://embeddings.test/v1',
            'api_key' => 'embed-key',
            'model' => 'mistral-embed',
            'dimensions' => 1024,
            'send_dimensions' => false,
            'chat_base_url' => 'https://chat-provider.test/v1',
            'chat_api_key' => 'chat-secret',
            'chat_model' => 'mistral-large-latest',
        ]);

        $thread = ChatThread::factory()->for($workspace)->for($owner, 'user')->create();
        $assistant = ChatMessage::factory()->for($thread, 'thread')->pendingAssistant()->create();

        return [$thread, $assistant];
    }

    /**
     * A publisher that records the errors it is asked to push — and,
     * when the hub is down, cannot push anything (the worker without a
     * reachable hub).
     *
     * @return ChatPublisher&object{errors: list<string>}
     */
    private function publisher(bool $hubIsDown): ChatPublisher
    {
        return new class($hubIsDown) implements ChatPublisher
        {
            /** @var list<string> */
            public array $errors = [];

            public function __construct(private bool $hubIsDown) {}

            public function chunk(string $threadId, string $messageId, string $delta): void {}

            public function toolStarted(string $threadId, string $messageId, string $callId, string $name): void {}

            public function toolResult(string $threadId, string $messageId, string $callId, string $name, bool $ok, string $summary): void {}

            public function done(string $threadId, string $messageId, string $body, ?array $usage): void {}

            public function error(string $threadId, string $messageId, string $message): void
            {
                $this->errors[] = $message;

                if ($this->hubIsDown) {
                    throw new BroadcastException('Mercure hub unreachable');
                }
            }
        };
    }

    public function test_a_refused_turn_settles_failed_and_publishes_the_displayable_line(): void
    {
        [$thread, $assistant] = $this->pendingTurn();
        $publisher = $this->publisher(hubIsDown: false);
        $this->app->bind(ChatPublisher::class, fn () => $publisher);

        Http::fake([
            self::ENDPOINT => Http::response(['message' => 'model overloaded'], 503),
        ]);

        (new ChatCompletion($thread->id, $assistant->id))->handle(app(ChatCompletionLoop::class));

        $assistant->refresh();

        $this->assertSame(ChatMessageStatus::Failed, $assistant->status);
        $this->assertSame(strval(__('chat.errors.provider_failed')), $assistant->error);
        $this->assertSame([strval(__('chat.errors.provider_failed'))], $publisher->errors);
    }

    public function test_the_provider_receives_the_translated_system_prompt(): void
    {
        [$thread, $assistant] = $this->pendingTurn();
        $this->app->bind(ChatPublisher::class, fn () => $this->publisher(hubIsDown: false));

        // The model answers at once: one round, no tool call.
        Http::fake([
            self::ENDPOINT => Http::response(
                "data: {\"choices\":[{\"delta\":{\"content\":\"Bonjour\"},\"finish_reason\":null}]}\n\n".
                "data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}]}\n\n",
                200,
            ),
        ]);

        (new ChatCompletion($thread->id, $assistant->id))->handle(app(ChatCompletionLoop::class));

        Http::assertSent(function (Request $request): bool {
            /** @var array{role: string, content: string} $system */
            $system = $request->data()['messages'][0];

            return $system['role'] === 'system'
                && $system['content'] !== 'chat.system_prompt'
                && mb_strlen($system['content']) >= 120;
        });
    }

    public function test_the_system_prompt_is_written_in_both_languages(): void
    {
        foreach (['en', 'fr'] as $locale) {
            $prompt = strval(__('chat.system_prompt', locale: $locale));

            $this->assertNotSame('chat.system_prompt', $prompt, "The [{$locale}] system prompt is missing.");
            $this->assertStringContainsString('TaskR', $prompt);
        }
    }

    public function test_the_failure_detail_is_logged_even_when_the_broadcast_fails(): void
    {
        [$thread, $assistant] = $this->pendingTurn();
        $this->app->bind(ChatPublisher::class, fn () => $this->publisher(hubIsDown: true));

        Http::fake([
            self::ENDPOINT => Http::response(['message' => 'Invalid tool schema: [] is not of type object'], 400),
        ]);

        $log = Log::spy();

        try {
            (new ChatCompletion($thread->id, $assistant->id))->handle(app(ChatCompletionLoop::class));

            $this->fail('The broadcast failure did not surface.');
        } catch (BroadcastException) {
            // The hub's failure still fails the job loudly: the point is
            // that the cause reached the logs first.
        }

        $this->assertSame(ChatMessageStatus::Failed, $assistant->fresh()->status);

        $log->shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'Chat completion failed.'
                && str_contains($context['detail'], 'HTTP 400')
                && str_contains($context['detail'], 'Invalid tool schema'),
        );
    }
}
