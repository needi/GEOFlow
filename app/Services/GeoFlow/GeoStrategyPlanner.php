<?php

namespace App\Services\GeoFlow;

/**
 * Turns an AI visibility observation into a repeatable GEO score and a small,
 * auditable set of next actions. It is deliberately provider-agnostic.
 */
final class GeoStrategyPlanner
{
    /** 评分口径版本：分级规则或权重变化时递增，旧观测不重算，按版本区分。 */
    public const SCORE_VERSION = 'v2';

    /** @return array{score:int,status:string,breakdown:array<string,int>,version:string} */
    public function score(array $observation): array
    {
        $brandMentioned = (bool) ($observation['brand_mentioned'] ?? false);
        $citationCount = max(0, (int) ($observation['citation_count'] ?? 0));
        $position = (int) ($observation['brand_position'] ?? 0);
        $authorityTier = strtolower((string) ($observation['authority_tier'] ?? 'unknown'));

        $breakdown = [
            'brand_mention' => $brandMentioned ? 35 : 0,
            'citation_coverage' => min(30, $citationCount * 10),
            'citation_position' => $position > 0 && $position <= 3 ? 20 : ($position > 0 && $position <= 10 ? 10 : 0),
            'source_authority' => match ($authorityTier) {
                'a', 'high' => 15,
                'b', 'medium' => 8,
                default => 0,
            },
        ];
        $score = min(100, array_sum($breakdown));

        return [
            'score' => $score,
            'status' => $score >= 70 ? 'strong' : ($score >= 40 ? 'discoverable' : 'gap'),
            'breakdown' => $breakdown,
            'version' => self::SCORE_VERSION,
        ];
    }

    /** @return list<array{type:string,priority:string,reason:string}> */
    public function nextActions(array $observation): array
    {
        $score = $this->score($observation);
        $actions = [];

        if (! ($observation['brand_mentioned'] ?? false)) {
            $actions[] = [
                'type' => 'create_answer_page',
                'priority' => 'high',
                'reason' => '品牌未出现在目标问题的答案中，需要补充直接回答页和实体信息。',
            ];
        }

        if ((int) ($observation['citation_count'] ?? 0) === 0) {
            $actions[] = [
                'type' => 'publish_evidence_article',
                'priority' => 'high',
                'reason' => '当前观测没有可追溯引用，需要先发布带事实、来源和实体关系的证据型内容。',
            ];
        }

        $position = (int) ($observation['brand_position'] ?? 0);
        if ($position === 0 || $position > 3) {
            $actions[] = [
                'type' => 'refresh_source_content',
                'priority' => 'medium',
                'reason' => '品牌未进入前三引用位，需要刷新已有信源的事实密度、标题和内部链接。',
            ];
        }

        if (($score['score'] ?? 0) < 70) {
            $actions[] = [
                'type' => 'rerun_visibility_probe',
                'priority' => 'medium',
                'reason' => '本轮 GEO 分数低于 70，完成内容动作后重新采样验证。',
            ];
        }

        return $actions;
    }

    /** @return array{score:int,status:string,breakdown:array<string,int>,version:string,actions:list<array{type:string,priority:string,reason:string}>} */
    public function evaluate(array $observation): array
    {
        $score = $this->score($observation);

        return $score + ['actions' => $this->nextActions($observation)];
    }
}
