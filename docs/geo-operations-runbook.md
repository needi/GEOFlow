# GEO 运营闭环

本目录新增的 GEO 运营层把现有 GEOFlow 能力串成以下闭环：

1. **项目与实体**：建立品牌、别名、目标地区、目标域名。
2. **查询集**：按品牌认知、方案比较、问题解决、商业意图维护问题集合。
3. **信源目标**：记录域名、权威等级、来源类型、允许分发渠道和选择理由。
4. **观测**：复用 `ai_visibility_runs` 的模型/搜索结果，写入品牌提及、引用数量、品牌引用位次、信源权威等级。
5. **评分**：品牌提及 35 分、引用覆盖 30 分、前三引用位 20 分、信源权威 15 分，总分 100。
6. **行动**：低分不会直接自动发稿，生成可审计的补答疑页、证据文章、刷新信源、重新观测任务。
7. **内容与分发**：行动项再关联现有文章质检、人工审核、分发队列和手工发布模块。
8. **回测**：下一轮观测关联旧行动项，比较分数、引用位次和引用域名变化。

## 第二阶段：真实 AI 可见度采样

先用 1 条查询做 dry-run；该命令仍会创建 AI 可见度 run 并消耗模型额度，但不写 GEO 查询集、查询、观测、信源目标或行动项：

```bash
docker exec geoflow-app php artisan geoflow:geo:collect pingyi-supply "平邑县农产品供应链服务商有哪些" --dry-run
```

确认 provider 有返回、评分和行动内容合理后，再正式同步：

```bash
docker exec geoflow-app php artisan geoflow:geo:collect pingyi-supply "平邑县农产品供应链服务商有哪些"
```

正式同步会：

- 复用现有 AI 可见度 provider，不重复实现模型调用
- 将查询保存到 `geo_query_sets/default` 和 `geo_queries`
- 将回答中的引用 URL 保存为 `geo_source_targets`
- 新发现域名默认标记为 `unknown`，并写入“需人工审核”理由
- 将 run/source 归一化到 `geo_observations`
- 按评分器生成 `geo_actions`
- 不会自动向外部媒体发布内容

扩大到 3 条查询（仅限已批准的固定查询集；下面旧示例中的价格查询不在当前 allowlist，不能直接执行）：

当前固定 cohort 在 `GeoFlowCollectGeoVisibilityCommand::cohort()` 中维护。未知查询与重复查询会拒绝；按预算和逐步批准执行，不要盲目批量采集。

每次正式采样后检查：

```bash
docker exec geoflow-app php artisan tinker --execute='dump(["observations" => App\\Models\\GeoObservation::where("geo_project_id", 1)->count(), "sources" => App\\Models\\GeoSourceTarget::where("geo_project_id", 1)->count(), "actions" => App\\Models\\GeoAction::where("geo_project_id", 1)->where("status", "planned")->count()]);'
```


## 运行

在 GEOFlow 应用容器中：

```bash
php artisan migrate --force
php artisan geoflow:geo:schema
php artisan geoflow:geo:project "平邑农产品供应链" "平邑县农产品供应链" --slug=pingyi-supply --domain=https://example.com
php artisan geoflow:geo:plan pingyi-supply examples/geo-observations.json --dry-run
php artisan geoflow:geo:plan pingyi-supply examples/geo-observations.json
```

`--dry-run` 只打印评分和行动，不写入数据库。正式写入前必须完成 AI 质检和人工审核；发布凭据仍通过现有加密渠道管理，不写入 JSON、日志或 Git。

## 定时复测、预算与停机（GEO schema v3）

调度器（`geoflow-scheduler`，`php artisan schedule:work`）每分钟触发 `geoflow:geo:schedule`，按项目计划决定是否采样。所有拒绝都发生在模型调用之前。

数据模型：

- `geo_projects.collection_*`：间隔、下次采样时间、连续失败计数与上限、每日/每月周期预算、停机时间与原因。
- `geo_projects.trend_*`：基线分、退化阈值、连续低于基线次数、告警时间。
- `geo_collection_cycles`：一次采样周期一行（trigger/status/查询数/失败数/观测数/模型调用数/均分/趋势/错误摘要）。
- `geo_observations.geo_collection_cycle_id`：观测挂周期，趋势只算本周期，新旧 run 不混算。

配置与运维（容器内）：

```bash
php artisan geoflow:geo:settings                       # 列出全部项目的计划/预算/停机/趋势状态
php artisan geoflow:geo:settings pingyi-supply --interval=1440 --daily-budget=4 --monthly-budget=100
php artisan geoflow:geo:settings pingyi-supply --baseline=62 --threshold=5      # 重新定标趋势
php artisan geoflow:geo:settings pingyi-supply --pause --reason="客户暂停投放"    # 一键停机
php artisan geoflow:geo:settings pingyi-supply --resume                         # 恢复并清零连续失败
php artisan geoflow:geo:settings pingyi-supply --run-now                        # 立即跑一次（预算/停机仍生效）
```

