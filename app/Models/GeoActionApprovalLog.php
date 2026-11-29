<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeoActionApprovalLog extends Model
{
    protected $fillable = ['geo_action_id', 'admin_id', 'from_status', 'to_status', 'reason'];

    public function action(): BelongsTo { return $this->belongsTo(GeoAction::class, 'geo_action_id'); }
    public function admin(): BelongsTo { return $this->belongsTo(Admin::class); }
}
