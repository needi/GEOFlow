<?php

namespace App\Models;

use App\Models\Concerns\OwnedByAdmin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiVisibilityTopic extends Model
{
    use OwnedByAdmin;

    protected $fillable = [
        'name',
        'description',
        'brand_aliases',
        'owner_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'brand_aliases' => 'array',
            'owner_admin_id' => 'integer',
        ];
    }

    public function keywords(): HasMany
    {
        return $this->hasMany(AiVisibilityTopicKeyword::class, 'ai_visibility_topic_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiVisibilityRun::class, 'ai_visibility_topic_id');
    }
}
