<?php

namespace App\Services\GeoFlow;

use Illuminate\Support\Str;

final class GeoVisibilityObservationMapper
{
    /**
     * @param array<string,mixed> $run
     * @param list<array<string,mixed>> $sources
     * @param list<string> $aliases
     * @param list<string> $competitors
     * @return array<string,mixed>
     */
    public function map(array $run, array $sources, string $brand, array $aliases = [], array $competitors = []): array
    {
        $brandTerms = array_values(array_filter(array_unique(array_map(
            static fn (mixed $term): string => trim((string) $term),
            array_merge([$brand], $aliases),
        ))));
        $answer = trim((string) ($run['answer_text'] ?? ''));
        $brandMentioned = $this->containsAny($answer, $brandTerms)
            || $this->containsAny(implode(' ', array_map(static fn (array $source): string => trim((string) ($source['title'] ?? '')), $sources)), $brandTerms);

        $citations = array_values(array_filter($sources, static fn (array $source): bool => trim((string) ($source['url'] ?? '')) !== ''));
        $brandSources = array_values(array_filter($citations, function (array $source) use ($brandTerms): bool {
            return $this->containsAny(implode(' ', [
                (string) ($source['title'] ?? ''),
                (string) ($source['domain'] ?? ''),
                (string) ($source['site_name'] ?? ''),
                (string) ($source['snippet'] ?? ''),
            ]), $brandTerms);
        }));
        usort($brandSources, static fn (array $a, array $b): int => ((int) ($a['rank'] ?? PHP_INT_MAX)) <=> ((int) ($b['rank'] ?? PHP_INT_MAX)));
        $best = $brandSources[0] ?? null;
        $authority = strtolower(trim((string) ($best['authority_level'] ?? 'unknown')));
        if ($authority === '') {
            $authority = 'unknown';
        }

        $titles = implode(' ', array_map(static fn (array $source): string => trim((string) ($source['title'] ?? '')), $sources));
        $competitorMentions = [];
        foreach ($competitors as $competitor) {
            $name = trim((string) $competitor);
            if ($name === '') {
                continue;
            }
            $competitorMentions[$name] = $this->countOccurrences($answer, $name) + $this->countOccurrences($titles, $name);
        }

        return [
            'query_text' => trim((string) ($run['keyword'] ?? '')),
            'competitor_mentions' => $competitorMentions,
            'provider' => trim((string) ($run['provider_type'] ?? '')) ?: null,
            'brand_mentioned' => $brandMentioned,
            'citation_count' => count($citations),
            'brand_position' => $best !== null && (int) ($best['rank'] ?? 0) > 0 ? (int) $best['rank'] : null,
            'authority_tier' => in_array($authority, ['high', 'medium', 'low', 'unknown'], true) ? $authority : 'unknown',
        ];
    }

    private function countOccurrences(string $haystack, string $term): int
    {
        $term = trim($term);
        if ($haystack === '' || $term === '') {
            return 0;
        }

        return substr_count(Str::lower($haystack), Str::lower($term));
    }

    private function containsAny(string $haystack, array $terms): bool
    {
        $haystack = Str::lower($haystack);
        foreach ($terms as $term) {
            if ($term !== '' && Str::contains($haystack, Str::lower($term))) {
                return true;
            }
        }
        return false;
    }
}
