<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AssignApiRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        // 上限必须与 geo_api_audits.request_id 的列宽（64）一致：超长值在 PostgreSQL 下会让
        // 审计 INSERT 报错并被静默吞掉，等于给了调用方一条"写操作生效但不落审计"的路。
        $header = $request->header('X-Request-Id');
        $id = is_string($header)
            && preg_match('/^[A-Za-z0-9._:-]{1,128}$/', trim($header)) === 1
            ? mb_substr(trim($header), 0, 64)
            : (string) Str::uuid();

        $request->attributes->set('request_id', $id);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);
        if ($response->getStatusCode() === 403 && $this->isAdminRequest($request)) {
            Log::warning('geoflow.admin_forbidden', [
                'request_id' => $id,
                'admin_id' => (int) ($request->user('admin')?->getAuthIdentifier() ?? 0),
                'method' => $request->method(),
                'route' => (string) ($request->route()?->getName() ?? ''),
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);
        }

        return $response;
    }

    private function isAdminRequest(Request $request): bool
    {
        $adminPrefix = trim((string) config('geoflow.admin_base_path', '/geo_admin'), '/');

        return $adminPrefix !== '' && (
            $request->is($adminPrefix)
            || $request->is($adminPrefix.'/*')
        );
    }
}
