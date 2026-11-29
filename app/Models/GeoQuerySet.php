<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GeoQuerySet extends Model
{
    protected $fillable = ['geo_project_id', 'name', 'locale', 'intent', 'status'];
    public function project(): BelongsTo { return $this->belongsTo(GeoProject::class, 'geo_project_id'); }
    public function queries(): HasMany { return $this->hasMany(GeoQuery::class); }
}
