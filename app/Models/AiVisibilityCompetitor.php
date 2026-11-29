<?php

namespace App\Models;

use App\Models\Concerns\OwnedByAdmin;
use Illuminate\Database\Eloquent\Model;

class AiVisibilityCompetitor extends Model
{
    use OwnedByAdmin;

    protected $fillable = [
        'name',
        'aliases',
        'is_active',
        'source',
        'owner_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'is_active' => 'boolean',
            'owner_admin_id' => 'integer',
        ];
    }

    /** @return list<string> 竞品名 + 别名（去重、去空）。 */
    public function matchTerms(): array
    {
        return collect([$this->name])
            ->merge(collect($this->aliases ?? [])
                ->map(static fn (mixed $term): string => is_array($term) ? (string) ($term['alias'] ?? '') : (string) $term))
            ->map(static fn (string $term): string => trim($term))
            ->filter(static fn (string $term): bool => $term !== '')
            ->unique()
            ->values()
            ->all();
    }
}
