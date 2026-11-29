<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeoSourceTarget extends Model
{
    protected $fillable = ['geo_project_id', 'domain', 'name', 'authority_tier', 'source_type', 'allowed_channels', 'selection_reason', 'is_active'];
    protected function casts(): array { return ['allowed_channels' => 'array', 'is_active' => 'boolean']; }
    public function project(): BelongsTo { return $this->belongsTo(GeoProject::class, 'geo_project_id'); }
}
