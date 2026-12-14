<?php

namespace App\Actions\Knowledge;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceEmbeddingSetting;
use App\Support\Chat;
use App\Support\WorkspaceContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;

/**
 * "Test the assistant" probe for the AI settings page: runs a minimal
 * message against the submitted (candidate) configuration on the shared
 * provider — falling back to the stored API key when the write-only field
 * is left empty — and reports the assistant's reply text and the endpoint
 * latency. The API key is never echoed.
 */
class TestChatSettings
{
    use AsController;

    public function authorize(): bool
    {
        $user = request()->user();
        $workspace = app(WorkspaceContext::class)->get();

        return $user instanceof User
            && $workspace instanceof Workspace
            && $workspace->hasOwner($user);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_url' => ['required', 'string', 'url', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:255'],
            'chat_model' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function asController(ActionRequest $request): JsonResponse
    {
        /** @var array{base_url: string, chat_model: string, api_key?: ?string} $data */
        $data = $request->validated();

        // An empty write-only key field probes with the stored key — the
        // same fallback the embeddings probe applies, so the button never
        // needs the typed key.
        $apiKey = $data['api_key'] ?? null;

        if ($apiKey === null || $apiKey === '') {
            $apiKey = WorkspaceEmbeddingSetting::withoutWorkspaceScope()
                ->where('workspace_id', app(WorkspaceContext::class)->getOrFail()->id)
                ->value('api_key');
        }

        if ($apiKey === null || $apiKey === '') {
            throw ValidationException::withMessages([
                'api_key' => [__('validation.chat.api_key_required')],
            ]);
        }

        $client = new Chat([
            'base_url' => rtrim($data['base_url'], '/'),
            'api_key' => $apiKey,
            'model' => $data['chat_model'],
        ]);

        try {
            $probe = $client->probe();
        } catch (RequestException $exception) {
            /** @var Response $response */
            $response = $exception->response;

            throw ValidationException::withMessages([
                'base_url' => [__('validation.chat.probe_unreachable', [
                    'error' => trim($response->body()) !== '' ? $response->body() : $exception->getMessage(),
                ])],
            ]);
        } catch (ConnectionException $exception) {
            throw ValidationException::withMessages([
                'base_url' => [__('validation.chat.probe_unreachable', [
                    'error' => $exception->getMessage(),
                ])],
            ]);
        }

        return response()->json([
            'content' => $probe['content'],
            'latencyMs' => $probe['latencyMs'],
        ]);
    }
}
