<?php

namespace App\Http\Middleware;

use App\Models\ArticleDistribution;
use App\Models\DistributionChannel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ScopeDistributionToGeoProject
{
    public function handle(Request $request, Closure $next): Response
    {
        $projectId = filter_var($request->query('project_id', $request->input('project_id')), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($projectId === false || $projectId === null) {
            return $next($request);
        }

        $channelId = $request->route('channelId');
        if ($channelId !== null && ! DistributionChannel::query()
            ->whereKey($channelId)
            ->whereHas('hostedSiteProfile', fn ($query) => $query->where('geo_project_id', $projectId))
            ->exists()) {
            abort(404);
        }

        $distributionId = $request->route('distributionId');
        if ($distributionId !== null && ! ArticleDistribution::query()
            ->whereKey($distributionId)
            ->whereHas('channel.hostedSiteProfile', fn ($query) => $query->where('geo_project_id', $projectId))
            ->exists()) {
            abort(404);
        }

        $channelIds = collect($request->input('channel_ids', []))
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values();
        $unscopedIds = $channelIds->diff(
            DistributionChannel::query()
                ->whereIn('id', $channelIds->all())
                ->whereHas('hostedSiteProfile', fn ($query) => $query->where('geo_project_id', $projectId))
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
        );
        if ($unscopedIds->isNotEmpty()) {
            abort(404);
        }

        return $next($request);
    }
}
