<?php

namespace App\Console\Commands;

use App\Models\GeoProject;
use App\Services\GeoFlow\GeoAccessPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GeoFlowCreateProjectCommand extends Command
{
    protected $signature = 'geoflow:geo:project
        {name : Project display name}
        {brand : Brand/entity name}
        {--slug= : Stable project slug}
        {--domain=* : Target first-party domain}
        {--locale=zh-CN : Target locale}
        {--owner= : Owner admin id/email/username; omit for system-owned (super admins only)}';

    protected $description = 'Create or update a GEO operations project';

    public function handle(GeoAccessPolicy $access): int
    {
        $name = trim((string) $this->argument('name'));
        $brand = trim((string) $this->argument('brand'));
        $slug = trim((string) ($this->option('slug') ?: Str::slug($name)));
        if ($name === '' || $brand === '' || $slug === '') {
            $this->error('name, brand and slug must not be empty.');
            return self::FAILURE;
        }

        $owner = null;
        $ownerOption = trim((string) $this->option('owner'));
        if ($ownerOption !== '') {
            $owner = $access->resolveAdmin($ownerOption);
            if ($owner === null) {
                $this->error('Owner admin not found: '.$ownerOption);
                return self::FAILURE;
            }
        }

        $attributes = [
            'name' => $name,
            'brand_name' => $brand,
            'target_locales' => [(string) $this->option('locale')],
            'target_domains' => array_values(array_filter(array_map('trim', (array) $this->option('domain')))),
            'status' => 'active',
        ];
        if ($owner !== null) {
            $attributes['owner_admin_id'] = (int) $owner->getKey();
        }

        $project = GeoProject::query()->updateOrCreate(['slug' => $slug], $attributes);

        $this->info(sprintf(
            'GEO project %s: %s (#%d, owner: %s)',
            $project->wasRecentlyCreated ? 'created' : 'updated',
            $project->slug,
            $project->id,
            $project->owner_admin_id === null ? '系统/未分配' : (string) $project->owner_admin_id,
        ));
        return self::SUCCESS;
    }
}
