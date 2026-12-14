<?php

namespace App\Actions\Knowledge;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Models\KnowledgePage;
use App\Models\Workspace;
use App\Models\WorkspaceEmbeddingSetting;
use App\Responders\Knowledge\EmbeddingsSettingsPageResponder;
use App\Support\Embeddings;
use App\Support\WorkspaceContext;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

class ShowEmbeddingsSettingsPage
{
    use AsController;
    use AsObject;
    use AuthorizesWorkspaceAccess;

    public function authorize(): bool
    {
        return $this->currentUserCanUseWorkspace();
    }

    /**
     * Present the workspace's AI settings: the saved provider configuration
     * (never its API key — a `hasApiKey` boolean instead), the effectively
     * active embeddings provider and whether it is enabled, and the
     * vectorization progress of the knowledge base (pages embedded over
     * total). The assistant rides the same shared provider with its own
     * conversational model (`settings.chatModel`).
     *
     * @return array{settings: ?array<string, mixed>, activeProvider: array<string, mixed>, vectorization: array{total: int, embedded: int}, requiredDimensions: int}
     */
    public function handle(Workspace $workspace): array
    {
        $setting = WorkspaceEmbeddingSetting::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->first();

        $embeddings = Embeddings::forWorkspace($workspace);
        $active = $embeddings->describe();

        // The vectorization facet: how many pages the workspace holds and
        // how many already carry a vector.
        $total = KnowledgePage::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->count();

        $embedded = KnowledgePage::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('embedded_at')
            ->count();

        return [
            'settings' => $setting === null ? null : [
                'baseUrl' => $setting->base_url,
                'model' => $setting->model,
                'chatModel' => $setting->chat_model,
                'dimensions' => (int) $setting->dimensions,
                'sendDimensions' => (bool) $setting->send_dimensions,
                'hasApiKey' => $setting->api_key !== null && $setting->api_key !== '',
            ],
            'activeProvider' => [
                'source' => $setting !== null ? 'workspace' : $active['source'],
                'baseUrl' => $active['baseUrl'],
                'model' => $active['model'],
                'dimensions' => $active['dimensions'],
                'hasApiKey' => $active['hasApiKey'],
                'enabled' => $embeddings->enabled(),
            ],
            'vectorization' => [
                'total' => $total,
                'embedded' => $embedded,
            ],
            'requiredDimensions' => (int) config('knowledge.embeddings.dimensions'),
        ];
    }

    public function asController(Request $request, EmbeddingsSettingsPageResponder $responder): Response
    {
        $workspace = app(WorkspaceContext::class)->getOrFail();

        return $responder->toResponse($request, $this->handle($workspace));
    }
}
