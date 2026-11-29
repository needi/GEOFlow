<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GeoApiAudit extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'geo_api_audits';

    protected $fillable = [
        'request_id', 'scope', 'method', 'path', 'project_id', 'token_id',
        'admin_id', 'outcome', 'http_status', 'reason',
    ];

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'token_id' => 'integer',
            'admin_id' => 'integer',
            'http_status' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
