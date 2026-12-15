<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateBrandDiagnosisJob;
use App\Models\AiModel;
use App\Models\BrandDiagnosis;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisReportRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** 品牌 GEO 诊断：后台创建任务、查看进度、预览与交付报告。 */
class BrandDiagnosisController extends Controller
{
    public const PLATFORMS = [
        1 => 'DeepSeek',
        2 => '豆包',
        3 => '元宝',
        4 => '千问',
        5 => '文心一言',
        6 => '纳米搜索',
        7 => 'Kimi',
        8 => '智谱清言',
    ];

    public function index(Request $request): View
    {
        $admin = $this->admin();
        $query = BrandDiagnosis::query()->visibleTo($admin)->with('model')->latest('id');

        if (($status = (string) $request->query('status', '')) !== '' && array_key_exists($status, $this->statusOptions())) {
            $query->where('status', $status);
        }

        return view('admin.brand-diagnoses.index', [
            'diagnoses' => $query->paginate(20)->withQueryString(),
            'status' => $status ?? '',
            'statusOptions' => $this->statusOptions(),
            'canCreate' => $admin->canManageProtectedWorkflows(),
        ]);
    }

    public function create(): View
    {
        $this->authorizeManage();

        return view('admin.brand-diagnoses.create', [
            'models' => $this->selectableModels(),
            'platforms' => self::PLATFORMS,
            'defaultPlatforms' => [1, 2, 3, 4, 5],
            'defaultModelId' => $this->selectableModels()->first()?->getKey(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage();

        $data = $request->validate([
            'brand_name' => ['required', 'string', 'max:120'],
            'product_type' => ['required', 'string', 'max:160'],
            'company_name' => ['nullable', 'string', 'max:160'],
            'website' => ['nullable', 'url:http,https', 'max:255'],
            'language' => ['required', Rule::in(['zh-CN', 'en'])],
            'model_id' => ['nullable', 'integer', Rule::exists('ai_models', 'id')->where('status', 'active')],
            'platforms' => ['nullable', 'array'],
            'platforms.*' => ['integer', Rule::in(array_keys(self::PLATFORMS))],
            'competitor_brands' => ['nullable', 'string', 'max:600'],
        ]);

        $competitors = collect(explode(',', (string) ($data['competitor_brands'] ?? '')))
            ->map(static fn (string $name): string => trim($name))
            ->filter()
            ->unique()
            ->take(8)
            ->values()
            ->all();

        $diagnosis = BrandDiagnosis::query()->create([
            'brand_name' => $data['brand_name'],
            'product_type' => $data['product_type'],
            'company_name' => $data['company_name'] ?? null,
            'website' => $data['website'] ?? null,
            'language' => $data['language'],
            'model_id' => $data['model_id'] ?? null,
            'platforms' => array_values(array_map('intval', $data['platforms'] ?? [])),
            'competitor_brands' => $competitors,
            'status' => BrandDiagnosis::STATUS_PENDING,
            'created_by' => $this->admin()->getKey(),
        ]);

        GenerateBrandDiagnosisJob::dispatch($diagnosis->getKey());

        return redirect()
            ->route('admin.brand-diagnoses.show', $diagnosis)
            ->with('status', '诊断任务已开始：4 个阶段依次生成，通常 5–12 分钟完成，可停留本页查看进度。');
    }

    public function show(BrandDiagnosis $diagnosis): View
    {
        $this->authorizeView($diagnosis);

        return view('admin.brand-diagnoses.show', [
            'diagnosis' => $diagnosis->loadMissing('model'),
            'canManage' => $this->admin()->canManageProtectedWorkflows(),
        ]);
    }

    public function report(BrandDiagnosis $diagnosis, BrandDiagnosisReportRenderer $renderer): Response
    {
        $this->authorizeView($diagnosis);

        return response($renderer->render($diagnosis), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public function status(BrandDiagnosis $diagnosis): JsonResponse
    {
        $this->authorizeView($diagnosis);

        return response()->json([
            'status' => $diagnosis->status,
            'progress' => $diagnosis->progress,
            'stage' => $diagnosis->stageLabel(),
            'error' => $diagnosis->error,
            'report_url' => $diagnosis->isCompleted()
                ? route('admin.brand-diagnoses.report', $diagnosis)
                : null,
        ]);
    }

    public function rerun(BrandDiagnosis $diagnosis): RedirectResponse
    {
        $this->authorizeView($diagnosis);
        $this->authorizeManage();

        if ($diagnosis->isRunning()) {
            return back()->withErrors(['rerun' => '任务正在生成中，请等待完成后再重新生成。']);
        }

        $diagnosis->resetForRerun();
        GenerateBrandDiagnosisJob::dispatch($diagnosis->getKey());

        return redirect()
            ->route('admin.brand-diagnoses.show', $diagnosis)
            ->with('status', '已重新提交生成任务。');
    }

    /** @return array<string,string> */
    private function statusOptions(): array
    {
        return [
            BrandDiagnosis::STATUS_PENDING => '排队中',
            BrandDiagnosis::STATUS_RUNNING => '生成中',
            BrandDiagnosis::STATUS_COMPLETED => '已完成',
            BrandDiagnosis::STATUS_FAILED => '失败',
        ];
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int,AiModel> */
    private function selectableModels()
    {
        return AiModel::query()
            ->active()
            ->orderByRaw('CASE WHEN owner_admin_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('id')
            ->get(['id', 'name', 'model_id']);
    }

    private function authorizeView(BrandDiagnosis $diagnosis): void
    {
        $admin = $this->admin();
        abort_unless(
            $admin->canManageProtectedWorkflows() || (int) $diagnosis->created_by === (int) $admin->getKey(),
            403,
        );
    }

    private function authorizeManage(): void
    {
        abort_unless($this->admin()->canManageProtectedWorkflows(), 403);
    }

    private function admin(): \App\Models\Admin
    {
        /** @var \App\Models\Admin $admin */
        $admin = Auth::guard('admin')->user();

        return $admin;
    }
}
