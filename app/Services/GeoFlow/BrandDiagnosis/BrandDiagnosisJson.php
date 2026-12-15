<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

use InvalidArgumentException;

/** 模型输出的 JSON 提取与容错修复。 */
final class BrandDiagnosisJson
{
    /** @return array<string,mixed> */
    public static function parse(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            throw new InvalidArgumentException('模型返回为空');
        }

        // 去掉 ```json ... ``` 代码块
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $text, $matches) === 1) {
            $text = trim($matches[1]);
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $text = substr($text, $start, $end - $start + 1);
        }

        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // 常见修复：尾随逗号、中文引号、注释行
        $repaired = preg_replace('/,\s*([}\]])/', '$1', $text) ?? $text;
        $repaired = preg_replace('/,\s*([}\]])/', '$1', $repaired) ?? $repaired;
        $repaired = preg_replace('#^\s*//.*$#m', '', $repaired) ?? $repaired;
        $repaired = str_replace(['“', '”'], '"', $repaired);
        $decoded = json_decode($repaired, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // 输出被 max_tokens 截断：切到最后一个完整值并补齐括号（保守修复，修不好交给上层重试）
        $salvaged = self::salvageTruncated($repaired);
        if ($salvaged !== null) {
            $decoded = json_decode($salvaged, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        throw new InvalidArgumentException('模型返回的 JSON 无法解析：'.mb_substr($text, 0, 160));
    }

    /**
     * 把被截断的 JSON 收口：找最后一个完整的对象/数组结尾，丢弃其后残片，再补齐未闭合的括号。
     */
    public static function salvageTruncated(string $text): ?string
    {
        $length = strlen($text);
        $inString = false;
        $escaped = false;
        $candidates = [];

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
            } elseif ($char === ',' || $char === '}' || $char === ']') {
                $candidates[] = $i;
            }
        }

        // 从后往前找一个能收口成合法 JSON 的截断点（最多尝试 400 个）
        foreach (array_reverse(array_slice($candidates, -400)) as $position) {
            $cut = substr($text, 0, $position + 1);
            if (str_ends_with($cut, ',')) {
                $cut = rtrim(substr($cut, 0, -1));
            }
            $cut = preg_replace('/,\s*([}\]])/', '$1', $cut) ?? $cut;
            $candidate = $cut.implode('', array_reverse(self::openClosers($cut)));

            $decoded = json_decode($candidate, true);
            if (is_array($decoded) && $decoded !== []) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return list<string> 从内到外的未闭合括号 */
    private static function openClosers(string $text): array
    {
        $stack = [];
        $inString = false;
        $escaped = false;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
            } elseif ($char === '{') {
                $stack[] = '}';
            } elseif ($char === '[') {
                $stack[] = ']';
            } elseif ($char === '}' || $char === ']') {
                array_pop($stack);
            }
        }

        return $stack;
    }
}
