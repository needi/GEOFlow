<?php

namespace App\Services\GeoFlow;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\GeoAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class GeoActionDraftService
{
    public function __construct(private readonly GeoAccessPolicy $access) {}

    public function generate(GeoAction $action, Admin $admin): Article
    {
        if ((string) $action->status !== 'approved') {
            throw ValidationException::withMessages(['status' => '只有已批准的 GEO 行动才能生成草稿。']);
        }
        $project = $this->access->projects($admin)->whereKey($action->geo_project_id)->firstOrFail();
        if ($action->article_id) { return Article::query()->findOrFail($action->article_id); }
        $observation = $action->observation()->where('geo_project_id', $project->id)->firstOrFail();
        $payload = is_array($observation->raw_payload) ? $observation->raw_payload : [];
        $answer = trim((string) ($payload['answer'] ?? ''));
        if ($answer === '') { $answer = '待人工补充内容。'; }
        $sources = array_values(array_filter((array) ($payload['sources'] ?? []), fn ($source) => is_array($source) && filter_var($source['url'] ?? null, FILTER_VALIDATE_URL)));

        return DB::transaction(function () use ($action, $project, $observation, $answer, $sources, $payload): Article {
            $category = Category::query()->firstOrCreate(['slug' => 'geo-drafts'], ['name' => 'GEO 草稿']);
            $author = Author::query()->firstOrCreate(['name' => 'GEOFlow'], ['status' => 'active']);
            $slug = Str::slug($project->slug.'-'.$observation->query_text).'-'.Str::lower(Str::random(6));
            $article = Article::query()->create([
                'title' => $observation->query_text,
                'slug' => $slug,
                'excerpt' => Str::limit($answer, 200),
                'content' => "# {$observation->query_text}\n\n{$answer}",
                'category_id' => $category->id,
                'author_id' => $author->id,
                'original_keyword' => $observation->query_text,
                'keywords' => json_encode([$project->brand_name], JSON_UNESCAPED_UNICODE),
                'status' => 'draft',
                'review_status' => 'pending',
                'publication_intent' => 'hold',
                'is_ai_generated' => false,
                'ai_quality_required_at_creation' => true,
                'ai_quality_policy_version' => 1,
                'ai_quality_policy_snapshot' => ['source' => 'geo_action_draft', 'risk_gate' => 'manual_review_required'],
                'generation_evidence_snapshot' => ['query' => $observation->query_text, 'answer' => $answer, 'sources' => $sources, 'raw_payload' => $payload],
            ]);
            $action->forceFill(['article_id' => $article->id])->save();
            return $article;
        });
    }
}
