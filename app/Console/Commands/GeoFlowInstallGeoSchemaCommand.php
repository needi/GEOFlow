<?php

namespace App\Console\Commands;

use App\Services\GeoFlow\GeoOperationsSchema;
use Illuminate\Console\Command;

class GeoFlowInstallGeoSchemaCommand extends Command
{
    protected $signature = 'geoflow:geo:schema {--status : Only show the installed GEO schema version}';
    protected $description = 'Install or inspect the versioned GEO operations schema outside the signed core migrations';

    public function handle(GeoOperationsSchema $schema): int
    {
        if ((bool) $this->option('status')) {
            $this->info('GEO schema target version: '.GeoOperationsSchema::VERSION);
            $this->info('GEO schema installed version: '.$schema->installedVersion());
            return self::SUCCESS;
        }
        $schema->install();
        $this->info('GEO operations schema installed: v'.$schema->installedVersion());
        return self::SUCCESS;
    }
}
