<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Http\ApiAuthContext;
use App\Models\GeoAction;
use App\Models\GeoApiAudit;
use App\Models\GeoProject;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * GEO 远程写审计（#10）：允许与拒绝都落一行，request_id 与响应体 meta.request_id 一致。
 *
 * 注册在 api.scope 之外层，才能捕获 scope 拒绝；任何写审计失败都不能影响业务响应。
 */
class RecordGeoApiAudit
{
    public function handle(Request $request, Closure $next): Response
    {
        $scope = $this->scopeOf($request);
        if ($scope === null) {
            return $next($request);
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $this->write($request, $scope, $e instanceof ApiException ? 'denied' : 'error',
                $e instanceof ApiException ? $e->getHttpStatus() : 500,
                $e instanceof ApiException ? $e->getErrorCode() : 'internal_error');

            throw $e;
        }

        // api.scope 的拒绝由异常渲染器处理，中间件拿到的已是响应：按状态码判定
        $status = $response->getStatusCode();
        $outcome = $status >= 500 ? 'error' : (in_array($status, [401, 403], true) ? 'denied' : 'allowed');
        $reason = match ($status) {
            401 => 'unauthorized',
            403 => 'forbidden',
            default => $status >= 500 ? 'internal_error' : null,
        };
        $this->write($request, $scope, $outcome, $status, $reason);

        return $response;
    }

    private function scopeOf(Request $request): ?string
    {
        $route = $request->route();
        if ($route === null) {
            return null;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'api.scope:geo:')) {
                return substr($middleware, strlen('api.scope:'));
            }
        }

        return null;
    }

    private function write(Request $request, string $scope, string $outcome, int $status, ?string $reason): void
    {
        try {
            $context = $request->attributes->get('api_auth');

            GeoApiAudit::query()->create([
                // 与迁移列宽一致，防止上游塞进超长 request_id 让整行 INSERT 失败。
                'request_id' => mb_substr((string) ($request->attributes->get('request_id') ?? ''), 0, 64),
                'scope' => $scope,
                'method' => $request->method(),
                'path' => mb_substr('/'.$request->path(), 0, 255),
                'project_id' => $this->projectId($request),
                'token_id' => $context instanceof ApiAuthContext ? (int) ($context->token['id'] ?? 0) : null,
                'admin_id' => $context instanceof ApiAuthContext ? $context->auditAdminId : null,
                'outcome' => $outcome,
                'http_status' => $status,
                'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            ]);
        } catch (Throwable $e) {
            // 审计写入失败不阻断业务，但必须留下可追的痕迹：静默丢弃会让写操作失去审计。
            Log::critical('geoflow.geo_api_audit_write_failed', [
                'request_id' => (string) ($request->attributes->get('request_id') ?? ''),
                'scope' => $scope,
                'outcome' => $outcome,
                'http_status' => $status,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function projectId(Request $request): ?int
    {
        $slug = $request->route('project');
        if (is_string($slug) && $slug !== '') {
            $id = GeoProject::query()->where('slug', $slug)->value('id');

            return $id !== null ? (int) $id : null;
        }

        $actionId = $request->route('action');
        if (is_numeric($actionId)) {
            $id = GeoAction::query()->whereKey((int) $actionId)->value('geo_project_id');

            return $id !== null ? (int) $id : null;
        }

        return null;
    }
}
