<?php

use App\Actions\Workspaces\CreateWorkspace;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceEmbeddingSetting;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Http;
use Pest\Browser\Api\PendingAwaitablePage;

/**
 * The /settings/embeddings screen's browser behaviour: one AI settings
 * form around a single shared provider — the assistant and the embeddings
 * each pick their own model on the same endpoint and key — plus the status
 * card reporting whether the embeddings are active and how far the
 * vectorization has gone. The probes' endpoints are faked (the suite runs
 * the app in-process): a probe answering proves the button's wiring, never
 * the provider itself.
 */

/**
 * Waits (bounded) for a client-side JS predicate — used after each
 * Inertia save so the round-trip and React's render land before the
 * assertion.
 */
function waitForSettingsPredicate(PendingAwaitablePage $page, string $expectation, string $subject): void
{
    $deadline = 5000;

    $result = $page->script(<<<JS
        (async () => {
            const deadline = Date.now() + {$deadline};

            while (Date.now() < deadline) {
                if ({$expectation}) {
                    return true;
                }

                await new Promise((resolve) => setTimeout(resolve, 50));
            }

            return false;
        })()
        JS);

    if ($result !== true) {
        throw new RuntimeException("AI settings condition not met: {$subject}");
    }
}

/**
 * An owner with a workspace whose AI provider is already configured (the
 * assistant rides the same shared row with its own conversational model):
 * the fixture the settings screen needs to render the status card and the
 * one form pre-filled for an owner.
 *
 * @return array{0: User, 1: Workspace, 2: WorkspaceEmbeddingSetting}
 */
function buildSettingsWorkspace(): array
{
    $owner = User::factory()->create();
    $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
    $setting = WorkspaceEmbeddingSetting::withoutWorkspaceScope()->create([
        'workspace_id' => $workspace->id,
        'base_url' => 'https://embeddings.test/v1',
        'api_key' => 'embeddings-key',
        'model' => 'mistral-embed',
        'dimensions' => 1024,
        'send_dimensions' => false,
        'chat_model' => 'seeded-chat-model',
    ]);

    app(WorkspaceContext::class)->set($workspace);

    return [$owner, $workspace, $setting];
}

/**
 * The save probes the provider for real, both test buttons do too, and the
 * re-vectorization job embeds through the same endpoint. Fake every
 * outgoing HTTP call so the flows complete without a real provider, with
 * the shapes each probe reads back.
 */
function fakeSettingsProviders(): void
{
    config()->set('knowledge.embeddings', [
        'base_url' => null,
        'api_key' => null,
        'model' => null,
        'dimensions' => 1024,
    ]);

    Http::fake([
        '*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'pong']]],
        ]),
        '*/embeddings' => Http::response([
            'data' => [['embedding' => array_fill(0, 1024, 0.5)]],
        ]),
    ]);
}

