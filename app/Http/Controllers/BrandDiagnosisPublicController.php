<?php

namespace App\Http\Controllers;

use App\Models\BrandDiagnosis;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisReportRenderer;
use Illuminate\Http\Response;

/** 客户交付链接：凭 token 匿名查看已完成的诊断报告。 */
class BrandDiagnosisPublicController extends Controller
{
    public function show(string $token, BrandDiagnosisReportRenderer $renderer): Response
    {
        $diagnosis = BrandDiagnosis::query()->where('public_token', $token)->first();

        abort_unless($diagnosis instanceof BrandDiagnosis && $diagnosis->isCompleted(), 404);

        return response($renderer->render($diagnosis), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
