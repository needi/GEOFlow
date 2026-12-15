<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * 品牌 GEO 诊断报告：4 阶段模型流水线生成 9 章节诊断数据，
 * 服务端渲染为可交付客户的 HTML 报告（分享链接公开可读）。
 */
class BrandDiagnosis extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STAGES = [
        1 => 'USER_PROFILE',
        2 => 'AI_SEARCH',
        3 => 'SENTIMENT',
        4 => 'SUGGESTION',
    ];

    protected $table = 'geo_brand_diagnoses';

    protected $fillable = [
        'public_token', 'brand_name', 'product_type', 'company_name', 'website', 'language',
        'platforms', 'competitor_brands', 'model_id', 'status', 'current_stage', 'progress',
        'stage_payloads', 'report', 'score', 'level', 'error', 'created_by',
        'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'platforms' => 'array',
            'competitor_brands' => 'array',
            'stage_payloads' => 'array',
            'report' => 'array',
            'progress' => 'integer',
            'score' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $diagnosis): void {
            if (blank($diagnosis->public_token)) {
                $diagnosis->public_token = Str::random(32);
            }
        });
    }

    public function model(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'model_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by');
    }

    public function scopeVisibleTo(Builder $query, ?Admin $admin): Builder
    {
        if ($admin === null || $admin->canManageProtectedWorkflows()) {
            return $query;
        }

        return $query->where('created_by', $admin->getKey());
    }

    public function isRunning(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_RUNNING], true);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED && is_array($this->report);
    }

    public function stageLabel(): string
    {
        return match ($this->current_stage) {
            'RESEARCH' => 'Tavily 实时搜索采集',
            'STAGE1' => '基础调研（用户画像 / 基建 / 竞品）',
            'STAGE2' => 'AI 搜索可见性与 GEO 效果',
            'STAGE3' => '舆情风险分析',
            'STAGE4' => '评分与优化建议',
            default => $this->isCompleted() ? '已完成' : '排队中',
        };
    }

    public function markRunning(string $stage, int $progress): void
    {
        $this->forceFill([
            'status' => self::STATUS_RUNNING,
            'current_stage' => $stage,
            'progress' => max(0, min(99, $progress)),
            'started_at' => $this->started_at ?? now(),
            'error' => null,
        ])->save();
    }

    public function storeResearch(array $research, int $progress): void
    {
        $payloads = is_array($this->stage_payloads) ? $this->stage_payloads : [];
        $payloads['research'] = $research;

        $this->forceFill([
            'stage_payloads' => $payloads,
            'current_stage' => 'RESEARCH',
            'progress' => max(0, min(99, $progress)),
            'status' => self::STATUS_RUNNING,
            'started_at' => $this->started_at ?? now(),
        ])->save();
    }

    public function storeStage(int $stage, array $payload, int $progress): void
    {
        $payloads = is_array($this->stage_payloads) ? $this->stage_payloads : [];
        $payloads['stage'.$stage] = $payload;

        $this->forceFill([
            'stage_payloads' => $payloads,
            'current_stage' => 'STAGE'.$stage,
            'progress' => max(0, min(99, $progress)),
            'status' => self::STATUS_RUNNING,
            'started_at' => $this->started_at ?? now(),
        ])->save();
    }

    public function markCompleted(array $report, int $score, string $level): void
    {
        $this->forceFill([
            'report' => $report,
            'score' => $score,
            'level' => $level,
            'status' => self::STATUS_COMPLETED,
            'current_stage' => null,
            'progress' => 100,
            'error' => null,
            'finished_at' => now(),
        ])->save();
    }

    public function markFailed(string $message): void
    {
        $this->forceFill([
            'status' => self::STATUS_FAILED,
            'error' => Str::limit($message, 1200, '…'),
            'finished_at' => now(),
        ])->save();
    }

    public function resetForRerun(): void
    {
        $this->forceFill([
            'status' => self::STATUS_PENDING,
            'current_stage' => null,
            'progress' => 0,
            'stage_payloads' => null,
            'report' => null,
            'score' => null,
            'level' => null,
            'error' => null,
            'started_at' => null,
            'finished_at' => null,
        ])->save();
    }

    public function publicUrl(): string
    {
        return route('diagnosis.public', ['token' => $this->public_token]);
    }
}
