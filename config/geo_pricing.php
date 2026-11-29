<?php

/**
 * 模型调用价格口径（按人民币/每千 token）。
 *
 * 这是「估算」用的参考价，真实账单以供应商后台为准；换供应商或调价只改这里，
 * 统计命令不需要改代码。未列出的 provider 走 default。
 */
return [
    'currency' => 'CNY',

    // 缺少 usage_json 时，按字符数折算 token 的系数（中文约 1.5 字/token）
    'chars_per_token' => 1.5,

    'default' => ['input_per_1k' => 0.002, 'output_per_1k' => 0.008],

    'providers' => [
        'deepseek_analysis' => ['input_per_1k' => 0.001, 'output_per_1k' => 0.002],
        'doubao_search' => ['input_per_1k' => 0.0008, 'output_per_1k' => 0.002],
        'perplexity_search' => ['input_per_1k' => 0.003, 'output_per_1k' => 0.003],
        'google_ai_overview' => ['input_per_1k' => 0.005, 'output_per_1k' => 0.015],
        'openai_analysis' => ['input_per_1k' => 0.0105, 'output_per_1k' => 0.042],
    ],
];
