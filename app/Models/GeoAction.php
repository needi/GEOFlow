<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeoAction extends Model
{
    protected $fillable = ['geo_project_id', 'geo_observation_id', 'article_id', 'distribution_channel_id', 'type', 'priority', 'status', 'reason', 'payload', 'due_at', 'completed_at', 'approved_by_admin_id', 'rejected_by_admin_id', 'approved_at', 'rejected_at'];
    protected function casts(): array { return ['payload' => 'array', 'due_at' => 'datetime', 'completed_at' => 'datetime', 'approved_at' => 'datetime', 'rejected_at' => 'datetime']; }
    public function project(): BelongsTo { return $this->belongsTo(GeoProject::class, 'geo_project_id'); }
    public function observation(): BelongsTo { return $this->belongsTo(GeoObservation::class, 'geo_observation_id'); }
    public function article(): BelongsTo { return $this->belongsTo(Article::class); }
    public function distributionChannel(): BelongsTo { return $this->belongsTo(DistributionChannel::class); }
}