it('saves the shared provider settings and both probes answer', function () {
    fakeSettingsProviders();
    [$owner, $workspace] = buildSettingsWorkspace();
    $this->actingAs($owner);

    $page = visit('/settings/embeddings');

    $page->assertPresent('[data-test="embeddings-status"]')
        ->assertPresent('[data-test="ai-settings-form"]')
        ->assertSee('Active');

    // One form, one provider: the endpoint and both models retyped.
    $page->fill('[data-test="ai-base-url"]', 'https://shared-provider.test/v1');
    $page->fill('[data-test="ai-model"]', 'embed-model-x');
    $page->fill('[data-test="ai-chat-model"]', 'chat-model-y');

    $page->click('[data-test="ai-save"]');
    waitForSettingsPredicate($page, "document.body.textContent.includes('AI settings saved.')", 'the save flash banner');

    $setting = WorkspaceEmbeddingSetting::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->first();
    expect($setting->base_url)->toBe('https://shared-provider.test/v1')
        ->and($setting->model)->toBe('embed-model-x')
        ->and($setting->chat_model)->toBe('chat-model-y')
        ->and($setting->dimensions)->toBe(1024);

    // A full reload: everything persisted displays in the one form.
    $reloaded = visit('/settings/embeddings');
    expect($reloaded->script("document.querySelector('[data-test=\"ai-base-url\"]').value"))->toBe('https://shared-provider.test/v1')
        ->and($reloaded->script("document.querySelector('[data-test=\"ai-model\"]').value"))->toBe('embed-model-x')
        ->and($reloaded->script("document.querySelector('[data-test=\"ai-chat-model\"]').value"))->toBe('chat-model-y');

    // Both probes answer through the fake — the wiring is live. The chat
    // probe rides the shared key: the write-only field stays empty.
    $reloaded->click('[data-test="ai-test-embeddings"]');
    waitForSettingsPredicate($reloaded, "document.querySelector('[data-test=\"ai-test-embeddings-result\"]') !== null", 'the embeddings probe result');
    $reloaded->assertSee('1024-dimension');

    $reloaded->click('[data-test="ai-test-chat"]');
    waitForSettingsPredicate($reloaded, "document.querySelector('[data-test=\"ai-test-chat-result\"]') !== null", 'the chat probe result');
    $reloaded->assertSee('pong');

    $reloaded->assertNoSmoke();
});

it('pre-fills the endpoint and both models from a provider preset', function () {
    fakeSettingsProviders();
    [$owner, $workspace] = buildSettingsWorkspace();
    $this->actingAs($owner);

    $page = visit('/settings/embeddings');

    $page->click('[data-test="ai-preset"]');
    $page->click('[role="option"]:has-text("Mistral")');

    waitForSettingsPredicate($page, "document.querySelector('[data-test=\"ai-base-url\"]').value === 'https://api.mistral.ai/v1'", 'the preset pre-fill');

    expect($page->script("document.querySelector('[data-test=\"ai-model\"]').value"))->toBe('mistral-embed')
        ->and($page->script("document.querySelector('[data-test=\"ai-chat-model\"]').value"))->toBe('mistral-large-latest');

    $page->assertNoSmoke();
});

it('loads the provider models once and the picks fill both model fields', function () {
    fakeSettingsProviders();
    Http::fake([
        'https://embeddings.test/v1/models' => Http::response([
            'object' => 'list',
            // Unsorted on purpose, and one non-string id: the menu must
            // present a sorted list of string ids only.
            'data' => [['id' => 'embed-model-b'], ['id' => 'chat-model-a'], ['id' => 42], ['id' => 'embed-model-a']],
        ]),
    ]);
    [$owner, $workspace] = buildSettingsWorkspace();
    $this->actingAs($owner);

    $page = visit('/settings/embeddings');

    // The one shared provider feeds both model menus from one listing.
    $page->click('[data-test="ai-models-load"]');
    waitForSettingsPredicate($page, "document.querySelector('[data-test=\"ai-models-select\"]') !== null", 'the embeddings models menu');
    $page->click('[data-test="ai-models-select"]');
    // :visible: a closed Select popup stays mounted in the DOM (Base UI),
    // so a bare option selector would match the hidden copy first.
    $page->click('[role="option"]:visible:has-text("embed-model-a")');
    waitForSettingsPredicate($page, "document.querySelector('[data-test=\"ai-model\"]').value === 'embed-model-a'", 'the embeddings model field');

    $page->click('[data-test="ai-chat-models-select"]');
    $page->click('[role="option"]:visible:has-text("chat-model-a")');
    waitForSettingsPredicate($page, "document.querySelector('[data-test=\"ai-chat-model\"]').value === 'chat-model-a'", 'the assistant model field');

    // Both picks persist through one save and a reload.
    $page->click('[data-test="ai-save"]');
    waitForSettingsPredicate($page, "document.body.textContent.includes('AI settings saved.')", 'the save flash banner');

    $setting = WorkspaceEmbeddingSetting::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->first();
    expect($setting->model)->toBe('embed-model-a')
        ->and($setting->chat_model)->toBe('chat-model-a');

    $reloaded = visit('/settings/embeddings');
    expect($reloaded->script("document.querySelector('[data-test=\"ai-model\"]').value"))->toBe('embed-model-a')
        ->and($reloaded->script("document.querySelector('[data-test=\"ai-chat-model\"]').value"))->toBe('chat-model-a');

    $reloaded->assertNoSmoke();
});

