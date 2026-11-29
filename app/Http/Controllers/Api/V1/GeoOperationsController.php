<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\GeoAction;
use App\Models\GeoObservation;
use App\Services\GeoFlow\GeoAccessPolicy;
use App\Services\GeoFlow\GeoActionDraftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * GEO 远程写接口（#10）：三个动作各自一个 scope，越权由 api.scope 拒绝并留审计。
 *
 * - GET    geo/projects/{project}/observations   geo:observations:read
 * - PATCH  geo/actions/{action}/status           geo:actions:write
 * - POST   geo/actions/{action}/draft            geo:drafts:write
 *
 * 归属隔离沿用 GeoAccessPolicy：看不到的项目一律 404，不区分「不存在」与「无权限」。
 */
class GeoOperationsController extends BaseApiController
{
    private const STATUSES = ['planned', 'in_progress', 'done', 'ignored'];

    public function observations(Request $request, string $project, GeoAccessPolicy $access): JsonResponse
    {
        $admin = $this->executionAdmin($request);
        $model = $access->projects($admin)->where('slug', $project)->first();
        if ($model === null) {
            throw new ApiException('not_found', '项目不存在或无权访问', 404);
        }

        $limit = (int) $request->query('limit', 50);
        $limit = max(1, min(200, $limit));

        $query = GeoObservation::query()
            ->where('geo_project_id', $model->id)
            ->when(trim((string) $request->query('provider')) !== '', fn ($q) => $q->where('provider', (string) $request->query('provider')))
            ->when(trim((string) $request->query('query')) !== '', fn ($q) => $q->where('query_text', 'like', '%'.trim((string) $request->query('query')).'%'))
            ->when(trim((string) $request->query('since')) !== '', fn ($q) => $q->where('observed_at', '>=', (string) $request->query('since')))
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->limit($limit);

        $items = $query->get()->map(fn (GeoObservation $o): array => [
            'id' => (int) $o->id,
            'provider' => (string) $o->provider,
            'query' => (string) $o->query_text,
            'brand_mentioned' => (bool) $o->brand_mentioned,
            'citation_count' => (int) $o->citation_count,
            'authority_tier' => (string) $o->authority_tier,
            'score' => $o->score !== null ? (int) $o->score : null,
            'score_status' => (string) $o->score_status,
            'score_version' => (string) ($o->score_version ?: 'v1'),
            'observed_at' => $o->observed_at?->toIso8601String(),
        ])->all();

        return $this->success($request, ['project' => (string) $model->slug, 'items' => $items, 'limit' => $limit]);
    }

    public function updateActionStatus(Request $request, int $action, GeoAccessPolicy $access): JsonResponse
    {
        $admin = $this->executionAdmin($request);
        $model = $this->visibleAction($action, $admin, $access);

        $status = (string) $request->input('status', '');
        if (! in_array($status, self::STATUSES, true)) {
            throw new ApiException('validation_failed', 'status 只能是 '.implode('/', self::STATUSES), 422, [
                'field_errors' => ['status' => '非法状态'],
            ]);
        }
        $note = trim((string) $request->input('note', ''));
        if (mb_strlen($note) > 500) {
            throw new ApiException('validation_failed', 'note 最长 500 字', 422);
        }

        if ((string) $model->status === $status) {
            return $this->success($request, ['action' => $this->actionPayload($model), 'changed' => false]);
        }

        $payload = is_array($model->payload) ? $model->payload : [];
        if ($note !== '') {
            $payload['status_note'] = $note;
        }

        $model->forceFill([
            'status' => $status,
            'payload' => $payload,
            'completed_at' => $status === 'done' ? now() : null,
        ])->save();

        return $this->success($request, ['action' => $this->actionPayload($model->fresh()), 'changed' => true]);
    }

    public function storeDraft(Request $request, int $action, GeoAccessPolicy $access, GeoActionDraftService $drafts): JsonResponse
    {
        $admin = $this->executionAdmin($request);
        $model = $this->visibleAction($action, $admin, $access);
        $existed = $model->article_id !== null;

        try {
            $article = $drafts->generate($model, $admin);
        } catch (ValidationException $e) {
            throw new ApiException('invalid_state', (string) collect($e->errors())->flatten()->first(), 409);
        }

        return $this->success($request, [
            'action_id' => (int) $model->id,
            'article_id' => (int) $article->id,
            'slug' => (string) $article->slug,
            'status' => (string) $article->status,
            'review_status' => (string) $article->review_status,
            'created' => ! $existed,
        ], $existed ? 200 : 201);
    }

    private function visibleAction(int $actionId, Admin $admin, GeoAccessPolicy $access): GeoAction
    {
        $action = GeoAction::query()->whereKey($actionId)->first();
        if ($action === null) {
            throw new ApiException('not_found', '行动不存在或无权访问', 404);
        }

        $visible = $access->projects($admin)->whereKey($action->geo_project_id)->exists();
        if (! $visible) {
            throw new ApiException('not_found', '行动不存在或无权访问', 404);
        }

        return $action;
    }

    /** @return array<string,mixed> */
    private function actionPayload(GeoAction $action): array
    {
        return [
            'id' => (int) $action->id,
            'project_id' => (int) $action->geo_project_id,
            'type' => (string) $action->type,
            'priority' => (int) $action->priority,
            'status' => (string) $action->status,
            'article_id' => $action->article_id !== null ? (int) $action->article_id : null,
            'completed_at' => $action->completed_at?->toIso8601String(),
        ];
    }
}
