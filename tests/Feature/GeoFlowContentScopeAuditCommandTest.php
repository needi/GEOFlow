<?php

namespace Tests\Feature;

use App\Models\DistributionChannel;
use App\Models\GeoProject;
use App\Models\HostedSiteProfile;
use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class GeoFlowContentScopeAuditCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_reports_candidates_without_backfilling_content(): void
    {
        $project = GeoProject::query()->create([
            'name' => 'Audit project', 'slug' => 'audit-project', 'brand_name' => 'Audit brand',
        ]);
        DistributionChannel::query()->create([
            'name' => 'ID offset site', 'domain' => 'offset.example.test', 'endpoint_url' => 'https://offset.example.test',
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE, 'front_mode' => 'rewrite',
            'site_settings' => [], 'channel_config' => [], 'status' => 'paused',
        ]);
        $channel = DistributionChannel::query()->create([
            'name' => 'Audit site', 'domain' => 'audit.example.test', 'endpoint_url' => 'https://audit.example.test',
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE, 'front_mode' => 'rewrite',
            'site_settings' => [], 'channel_config' => [], 'status' => 'paused',
        ]);
        $site = HostedSiteProfile::query()->create([
            'distribution_channel_id' => $channel->id, 'geo_project_id' => $project->id,
            'hostname' => 'audit.example.test', 'root_domain' => 'audit.example.test',
        ]);
        $this->assertNotSame((int) $site->id, (int) $channel->id);
        DB::table('tasks')->insert([
            ['name' => 'Hosted task', 'target_site_key' => 'hosted:'.$channel->id, 'status' => 'paused'],
            ['name' => 'Primary task', 'target_site_key' => 'primary', 'status' => 'paused'],
        ]);
        $topic = \App\Models\Topic::factory()->create();
        $topic->forceFill(['site_key' => 'hosted:'.$channel->id])->save();

        $this->assertSame(0, Artisan::call('geoflow:content-scope:audit', ['--json' => true]));
        $output = json_decode(Artisan::output(), true);
        $this->assertSame('read_only', $output['mode']);
        $this->assertTrue($output['hosted_project_binding_available']);
        $this->assertSame('project_binding', $output['hosted_candidate_resolution']);
        $this->assertArrayNotHasKey('unassigned_samples', $output['tables']['articles']);
        $this->assertSame($project->slug, $output['tables']['tasks']['site_candidates'][0]['candidate_projects'][0]['slug']);
        $this->assertTrue($output['tables']['tasks']['site_candidates'][0]['unique_candidate']);
        $this->assertSame(0, $output['backfilled']);

        $this->assertDatabaseHas('tasks', ['name' => 'Hosted task', 'geo_project_id' => null]);
        $this->assertDatabaseHas('tasks', ['name' => 'Primary task', 'geo_project_id' => null]);
        $this->assertDatabaseHas('topics', ['id' => $topic->id, 'geo_project_id' => null]);
    }

    public function test_audit_counts_legacy_tables_before_project_scope_migration(): void
    {
        DB::statement('DROP INDEX hosted_site_profiles_geo_project_id_index');
        Schema::table('hosted_site_profiles', fn ($table) => $table->dropColumn('geo_project_id'));
        foreach (['articles', 'tasks', 'topics', 'knowledge_bases'] as $tableName) {
            DB::statement('DROP INDEX '.$tableName.'_geo_project_id_index');
            Schema::table($tableName, fn ($table) => $table->dropColumn('geo_project_id'));
        }

        DB::table('tasks')->insert([
            ['name' => 'Legacy hosted', 'target_site_key' => 'hosted:42', 'status' => 'paused'],
            ['name' => 'Legacy primary', 'target_site_key' => 'primary', 'status' => 'paused'],
        ]);

        $this->assertSame(0, Artisan::call('geoflow:content-scope:audit', ['--json' => true]));
        $output = json_decode(Artisan::output(), true);

        $this->assertSame(2, $output['tables']['tasks']['total']);
        $this->assertFalse($output['hosted_project_binding_available']);
        $this->assertSame('unavailable_before_scope_migration', $output['hosted_candidate_resolution']);
        $this->assertSame(2, $output['tables']['tasks']['unassigned']);
        $this->assertCount(2, $output['tables']['tasks']['site_candidates']);
        $this->assertSame(0, $output['backfilled']);
    }

    public function test_knowledge_base_candidates_remain_indirect_and_can_show_multiple_projects(): void
    {
        $first = GeoProject::query()->create(['name' => 'First', 'slug' => 'first', 'brand_name' => 'First']);
        $second = GeoProject::query()->create(['name' => 'Second', 'slug' => 'second', 'brand_name' => 'Second']);
        $knowledgeBaseId = DB::table('knowledge_bases')->insertGetId([
            'name' => 'Shared legacy base', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $taskIds = [];
        foreach ([$first, $second] as $project) {
            $taskIds[] = DB::table('tasks')->insertGetId([
                'name' => 'Task '.$project->slug, 'status' => 'paused', 'geo_project_id' => $project->id,
            ]);
        }
        foreach ($taskIds as $taskId) {
            DB::table('task_knowledge_bases')->insert([
                'task_id' => $taskId, 'knowledge_base_id' => $knowledgeBaseId,
                'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertSame(0, Artisan::call('geoflow:content-scope:audit', ['--json' => true]));
        $output = json_decode(Artisan::output(), true);
        $knowledgeBase = $output['tables']['knowledge_bases'];

        $this->assertTrue($knowledgeBase['task_project_candidates_are_indirect']);
        $this->assertCount(2, $knowledgeBase['task_project_candidates']);
        $this->assertSame([$first->id, $second->id], array_column($knowledgeBase['task_project_candidates'], 'project_id'));
        $this->assertSame(0, $output['backfilled']);
        $this->assertDatabaseHas('knowledge_bases', ['id' => $knowledgeBaseId, 'geo_project_id' => null]);
    }

    public function test_audit_stops_with_actionable_message_when_geo_schema_is_missing(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('geo_projects')->andReturn(false);

        $this->assertSame(1, Artisan::call('geoflow:content-scope:audit', ['--json' => true]));
        $this->assertStringContainsString('geo_projects 表不存在', Artisan::output());
    }

    public function test_samples_option_returns_limited_metadata_without_article_or_knowledge_body(): void
    {
        $category = \App\Models\Category::query()->create(['name' => 'sample-category', 'slug' => 'sample-category']);
        $author = \App\Models\Author::query()->create(['name' => 'sample-author']);
        Article::query()->create([
            'title' => 'Sample article', 'slug' => 'sample-article', 'content' => 'must not be returned',
            'category_id' => $category->id, 'author_id' => $author->id,
        ]);
        \App\Models\KnowledgeBase::query()->create(['name' => 'Sample knowledge', 'content' => 'must not be returned']);

        $this->assertSame(0, Artisan::call('geoflow:content-scope:audit', ['--json' => true, '--samples' => true]));
        $output = json_decode(Artisan::output(), true);

        $article = $output['tables']['articles']['unassigned_samples'][0];
        $knowledgeBase = $output['tables']['knowledge_bases']['unassigned_samples'][0];
        $this->assertSame(['id', 'title', 'category_id', 'category_name', 'task_id', 'created_at'], array_keys($article));
        $this->assertSame(['id', 'name', 'used_task_count', 'usage_count', 'created_at'], array_keys($knowledgeBase));
        $this->assertArrayNotHasKey('content', $article);
        $this->assertArrayNotHasKey('content', $knowledgeBase);
    }
}