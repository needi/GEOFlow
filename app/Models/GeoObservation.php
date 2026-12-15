<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeoObservation extends Model
{
    protected $fillable = ['geo_project_id', 'geo_query_id', 'ai_visibility_run_id', 'geo_collection_cycle_id', 'provider', 'query_text', 'brand_mentioned', 'citation_count', 'brand_position', 'authority_tier', 'score', 'score_status', 'score_breakdown', 'score_version', 'raw_payload', 'observed_at'];
    protected function casts(): array { return ['brand_mentioned' => 'boolean', 'citation_count' => 'integer', 'brand_position' => 'integer', 'score' => 'integer', 'score_breakdown' => 'array', 'raw_payload' => 'array', 'observed_at' => 'datetime']; }
    public function project(): BelongsTo { return $this->belongsTo(GeoProject::class, 'geo_project_id'); }
    public function collectionCycle(): BelongsTo { return $this->belongsTo(GeoCollectionCycle::class, 'geo_collection_cycle_id'); }
    public function geoQuery(): BelongsTo { return $this->belongsTo(GeoQuery::class, 'geo_query_id'); }
    public function visibilityRun(): BelongsTo { return $this->belongsTo(AiVisibilityRun::class, 'ai_visibility_run_id'); }

    public function answerText(): ?string
    {
        foreach (['run.answer_text', 'answer', 'response', 'result.answer'] as $path) {
            $answer = data_get($this->raw_payload, $path);
            if (is_string($answer) && trim($answer) !== '') {
                return trim($answer);
            }
        }

        return null;
    }
}
