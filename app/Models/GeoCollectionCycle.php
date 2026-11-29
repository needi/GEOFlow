<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 一次定时/手动采样周期。用途：
 * 1) 按周期核算预算（每日/每月最多几个周期）与模型调用数；
 * 2) 趋势只比较同一周期内的观测，避免新旧 run 混算；
 * 3) 失败计数与自动停机留痕。
 */
class GeoCollectionCycle extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';

    public const STATUS_FAILED = 'failed';

    public const TREND_BASELINE = 'baseline';

    public const TREND_OK = 'ok';

    public const TREND_BELOW = 'below';

    public const TREND_ALERT = 'alert';

    protected $fillable = [
        'geo_project_id', 'trigger', 'status', 'queries_total', 'queries_failed',
        'observations_count', 'model_calls', 'average_score', 'trend',
        'failure_reason', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'queries_total' => 'integer',
            'queries_failed' => 'integer',
            'observations_count' => 'integer',
            'model_calls' => 'integer',
            'average_score' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(GeoProject::class, 'geo_project_id');
    }

    public function observations(): HasMany
    {
        return $this->hasMany(GeoObservation::class, 'geo_collection_cycle_id');
    }
}
