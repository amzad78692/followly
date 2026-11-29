<?php

namespace App\AI;

use App\Models\AiUsage;
use App\Settings\AiSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one place OpenAI is called. Every call asks for JSON that matches a schema and is logged
 * to ai_usage. Returns null instead of throwing when AI is off (no key, budget reached, paused)
 * or the call fails, so every feature must work without an answer.
 */
class OpenAI
{
    public function __construct(protected AiBudget $budget, protected AiSettings $settings) {}

    public function available(): bool
    {
        return filled(config('services.openai.key')) && ! $this->settings->paused && ! $this->budget->reached();
    }

    /**
     * @param  'small'|'large'  $size  small for tagging, large for briefings
     * @param  array  $schema  JSON schema of the answer (strict: every property required, no extras)
     */
    public function json(string $size, string $instructions, string $input, string $name, array $schema): ?array
    {
        if (! $this->available()) {
            return null;
        }

        $model = config("services.openai.models.{$size}");

        try {
            $response = Http::withToken(config('services.openai.key'))
                ->baseUrl(config('services.openai.url'))
                ->timeout(config('services.openai.timeout_seconds'))
                ->retry(3, 1000, fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError())))
                ->post('chat/completions', [
                    'model' => $model,
                    'messages' => [
                        ['role' => 'system', 'content' => $instructions],
                        ['role' => 'user', 'content' => $input],
                    ],
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => ['name' => $name, 'strict' => true, 'schema' => $schema],
                    ],
                ])
                ->throw();
        } catch (Throwable $e) {
            Log::warning('OpenAI call failed', ['model' => $model, 'error' => $e->getMessage()]);

            return null;
        }

        $this->log($model, (int) $response->json('usage.prompt_tokens'), (int) $response->json('usage.completion_tokens'));

        return json_decode((string) $response->json('choices.0.message.content'), true) ?: null;
    }

    protected function log(string $model, int $input, int $output): void
    {
        [$inPrice, $outPrice] = config('services.openai.prices')[$model] ?? [0, 0]; // keyed by name, which may contain dots
        $row = ['date' => today()->toDateString(), 'model' => $model];

        AiUsage::query()->insertOrIgnore($row);
        AiUsage::query()->where($row)->toBase()->incrementEach([
            'input_tokens' => $input,
            'output_tokens' => $output,
            'cost_usd' => ($input * $inPrice + $output * $outPrice) / 1_000_000,
        ]);

        if ($this->budget->reached()) {
            $this->budget->alert();
        }
    }
}
