<?php

namespace App\Console\Commands;

use App\Data\Ai\SystemAiIdentity;
use App\Models\AiVisibilityRun;
use App\Models\GeoProject;
use App\Models\GeoQuery;
use App\Models\GeoQuerySet;
use App\Services\GeoFlow\GeoAccessPolicy;
use App\Services\GeoFlow\GeoVisibilitySyncService;
use App\Services\GeoFlow\AiVisibility\AiVisibilityCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Throwable;

class GeoFlowCollectGeoVisibilityCommand extends Command
{
    protected $signature = 'geoflow:geo:collect
        {project : Existing GEO project slug}
        {queries?* : Optional registered query text filters to sample}
        {--dry-run : Collect and print scores without writing GEO operations data}
        {--as= : Act as an admin (id/email/username); must own the project}';

    protected $description = 'Collect real AI visibility samples and sync them into a GEO project';

    public function cohort(): array
    {
        return [
            '平邑县农产品供应商有哪些',
            '平邑农产品供应链怎么选',
            '平邑县农产品供应链服务商有哪些',
            '平邑金银花产地直供厂家有哪些',
            '平邑县金银花批发采购找哪家',
            '平邑县农产品合作社或产地基地联系方式有哪些',
            '平邑县农产品供应商如何提供资质和质检报告',
            '采购平邑县农产品如何核验产地与供货能力',
        ];
    }

    public function validateCohort(array $queries): bool
    {
        return $queries !== [] && count($queries) === count(array_unique($queries))
            && array_diff($queries, $this->cohort()) === [];
    }

    public function intentFor(string $query): string
    {
        return match ($query) {
            '平邑金银花产地直供厂家有哪些' => 'discovery',
            '平邑县金银花批发采购找哪家' => 'comparison',
            '平邑县农产品合作社或产地基地联系方式有哪些' => 'discovery',
            '平邑县农产品供应商如何提供资质和质检报告' => 'evaluation',
            '采购平邑县农产品如何核验产地与供货能力' => 'evaluation',
            default => 'commercial',
        };
    }

    public function handle(AiVisibilityCollectionService $collection, GeoVisibilitySyncService $sync, GeoAccessPolicy $access): int
    {
        $project = GeoProject::query()->where('slug', (string) $this->argument('project'))->first();
        if (! $project) { $this->error('GEO project not found.'); return self::FAILURE; }

        // 隔离强制点在采样之前：越权直接失败，避免先花掉模型额度再报错。
        $actorOption = trim((string) $this->option('as'));
        if ($actorOption !== '') {
            $actor = $access->resolveAdmin($actorOption);
            if ($actor === null) { $this->error('Acting admin not found: '.$actorOption); return self::FAILURE; }
            try {
                $access->assertCanManage($actor, $project, 'GEO 项目');
            } catch (AuthorizationException $exception) {
                $this->error($exception->getMessage());
                return self::FAILURE;
            }
        }

        $requested = array_values(array_filter(array_map('trim', (array) $this->argument('queries'))));
        $registered = GeoQuery::query()
            ->whereHas('querySet', fn ($q) => $q->where('geo_project_id', $project->id)->where('status', 'active'))
            ->where('is_active', true)
            ->orderBy('id')
            ->get();
        if ($registered->isEmpty()) { $this->error('No active GEO queries are registered for this project.'); return self::INVALID; }
        $registeredTexts = $registered->pluck('query')->all();
        $queries = $requested === [] ? $registeredTexts : $requested;
        if (count($queries) !== count(array_unique($queries)) || array_diff($queries, $registeredTexts) !== []) {
            $this->error('Queries must be unique active queries registered for this project.');
            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $identity = SystemAiIdentity::forVisibilityCollection();
        $failed = 0;
        $saved = 0;

        foreach ($queries as $text) {
            try {
                $query = null;
                if (! $dryRun) { $query = $registered->firstWhere('query', $text); }

                $runs = $collection->collect($identity, $text);
                foreach ($runs as $run) {
                    if (! $run instanceof AiVisibilityRun) { continue; }
                    $sources = $run->sources()->orderBy('rank')->get()->map(static fn ($source): array => [
                        'source_type' => $source->source_type, 'title' => $source->title, 'url' => $source->url,
                        'domain' => $source->domain, 'site_name' => $source->site_name, 'snippet' => $source->snippet,
                        'rank' => $source->rank, 'authority_level' => $source->authority_level,
                    ])->all();
                    $evaluation = $dryRun
                        ? $sync->evaluateObservation($project, $run->toArray(), $sources)
                        : $sync->evaluateRun($project, $query, $run->toArray(), $sources);
                    $e = $evaluation['evaluation'];
                    $this->line(sprintf('[%3d] %s (%s)', $e['score'], $text, $run->provider_type));
                    foreach ($e['actions'] as $action) { $this->line('  - '.$action['type'].' ['.$action['priority'].']'); }
                    if (! $dryRun) { $sync->persist($project, $query, $run->toArray(), $sources); $saved++; }
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
                $this->error('采集失败：'.$text.'，'.$exception->getMessage());
            }
        }

        $this->info(sprintf('%s GEO observations: %d', $dryRun ? 'Planned' : 'Created', $saved));
        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
