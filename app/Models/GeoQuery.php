<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeoQuery extends Model
{
    protected $fillable = ['geo_query_set_id', 'query', 'intent', 'entities', 'is_active'];
    protected function casts(): array { return ['entities' => 'array', 'is_active' => 'boolean']; }
    public function querySet(): BelongsTo { return $this->belongsTo(GeoQuerySet::class, 'geo_query_set_id'); }
}