准入顺序与拒绝原因（命令输出里直接可见）：`project_inactive` → `paused` → `not_scheduled` → `failure_limit` → `not_due`（可 `--force` 绕过）→ `daily_budget` → `monthly_budget`。

规则：

- 预算口径是**采样周期数**（不是 token），每次运行无论成败都占一个周期额度；触顶拒绝执行且不新建周期。
- 周期内一个观测都没采到才算「连续失败」；达到 `collection_max_failures`（默认 3）自动停机并写原因，需人工 `--resume`。
- 趋势基线固定不自动漂移：首个成功周期自动定标；之后仅当均分低于 `基线 - 阈值` 时累加，连续 3 个周期才写 `trend_alerted_at` 并打 `GEO 可见度趋势告警` 日志。
- 进程中断留下的 `running` 周期超过 30 分钟会在下次调度时自动标记 failed（不误杀未超时周期），避免预算与趋势被僵尸周期卡住。
- 采样只写观测与周期记录；不自动发稿，发布仍走文章质检与人工审核。

排障：

```bash
docker exec geoflow-app php artisan geoflow:geo:settings --json
docker exec geoflow-app php artisan schedule:list | grep geoflow:geo:schedule
docker logs --tail 50 geoflow-scheduler
```

## 信源权威分级与评分版本（#6）

规则文件 `config/geo_authority.php`，判定服务 `GeoAuthorityTierResolver`。顺序固定，先命中先返回：

1. 项目信源清单（`geo_source_targets` 里人工审过的 high/medium/low）→ 依据 `project_target`
2. 顶级域后缀（`gov.cn`/`gov`/`edu.cn`/`ac.cn` 等）→ `tld`
3. 行业媒体（人民网、新华网、36氪等）→ `industry_media`
4. 行业垂直平台（1688、hc360、食品伙伴网等）→ `vertical_platform`
5. 自媒体 / UGC（微博、知乎、小红书、抖音等）→ `self_media`，等级 low
6. 其余一律 `unknown`：**没有证据不升级、不降级、不猜**

等级对评分的影响（`GeoStrategyPlanner::SCORE_VERSION = v2`）：

| 等级 | source_authority |
| --- | --- |
| high | 15 |
| medium | 8 |
| low / unknown | 0 |

落库与追溯：

- 每条观测的 `score_version` 记录当时口径；旧观测保持原版本，**不重算**。
- 观测 `raw_payload.sources[*]` 带 `authority_level`、`authority_basis`、`authority_evidence`，后台来源列表会显示「等级/依据」。
- 供应商自己给了等级但规则没命中时，保留供应商标注，`authority_basis = provider`。
- 评分版本不同（v1 vs v2）的两条观测，`geoflow:geo:diff` 判定为不可比并给出「评分版本不同」，不输出分数差。

加新站点：优先在后台把域名加进项目信源清单并人工定级；只新增通用后缀/媒体才改 `config/geo_authority.php`。

## 同 prompt 复测 diff（#7）

`geoflow:geo:diff` 把同一查询的相邻两次观测放在一起比，输出分数差、提及变化、引用增减、来源 URL 与域名进出。

```bash
php artisan geoflow:geo:diff                                  # 全部项目最近 20 对相邻观测
php artisan geoflow:geo:diff --project=pingyi-supply           # 限定项目
php artisan geoflow:geo:diff --query=供应链服务商               # 限定查询（LIKE 匹配）
php artisan geoflow:geo:diff --from=12 --to=18                 # 精确对比两次观测
php artisan geoflow:geo:diff --json                            # 结构化输出，供后台/脚本使用
```

口径（重要）：

- 只有 **同一 query + provider + model + prompt** 才认为可比；任一项不同就只列原因、不给分数差，`--from/--to` 模式下退出码为 1，方便脚本拦截。
- 来源取自观测的 `raw_payload.sources`（URL 小写后比较），新增/丢失按 URL 计，域名进出按域名计。
- 趋势只看分数；diff 只看相邻两次，两者互补，不要用 diff 推断趋势。
- 判定：`score_delta > 0` → improved，`< 0` → regressed，`= 0` → unchanged；`brand_mentioned` 变化单独用 `mention_changed` 标记。

## 成本 / 额度按项目统计（#9）

```bash
php artisan geoflow:geo:usage                      # 全部项目最近 30 天
php artisan geoflow:geo:usage --project=pingyi-supply --days=7
php artisan geoflow:geo:usage --query=供应链         # 只看包含该文本的查询
php artisan geoflow:geo:usage --json                # 结构化，供后台/对账脚本使用
```

输出：项目 / 查询 / 引擎 / 调用 / 成功 / 失败 / 输入 token / 输出 token / 估算费用，末行是合计与口径。

口径（写死这四条，避免拿估算当账单）：

