<?php

namespace App\Console\Commands;

use App\Models\GeoAction;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Services\GeoFlow\GeoAccessPolicy;
use App\Services\GeoFlow\GeoStrategyPlanner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class GeoFlowPlanCommand extends Command
{
    protected $signature = 'geoflow:geo:plan
        {project : Existing GEO project slug}
        {input : JSON file containing observation objects}
        {--dry-run : Calculate and print actions without writing observations or actions}
        {--as= : Act as an admin (id/email/username); must own the project}';

    protected $description = 'Score GEO observations and create auditable next actions';

    public function handle(GeoStrategyPlanner $planner, GeoAccessPolicy $access): int
    {
        $project = GeoProject::query()->where('slug', (string) $this->argument('project'))->first();
        if (! $project) {
            $this->error('GEO project not found: '.$this->argument('project'));
            return self::FAILURE;
        }

        $actorOption = trim((string) $this->option('as'));
        if ($actorOption !== '') {
            $actor = $access->resolveAdmin($actorOption);
            if ($actor === null) {
                $this->error('Acting admin not found: '.$actorOption);
                return self::FAILURE;
            }
            try {
                $access->assertCanManage($actor, $project, 'GEO 项目');
            } catch (AuthorizationException $exception) {
                $this->error($exception->getMessage());
                return self::FAILURE;
            }
        }

        $path = (string) $this->argument('input');
        if (! is_file($path)) {
            throw new RuntimeException('Observation JSON file not found: '.$path);
        }
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $observations = array_is_list($decoded) ? $decoded : [$decoded];
        $created = 0;

        foreach ($observations as $observation) {
            if (! is_array($observation) || trim((string) ($observation['query_text'] ?? '')) === '') {
                $this->warn('Skipped observation without query_text.');
                continue;
            }
            $evaluation = $planner->evaluate($observation);
            $this->line(sprintf('[%3d] %s -> %s', $evaluation['score'], $observation['query_text'], $evaluation['status']));
            foreach ($evaluation['actions'] as $action) {
                $this->line(sprintf('  - %s (%s): %s', $action['type'], $action['priority'], $action['reason']));
            }

            if ((bool) $this->option('dry-run')) {
                continue;
            }

            DB::transaction(function () use ($project, $observation, $evaluation, &$created): void {
                $record = GeoObservation::query()->create([
                    'geo_project_id' => $project->id,
                    'geo_query_id' => $observation['geo_query_id'] ?? null,
                    'ai_visibility_run_id' => $observation['ai_visibility_run_id'] ?? null,
                    'provider' => $observation['provider'] ?? null,
                    'query_text' => trim((string) $observation['query_text']),
                    'brand_mentioned' => (bool) ($observation['brand_mentioned'] ?? false),
                    'citation_count' => max(0, (int) ($observation['citation_count'] ?? 0)),
                    'brand_position' => ($observation['brand_position'] ?? null) !== null ? max(0, (int) $observation['brand_position']) : null,
                    'authority_tier' => $observation['authority_tier'] ?? 'unknown',
                    'score' => $evaluation['score'],
                    'score_status' => $evaluation['status'],
                    'score_breakdown' => $evaluation['breakdown'],
                    'score_version' => $evaluation['version'] ?? \App\Services\GeoFlow\GeoStrategyPlanner::SCORE_VERSION,
                    'raw_payload' => $observation,
                    'observed_at' => $observation['observed_at'] ?? now(),
                ]);
                foreach ($evaluation['actions'] as $action) {
                    GeoAction::query()->create([
                        'geo_project_id' => $project->id,
                        'geo_observation_id' => $record->id,
                        'type' => $action['type'],
                        'priority' => $action['priority'],
                        'status' => 'planned',
                        'reason' => $action['reason'],
                        'payload' => ['query_text' => $observation['query_text']],
                    ]);
                    $created++;
                }
            });
        }

        $this->info(sprintf('%s GEO actions: %d', (bool) $this->option('dry-run') ? 'Planned' : 'Created', $created));
        return self::SUCCESS;
    }
}