it('keeps the model fields usable when the provider refuses the model listing', function () {
    fakeSettingsProviders();
    Http::fake([
        'https://embeddings.test/v1/models' => Http::response(['message' => 'Unauthorized'], 401),
    ]);
    [$owner, $workspace] = buildSettingsWorkspace();
    $this->actingAs($owner);

    $page = visit('/settings/embeddings');

    $page->click('[data-test="ai-models-load"]');

    waitForSettingsPredicate($page, "document.querySelector('[data-test=\"ai-models-error\"]') !== null", 'the models error message');
    $page->assertPresent('[data-test="ai-model"]')
        ->assertPresent('[data-test="ai-chat-model"]');
    $page->fill('[data-test="ai-model"]', 'manually-typed-model');
    expect($page->script("document.querySelector('[data-test=\"ai-model\"]').value"))->toBe('manually-typed-model');

    $page->assertNoSmoke();
});

it('reports the vectorization progress and re-vectorizes the workspace on demand', function () {
    fakeSettingsProviders();
    [$owner, $workspace] = buildSettingsWorkspace();

    KnowledgePage::factory()->for($workspace)->vectorized()->create();
    KnowledgePage::factory()->for($workspace)->create();

    $this->actingAs($owner);

    $page = visit('/settings/embeddings');

    // The status card: embeddings active, one page of two vectorized.
    $page->assertSee('Active')
        ->assertSee('1/2 pages vectorized');

    // Re-vectorize: the queue runs synchronously in the test suite, so the
    // redirect lands on a page that already counts the embedded pages.
    $page->click('[data-test="embeddings-reembed"]');
    waitForSettingsPredicate($page, "document.body.textContent.includes('Re-vectorization launched for 2 page(s).')", 'the reembed flash banner');

    $page->assertSee('2/2 pages vectorized');

    expect(KnowledgePage::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->whereNotNull('embedded_at')
        ->count())->toBe(2);

    $page->assertNoSmoke();
});

it('configures the AI provider for the first time from a pristine workspace', function () {
    fakeSettingsProviders();

    // The real pristine case: a workspace with no AI settings row at all —
    // the form starts empty and the status card reports the embeddings
    // inactive. The settings screen exists to make this very save.
    $owner = User::factory()->create();
    $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);

    app(WorkspaceContext::class)->set($workspace);
    $this->actingAs($owner);

    $page = visit('/settings/embeddings');

    $page->assertSee('Inactive')
        ->assertSee('No page to vectorize yet.');

    $page->fill('[data-test="ai-base-url"]', 'https://first-config.test/v1');
    $page->fill('[data-test="ai-api-key"]', 'first-key');
    $page->fill('[data-test="ai-model"]', 'first-embed-model');
    $page->fill('[data-test="ai-chat-model"]', 'first-chat-model');

    $page->click('[data-test="ai-save"]');
    waitForSettingsPredicate($page, "document.body.textContent.includes('AI settings saved.')", 'the first save flash banner');

    $setting = WorkspaceEmbeddingSetting::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->first();
    expect($setting->base_url)->toBe('https://first-config.test/v1')
        ->and($setting->model)->toBe('first-embed-model')
        ->and($setting->chat_model)->toBe('first-chat-model');

    // Reload: the status card now reports the provider active, and the
    // form carries the saved values.
    $reloaded = visit('/settings/embeddings');
    expect($reloaded->script("document.querySelector('[data-test=\"ai-model\"]').value"))->toBe('first-embed-model')
        ->and($reloaded->script("document.querySelector('[data-test=\"ai-chat-model\"]').value"))->toBe('first-chat-model');
    $reloaded->assertSee('Active')
        ->assertNoSmoke();
});
