<?php

namespace App\Services\GeoFlow;

use App\Models\GeoProject;
use App\Models\GeoSourceTarget;

/**
 * 信源权威分级：给域名判 high/medium/low/unknown，并留下判定依据。
 *
 * 顺序（先命中先返回）：
 * 1. 项目信源清单里人工审过的等级（project_target）
 * 2. 顶级域后缀（tld）：*.gov.cn / *.edu.cn 等
 * 3. 行业媒体（industry_media）
 * 4. 垂直平台（vertical_platform）
 * 5. 自媒体（self_media → low）
 * 6. 其余一律 unknown，不降级、不猜
 */
final class GeoAuthorityTierResolver
{
    public const TIER_HIGH = 'high';
    public const TIER_MEDIUM = 'medium';
    public const TIER_LOW = 'low';
    public const TIER_UNKNOWN = 'unknown';

    public const BASIS_PROJECT_TARGET = 'project_target';
    public const BASIS_TLD = 'tld';
    public const BASIS_INDUSTRY_MEDIA = 'industry_media';
    public const BASIS_VERTICAL_PLATFORM = 'vertical_platform';
    public const BASIS_SELF_MEDIA = 'self_media';
    public const BASIS_UNKNOWN = 'unknown';

    /** @var array<string,mixed> */
    private array $rules;

    /** @param array<string,mixed>|null $rules 传入则覆盖 config('geo_authority')，便于测试 */
    public function __construct(?array $rules = null)
    {
        $this->rules = $rules ?? (array) config('geo_authority', []);
    }

    /** @return array{tier:string,basis:string,evidence:string,host:string} */
    public function resolve(string $domainOrUrl, ?GeoProject $project = null): array
    {
        $host = $this->normalizeHost($domainOrUrl);
        $targets = $this->projectTargets($project);

        return $this->resolveHost($host, $targets);
    }

    /**
     * @param list<string> $domainsOrUrls
     * @return array<string,array{tier:string,basis:string,evidence:string,host:string}> 键为原始输入
     */
    public function resolveMany(array $domainsOrUrls, ?GeoProject $project = null): array
    {
        $targets = $this->projectTargets($project);
        $result = [];
        foreach ($domainsOrUrls as $value) {
            $result[$value] = $this->resolveHost($this->normalizeHost((string) $value), $targets);
        }

        return $result;
    }

    /** @param array<string,string> $targets */
    private function resolveHost(string $host, array $targets): array
    {
        if ($host === '') {
            return ['tier' => self::TIER_UNKNOWN, 'basis' => self::BASIS_UNKNOWN, 'evidence' => '', 'host' => ''];
        }

        if (isset($targets[$host])) {
            return ['tier' => $targets[$host], 'basis' => self::BASIS_PROJECT_TARGET, 'evidence' => '项目信源清单：'.$host, 'host' => $host];
        }

        $tldTier = $this->matchSuffix((array) ($this->rules['tld_tiers'] ?? []), $host);
        if ($tldTier !== null) {
            return ['tier' => $tldTier[0], 'basis' => self::BASIS_TLD, 'evidence' => '域名后缀：.'.$tldTier[1], 'host' => $host];
        }

        $industry = $this->matchSuffix((array) ($this->rules['industry_media'] ?? []), $host);
        if ($industry !== null) {
            return ['tier' => $industry[0], 'basis' => self::BASIS_INDUSTRY_MEDIA, 'evidence' => '行业媒体：'.$industry[1], 'host' => $host];
        }

        $vertical = $this->matchSuffix((array) ($this->rules['vertical_platform'] ?? []), $host);
        if ($vertical !== null) {
            return ['tier' => $vertical[0], 'basis' => self::BASIS_VERTICAL_PLATFORM, 'evidence' => '垂直平台：'.$vertical[1], 'host' => $host];
        }

        $self = $this->matchSuffix((array) ($this->rules['self_media'] ?? []), $host);
        if ($self !== null) {
            return ['tier' => $self[0], 'basis' => self::BASIS_SELF_MEDIA, 'evidence' => '自媒体平台：'.$self[1], 'host' => $host];
        }

        return ['tier' => self::TIER_UNKNOWN, 'basis' => self::BASIS_UNKNOWN, 'evidence' => '无匹配规则，保持未知', 'host' => $host];
    }

    /**
     * tier map 形如 ['high' => ['gov.cn'], 'medium' => [...]]；返回 [tier, 命中的域名/后缀]。
     *
     * @param array<string,array<int,string>> $tierMap
     * @return array{0:string,1:string}|null
     */
    private function matchSuffix(array $tierMap, string $host): ?array
    {
        $best = null;
        foreach ($tierMap as $tier => $list) {
            /** @var array<int,string> $list */
            foreach ($list as $candidate) {
                $candidate = strtolower(trim((string) $candidate));
                if ($candidate === '') {
                    continue;
                }
                $matched = $candidate[0] === '.' ? str_ends_with($host, $candidate) : ($host === $candidate || str_ends_with($host, '.'.$candidate));
                if (! $matched) {
                    continue;
                }
                if ($best === null || strlen($candidate) > strlen($best[1])) {
                    $best = [(string) $tier, $candidate];
                }
            }
        }

        return $best;
    }

    /** @return array<string,string> host => tier */
    private function projectTargets(?GeoProject $project): array
    {
        if (! $project instanceof GeoProject) {
            return [];
        }

        $targets = [];
        foreach ($project->sourceTargets()->where('is_active', true)->get() as $target) {
            if (! $target instanceof GeoSourceTarget) {
                continue;
            }
            $tier = strtolower(trim((string) $target->authority_tier));
            if (! in_array($tier, [self::TIER_HIGH, self::TIER_MEDIUM, self::TIER_LOW], true)) {
                continue;
            }
            $targets[$this->normalizeHost((string) $target->domain)] = $tier;
        }

        return $targets;
    }

    public function normalizeHost(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }
        if (str_contains($value, '://')) {
            $host = parse_url($value, PHP_URL_HOST);
            $value = is_string($host) ? $host : '';
        }
        $value = preg_replace('#^www\.#', '', $value) ?? $value;
        $value = rtrim($value, '.');

        return $value;
    }
}
