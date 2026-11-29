<?php

namespace App\Console\Commands;

use App\Models\GeoProject;
use App\Models\GeoQuery;
use App\Models\GeoQuerySet;
use App\Services\GeoFlow\GeoAccessPolicy;
use Illuminate\Console\Command;

class GeoFlowRegisterQueryCommand extends Command
{
    protected $signature = 'geoflow:geo:query
        {project : Existing GEO project slug}
        {query : Query text}
        {--set=default : Query set name}
        {--intent=commercial : Query intent}
        {--locale=zh-CN : Query set locale}
        {--inactive : Register query as inactive}
        {--as= : Act as an admin (id/email/username); must own the project}';

    protected $description = 'Register or update an active query in a GEO project';

    public function handle(GeoAccessPolicy $access): int
    {
        $project = GeoProject::query()->where('slug', (string) $this->argument('project'))->first();
        if (! $project) { $this->error('GEO project not found.'); return self::FAILURE; }
        $actorOption = trim((string) $this->option('as'));
        if ($actorOption !== '') {
            $actor = $access->resolveAdmin($actorOption);
            if ($actor === null) { $this->error('Acting admin not found: '.$actorOption); return self::FAILURE; }
            try { $access->assertCanManage($actor, $project, 'GEO 项目'); }
            catch (\Illuminate\Auth\Access\AuthorizationException $exception) { $this->error($exception->getMessage()); return self::FAILURE; }
        }
        $text = trim((string) $this->argument('query'));
        $setName = trim((string) $this->option('set'));
        $intent = trim((string) $this->option('intent'));
        if ($text === '' || $setName === '' || $intent === '') { $this->error('query, set and intent must not be empty.'); return self::INVALID; }
        $set = GeoQuerySet::query()->firstOrCreate(
            ['geo_project_id' => $project->id, 'name' => $setName],
            ['locale' => (string) $this->option('locale'), 'intent' => $intent, 'status' => 'active'],
        );
        $query = GeoQuery::query()->updateOrCreate(
            ['geo_query_set_id' => $set->id, 'query' => $text],
            ['intent' => $intent, 'entities' => [$project->brand_name], 'is_active' => ! (bool) $this->option('inactive')],
        );
        $this->info(sprintf('GEO query %s: %s (#%d, set: %s)', $query->wasRecentlyCreated ? 'registered' : 'updated', $query->query, $query->id, $set->name));
        return self::SUCCESS;
    }
}
