<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use stdClass;

class GeminiStudyPlanProvider extends RemoteStudyPlanProvider
{
    protected function endpoint(): ?string
    {
        if (config('study_planner.provider') !== 'gemini'
            || config('study_planner.model') !== 'gemini-3.1-flash-lite') {
            return null;
        }

        return 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent';
    }

    protected function authenticate(PendingRequest $client): PendingRequest
    {
        return $client->withHeaders(['x-goog-api-key' => config('study_planner.api_key')]);
    }

    protected function requiresBaselineCoverage(): bool
    {
        return true;
    }

    protected function payload(string $input, int $maxTokens): array
    {
        return [
            'systemInstruction' => ['parts' => [['text' => $this->prompt()]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $input]]]],
            'generationConfig' => [
                'candidateCount' => 1,
                'maxOutputTokens' => $maxTokens,
                'thinkingConfig' => ['thinkingLevel' => 'MINIMAL'],
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => $this->schema(),
            ],
        ];
    }

    protected function content(mixed $response): string
    {
        $candidates = $response->candidates ?? null;
        $candidate = is_array($candidates) && count($candidates) === 1 ? $candidates[0] : null;
        $parts = $candidate->content->parts ?? null;
        if (isset($response->promptFeedback->blockReason) || ($candidate->finishReason ?? null) !== 'STOP'
            || ($candidate->content->role ?? null) !== 'model' || ! is_array($parts) || $parts === []) {
            throw new StudyPlanUnavailable;
        }

        $content = '';
        foreach ($parts as $part) {
            if (! $part instanceof stdClass || ! is_string($part->text ?? null)
                || array_diff(array_keys((array) $part), ['text', 'thought', 'thoughtSignature'])
                || (isset($part->thought) && ! is_bool($part->thought))) {
                throw new StudyPlanUnavailable;
            }
            if (($part->thought ?? false) === false) {
                $content .= $part->text;
            }
        }

        return $content;
    }
}
