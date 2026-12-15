<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

use App\Ai\Agents\BrandDiagnosisAgent;
use App\Models\AiModel;
use App\Support\GeoFlow\ApiKeyCrypto;
use App\Support\GeoFlow\OpenAiRuntimeProvider;

/** 生产实现：按 AiModel 配置注册运行时 provider 并调用一次完整生成。 */
final class LaravelBrandDiagnosisModelClient implements BrandDiagnosisModelClient
{
    public function __construct(private readonly ApiKeyCrypto $crypto) {}

    public function complete(AiModel $model, string $system, string $input, int $timeout): string
    {
        $url = OpenAiRuntimeProvider::resolveChatBaseUrl((string) $model->api_url);
        $driver = OpenAiRuntimeProvider::resolveChatDriver($url, (string) $model->model_id);
        $key = $this->crypto->decrypt((string) $model->getRawOriginal('api_key'));
        $provider = OpenAiRuntimeProvider::registerProvider('brand_diagnosis', $driver, $url, $key);

        $limit = (int) $model->max_tokens > 0 ? min(8192, (int) $model->max_tokens) : 8192;
        $call = function (bool $disableThinking) use ($system, $limit, $input, $provider, $model, $timeout) {
            $agent = new BrandDiagnosisAgent($system, $limit, $disableThinking);

            return $agent->prompt(
                prompt: $input,
                attachments: [],
                provider: $provider,
                model: (string) $model->model_id,
                timeout: $timeout,
            );
        };

        try {
            $response = $call(true);
        } catch (\Throwable $exception) {
            // 部分中转网关不认 thinking 参数，退回普通请求再试一次
            $response = $call(false);
        }

        $text = (string) ($response->text ?? '');

        if (trim($text) === '') {
            $meta = [];
            try {
                $usage = method_exists($response, 'usage') ? (array) $response->usage() : [];
                $meta = array_filter([
                    'prompt_tokens' => $usage['promptTokens'] ?? $usage['inputTokens'] ?? null,
                    'completion_tokens' => $usage['completionTokens'] ?? $usage['outputTokens'] ?? null,
                    'reasoning_tokens' => $usage['reasoningTokens'] ?? null,
                    'finish' => isset($response->finishReason) ? (string) (is_object($response->finishReason) ? $response->finishReason->value ?? '' : $response->finishReason) : null,
                ], static fn ($v) => $v !== null && $v !== '');
            } catch (\Throwable) {
                // 取不到用量就不带
            }

            throw new \RuntimeException('模型返回为空'.($meta === [] ? '' : '（'.json_encode($meta, JSON_UNESCAPED_UNICODE).'）'));
        }

        return $text;
    }
}
