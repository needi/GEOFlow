<?php

namespace App\Models;

use App\Models\Concerns\OwnedByAdmin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class GeoProject extends Model
{
    use OwnedByAdmin;

    protected $fillable = ['name', 'slug', 'brand_name', 'brand_aliases', 'competitor_brands', 'target_locales', 'target_domains', 'status', 'owner_admin_id',
        'collection_interval_minutes', 'collection_next_run_at', 'collection_last_run_at',
        'collection_consecutive_failures', 'collection_max_failures',
        'collection_daily_cycle_limit', 'collection_monthly_cycle_limit',
        'collection_paused_at', 'collection_pause_reason',
        'trend_baseline_score', 'trend_drop_threshold', 'trend_below_streak', 'trend_alerted_at'];

    protected function casts(): array
    {
        return [
            'brand_aliases' => 'array', 'competitor_brands' => 'array', 'target_locales' => 'array', 'target_domains' => 'array', 'owner_admin_id' => 'integer',
            'collection_interval_minutes' => 'integer', 'collection_next_run_at' => 'datetime',
            'collection_last_run_at' => 'datetime', 'collection_consecutive_failures' => 'integer',
            'collection_max_failures' => 'integer', 'collection_daily_cycle_limit' => 'integer',
            'collection_monthly_cycle_limit' => 'integer', 'collection_paused_at' => 'datetime',
            'trend_baseline_score' => 'integer', 'trend_drop_threshold' => 'integer',
            'trend_below_streak' => 'integer', 'trend_alerted_at' => 'datetime',
        ];
    }

    public function querySets(): HasMany { return $this->hasMany(GeoQuerySet::class); }
    public function sourceTargets(): HasMany { return $this->hasMany(GeoSourceTarget::class); }
    public function observations(): HasMany { return $this->hasMany(GeoObservation::class); }
    public function actions(): HasMany { return $this->hasMany(GeoAction::class); }
    public function hostedSite(): HasOne { return $this->hasOne(HostedSiteProfile::class); }
    public function tasks(): HasMany { return $this->hasMany(Task::class, 'geo_project_id'); }
    public function articles(): HasMany { return $this->hasMany(Article::class, 'geo_project_id'); }
    public function knowledgeBases(): HasMany { return $this->hasMany(KnowledgeBase::class, 'geo_project_id'); }
}