- **时间窗**按 `ai_visibility_runs.created_at` 过滤，`--days` 默认 30。
- **归属**：有观测的调用按观测所属项目；没有观测的（多为失败调用）按 keyword 匹配项目查询集；同一 keyword 被多个项目使用时各自计入。
- **token**：优先取供应商返回的 `usage_json`（`prompt_tokens`/`completion_tokens`）；缺失时按字符数 ÷ 1.5 估算，合计行会给出「N 次为估算」。
- **费用**：按 `config/geo_pricing.php` 的单价（元/千 token）估算；换价只改配置，`default` 兜底未列出的引擎。

对账建议：先跑 `--days=7 --json`，把某个项目的 `calls` 与供应商后台的请求数对比，误差应主要来自「同一 keyword 多项目」与估算 token 两项。

## 竞品 share-of-voice（#8）

```bash
php artisan geoflow:geo:competitors pingyi-supply --add=竞品A,竞品B   # 维护竞品清单
php artisan geoflow:geo:competitors pingyi-supply --clear             # 清空（只统计品牌自身）
php artisan geoflow:geo:sov --project=pingyi-supply --days=30
php artisan geoflow:geo:sov --project=pingyi-supply --query=供应链 --json
```

输出：按引擎一行（样本 / 品牌提及 / 品牌占比 / 各竞品占比），末行合计，后面跟口径。

口径：

- **一条观测 = 一次模型回答**；占比 = 提及样本数 ÷ 样本数，不按 token、位置或权重加权。
- 竞品提及在观测落库时统计：扫描回答正文与来源标题，命中次数存进 `raw_payload.competitors`。
- **v5 之前的旧观测没有竞品字段**：计入样本分母（用于品牌占比），但不当作「竞品未提及」，覆盖率会写 `N/M`。
- 竞品清单是项目级人工配置（`geo_projects.competitor_brands`），改了只影响新观测，历史不回填；要回填得重跑采样。
- 样本量低于 10 条时占比波动大，别直接拿去汇报；先用 `--days` 拉长窗口。

## 远程写权限与审计（#10）

三个动作三把钥匙，Token 在后台「API Token」页签发时勾选：

| scope | 能做什么 | 接口 |
| --- | --- | --- |
| `geo:observations:read` | 读观测列表 | `GET /api/v1/geo/projects/{slug}/observations` |
| `geo:actions:write` | 改行动状态 | `PATCH /api/v1/geo/actions/{id}/status` |
| `geo:drafts:write` | 由已批准行动生成草稿（落 Article） | `POST /api/v1/geo/actions/{id}/draft` |

```bash
curl -s -H "Authorization: Bearer $TOKEN" \
  "$BASE/api/v1/geo/projects/pingyi-supply/observations?limit=20"
curl -s -X PATCH -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"status":"done","note":"已手工推进"}' "$BASE/api/v1/geo/actions/12/status"
```

规则：

- 只授予 `status=active` 账号；`geo:observations:read` 与 `geo:actions:write` 允许 admin / super_admin，`geo:drafts:write` 仅 super_admin。editor 等角色即使勾选也会在签发阶段被拒绝（`GeoApiScopePolicy::allows` 兜底）。
- 归属隔离沿用 `GeoAccessPolicy`：看不到的项目或行动一律 **404**，不区分「不存在」和「无权限」，避免探测。
- 写操作幂等：重复 PATCH 同一状态返回 `changed:false`；已有草稿再次 POST 返回同一 `article_id` 且 `created:false`。
- 草稿只接受 `status=approved` 的行动，否则 409 `invalid_state`；生成的 Article 为 `draft` + `review_status=pending`（人工复核后才能发布）。

审计：每个带 `geo:*` scope 的请求都写一行 `geo_api_audits`（`request_id`/`scope`/`method`/`path`/`project_id`/`token_id`/`admin_id`/`outcome`/`http_status`）。拒绝请求的 `outcome=denied`，其 `request_id` 与响应体 `meta.request_id`、响应头 `X-Request-Id` 三者一致——对外报「这条被拒了」时直接给请求号即可对账。

```sql
-- 最近 50 条被拒的远程写
SELECT request_id, scope, method, path, admin_id, http_status, created_at
FROM geo_api_audits WHERE outcome='denied' ORDER BY id DESC LIMIT 50;
```

红线不变：不给常驻进程 Docker socket；远程写只经这三个接口，执行器仍是独立容器 + 普通用户 + 固定动作。

## 生产接线顺序

- 每日：查询集采样，写入 `geo_observations`。
- 每周：按 `geo_actions.priority` 处理高优先级行动，生成文章或更新知识库。
- 发布前：沿用文章风险扫描、AI 质量门和人工审核。
- 发布后：回查目标 URL、HTTP 状态、canonical、页面可抓取性和新一轮 AI 引用。
- 复盘：只比较同查询、同地区、同 provider 的观测，避免跨口径误判。

## 安全边界

- 不自动绕过平台验证码、风控或登录保护。
- 不把“被搜索到”当成“被 AI 引用”。必须有答案文本或 citation 证据。
- 不以单次模型回答下结论，至少保留 provider、模型、查询、时间和原始响应摘要。
- 不用虚假媒体、伪造引用、关键词堆砌和批量同质稿替代真实实体、事实和可核查来源。
