<?php

namespace App\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Promptable;

/** 品牌诊断通用文本代理：系统提示词按阶段注入，输出为 JSON 文本。 */
final class BrandDiagnosisAgent implements Agent, HasProviderOptions
{
    use Promptable;

    public function __construct(
        private readonly string $systemInstructions,
        private readonly int $outputTokenLimit = 8192,
        private readonly bool $disableThinking = true,
    ) {}

    public function instructions(): string
    {
        return $this->systemInstructions;
    }

    public function maxTokens(): int
    {
        return $this->outputTokenLimit;
    }

    /**
     * DeepSeek 的 v4 系列默认开启思考模式，长提示下推理会把输出预算吃光导致正文为空；
     * 诊断只需要按格式产出 JSON，关闭思考更稳也更省。其它驱动只传 max_tokens。
     *
     * @return array<string,mixed>
     */
    public function providerOptions(\Laravel\Ai\Enums\Lab|string $provider): array
    {
        $options = ['max_tokens' => $this->outputTokenLimit];

        $driver = is_object($provider) && property_exists($provider, 'value') ? (string) $provider->value : (string) $provider;

        if ($this->disableThinking && str_contains(strtolower($driver), 'deepseek')) {
            $options['thinking'] = ['type' => 'disabled'];
        }

        return $options;
    }
}
