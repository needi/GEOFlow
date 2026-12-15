<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiModel;
use App\Models\Author;
use App\Models\Image;
use App\Models\ImageLibrary;
use App\Models\Keyword;
use App\Models\KeywordLibrary;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\SiteSetting;
use App\Models\Task;
use App\Models\Title;
use App\Models\TitleLibrary;
use App\Support\AdminWeb;
use App\Support\GeoFlow\GeoProjectContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * 素材管理首页控制器。
 */
class MaterialsController extends Controller
{
    /**
     * 展示素材管理总览页。
     */
    public function index(Request $request): View
    {
        $project = GeoProjectContext::selected($request);
        $knowledgeAvailable = $project !== null && $project->hostedSite()->exists();
        if ($project !== null) {
            $request->session()->put('geo_project_id', $project->id);
        }
        return view('admin.materials.index', [
            'pageTitle' => __('admin.materials.page_title'),
            'activeMenu' => 'materials',
            'adminSiteName' => AdminWeb::siteName(),
            'canManageProtectedWorkflows' => auth('admin')->user()?->canManageProtectedWorkflows() === true,
            'project' => $project,
            'knowledgeAvailable' => $knowledgeAvailable,
            'knowledgeProjectParams' => $project === null ? [] : ['project_id' => $project->id],
            'stats' => $this->loadStats($knowledgeAvailable ? $project->id : null),
        ]);
    }

    /**
     * 加载素材管理统计数据。
     *
     * @return array{
     *     keyword_libraries:int,
     *     total_keywords:int,
     *     title_libraries:int,
     *     total_titles:int,
     *     image_libraries:int,
     *     total_images:int,
     *     knowledge_bases:int,
     *     knowledge_chunks:int,
     *     vectorized_chunks:int,
     *     unvectorized_chunks:int,
     *     knowledge_usage_count:int,
     *     active_embedding_models:int,
     *     default_embedding_model:string,
     *     chunk_strategy:string,
     *     latest_knowledge_updated_at:string,
     *     metadata_ready_count:int,
     *     reviewed_knowledge_bases:int,
     *     high_risk_pending_count:int,
     *     authors:int
     * }
     */
    private function loadStats(?int $projectId): array
    {
        $bases = KnowledgeBase::query()->where('geo_project_id', $projectId);
        if ($projectId === null) {
            $bases->whereRaw('1 = 0');
        }
        $chunks = KnowledgeChunk::query()->whereIn('knowledge_base_id', (clone $bases)->select('id'));
        $knowledgeChunks = $chunks->count();
        $vectorizedChunks = (clone $chunks)
            ->whereNotNull('embedding_model_id')
            ->where('embedding_dimensions', '>', 0)
            ->count();
        $defaultEmbeddingModelId = (int) (SiteSetting::query()
            ->where('setting_key', 'default_embedding_model_id')
            ->value('setting_value') ?? 0);
        $defaultEmbeddingModel = $defaultEmbeddingModelId > 0
            ? (string) (AiModel::query()
                ->whereKey($defaultEmbeddingModelId)
                ->where('status', 'active')
                ->whereRaw("COALESCE(NULLIF(model_type, ''), 'chat') = 'embedding'")
                ->value('name') ?? '')
            : '';
        $chunkStrategy = (string) (SiteSetting::query()
            ->where('setting_key', 'knowledge_chunk_strategy')
            ->value('setting_value') ?? 'rule');
        $latestKnowledgeUpdatedAt = $this->latestKnowledgeUpdatedAt(clone $bases, clone $chunks);

        return [
            'keyword_libraries' => KeywordLibrary::query()->count(),
            'total_keywords' => Keyword::query()->count(),
            'title_libraries' => TitleLibrary::query()->count(),
            'total_titles' => Title::query()->count(),
            'image_libraries' => ImageLibrary::query()->count(),
            'total_images' => Image::query()->count(),
            'knowledge_bases' => $bases->count(),
            'knowledge_chunks' => $knowledgeChunks,
            'vectorized_chunks' => $vectorizedChunks,
            'unvectorized_chunks' => max(0, $knowledgeChunks - $vectorizedChunks),
            'knowledge_usage_count' => $projectId === null ? 0 : $this->knowledgeUsageTaskCount($projectId, clone $bases),
            'active_embedding_models' => AiModel::query()
                ->where('status', 'active')
                ->whereRaw("COALESCE(NULLIF(model_type, ''), 'chat') = 'embedding'")
                ->count(),
            'default_embedding_model' => $defaultEmbeddingModel,
            'chunk_strategy' => in_array($chunkStrategy, ['rule', 'auto', 'semantic_llm'], true) ? $chunkStrategy : 'rule',
            'latest_knowledge_updated_at' => $latestKnowledgeUpdatedAt,
            'metadata_ready_count' => $this->knowledgeMetadataReadyCount(clone $bases),
            'reviewed_knowledge_bases' => $this->reviewedKnowledgeBaseCount(clone $bases),
            'high_risk_pending_count' => $this->highRiskPendingKnowledgeBaseCount(clone $bases),
            'authors' => Author::query()->count(),
        ];
    }

    private function knowledgeMetadataReadyCount(Builder $bases): int
    {
        $columns = array_values(array_filter(
            ['source_name', 'source_url', 'business_line'],
            static fn (string $column): bool => Schema::hasColumn('knowledge_bases', $column)
        ));
        if ($columns === []) {
            return 0;
        }

        return $bases->where(function ($query) use ($columns): void {
                foreach ($columns as $column) {
                    $query->orWhere(function ($inner) use ($column): void {
                        $inner->whereNotNull($column)->where($column, '<>', '');
                    });
                }
            })
            ->count();
    }

    private function knowledgeUsageTaskCount(int $projectId, Builder $bases): int
    {
        return Task::query()->where('geo_project_id', $projectId)
            ->where(function (Builder $tasks) use ($bases): void {
                $tasks->whereIn('knowledge_base_id', (clone $bases)->select('id'));
                if (Schema::hasTable('task_knowledge_bases')) {
                    $tasks->orWhereIn('id', DB::table('task_knowledge_bases')->select('task_id')
                        ->whereIn('knowledge_base_id', (clone $bases)->select('id')));
                }
            })->count();
    }

    private function reviewedKnowledgeBaseCount(Builder $bases): int
    {
        if (! Schema::hasColumn('knowledge_bases', 'review_status')) {
            return 0;
        }

        return $bases->where('review_status', 'reviewed')
            ->count();
    }

    private function highRiskPendingKnowledgeBaseCount(Builder $bases): int
    {
        if (! Schema::hasColumn('knowledge_bases', 'risk_level') || ! Schema::hasColumn('knowledge_bases', 'review_status')) {
            return 0;
        }

        return $bases->where('risk_level', 'high')
            ->where(function ($query): void {
                $query
                    ->whereNull('review_status')
                    ->orWhere('review_status', '<>', 'reviewed');
            })
            ->count();
    }

    private function latestKnowledgeUpdatedAt(Builder $bases, Builder $chunks): string
    {
        $timestamps = array_filter([
            $bases->max('updated_at'),
            $chunks->max('updated_at'),
        ]);

        if ($timestamps === []) {
            return '';
        }

        return Carbon::parse(max($timestamps))->format('Y-m-d H:i');
    }
}
