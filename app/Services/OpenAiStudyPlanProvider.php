<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use stdClass;

class OpenAiStudyPlanProvider extends RemoteStudyPlanProvider
{
    protected function endpoint(): ?string
    {
        $provider = config('study_planner.provider');
        if ($provider === 'openai') {
            return 'https://api.openai.com/v1/chat/completions';
        }

        $endpoint = config('study_planner.endpoint');
        if ($provider !== 'openai-compatible' || ! is_string($endpoint) || ! filter_var($endpoint, FILTER_VALIDATE_URL)) {
            return null;
        }

        $url = parse_url($endpoint);
        if (($url['scheme'] ?? null) !== 'https' || ! isset($url['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url))
            || ! str_ends_with($url['path'] ?? '', '/chat/completions')) {
            return null;
        }

        return $endpoint;
    }

    protected function authenticate(PendingRequest $client): PendingRequest
    {
        return $client->withToken(config('study_planner.api_key'));
    }

    protected function payload(string $input, int $maxTokens): array
    {
        return [
            'model' => config('study_planner.model'),
            'store' => false,
            'max_completion_tokens' => $maxTokens,
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'study_plan', 'strict' => true, 'schema' => $this->schema()],
            ],
            'messages' => [
                ['role' => 'system', 'content' => $this->prompt()],
                ['role' => 'user', 'content' => $input],
            ],
        ];
    }

    protected function content(mixed $response): string
    {
        $choices = $response->choices ?? null;
        $choice = is_array($choices) && count($choices) === 1 ? $choices[0] : null;
        $message = $choice instanceof stdClass ? ($choice->message ?? null) : null;
        if (! $message instanceof stdClass || ($choice->finish_reason ?? null) !== 'stop'
            || isset($message->refusal) || isset($message->tool_calls)
            || ! is_string($message->content ?? null)) {
            throw new StudyPlanUnavailable;
        }

        return $message->content;
    }
}
