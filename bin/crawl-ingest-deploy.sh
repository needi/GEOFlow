#!/usr/bin/env bash
set -Eeuo pipefail

# 在宿主机项目目录执行；本地 compose 使用 geoflow-app/geoflow-postgres。
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP="$ROOT/backups/crawl-ingest/$STAMP"
APP_CT=geoflow-app
DB_CT=geoflow-postgres
DB_NAME="$(grep -E '^DB_DATABASE=' .env | cut -d= -f2- | tr -d '\"' || true)"
DB_USER="$(grep -E '^DB_USERNAME=' .env | cut -d= -f2- | tr -d '\"' || true)"
DB_NAME="${DB_NAME:-geo_flow}"
DB_USER="${DB_USER:-geo_user}"
step() { printf '\n=== %s ===\n' "$*"; }
die() { printf '\n[失败] %s\n' "$*" >&2; exit 1; }

step '0/9 预检'
command -v docker >/dev/null || die '未找到 Docker' 'systemctl status docker'
docker compose version >/dev/null 2>&1 || die '缺少 Docker Compose 插件' 'docker compose version'
grep -q '^APP_URL=https://geo.skyeah.cn' .env || die '.env 的 APP_URL 不是 https://geo.skyeah.cn' 'grep APP_URL .env'
PORT="$(grep -E '^APP_PORT=' .env | cut -d= -f2 || true)"
PORT="${PORT:-18080}"
if ss -ltn 2>/dev/null | grep -qE ":${PORT}\\b"; then
  if docker inspect geoflow-web >/dev/null 2>&1 \
    && docker inspect -f '{{range $p, $bindings := .NetworkSettings.Ports}}{{range $bindings}}{{.HostPort}}{{"\n"}}{{end}}{{end}}' geoflow-web | grep -qx "$PORT"; then
    printf '端口 %s 已由现有 geoflow-web 占用，允许原地升级\n' "$PORT"
  else
    ss -ltnp 2>/dev/null | grep -E ":${PORT}\\b" || true
    die "端口 $PORT 已被其他进程占用" "ss -ltnp | grep :$PORT"
  fi
fi
ADMIN_PATH="$(grep -E '^ADMIN_BASE_PATH=' .env | cut -d= -f2- | tr -d '\"' || true)"
ADMIN_PATH="${ADMIN_PATH:-geo_admin}"
[[ "$ADMIN_PATH" =~ ^[A-Za-z0-9_-]+$ ]] || die 'ADMIN_BASE_PATH 格式无效' 'grep ADMIN_BASE_PATH .env'
docker inspect "$DB_CT" >/dev/null 2>&1 || die "缺少容器 $DB_CT；先确认数据库服务"
for f in app/Services/GeoFlow/NginxAccessLogParser.php app/Services/GeoFlow/CrawlLogIngestor.php app/Console/Commands/GeoFlowCrawlIngestCommand.php database/migrations/2026_11_25_000000_install_geo_crawl_logs.php; do
  [[ -f "$ROOT/$f" ]] || die "缺少代码文件 $ROOT/$f"
done
mkdir -p "$BACKUP" "$ROOT/docker-data/nginx-logs" || die "宿主目录不可写：$ROOT；请检查属主/权限后重跑"
[[ -w "$ROOT/docker-data/nginx-logs" ]] || die "日志目录不可写：$ROOT/docker-data/nginx-logs"
cp -a docker-compose.yml docker-compose.override.yml docker/nginx/local.conf "$BACKUP/"
printf '数据库备份目录：%s\n' "$BACKUP"

step '1/9 检查 PostgreSQL 健康状态'
DB_STATE="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}no-healthcheck{{end}}' "$DB_CT")"
[[ "$DB_STATE" == healthy ]] || die "PostgreSQL 状态为 $DB_STATE" "docker compose logs --tail=80 postgres"

step '2/9 PostgreSQL 自定义格式备份并校验'
docker exec "$DB_CT" pg_dump -Fc -U "$DB_USER" -d "$DB_NAME" > "$BACKUP/geo_flow.dump"
test -s "$BACKUP/geo_flow.dump" || die 'pg_dump 结果为空'
docker exec -i "$DB_CT" pg_restore --list < "$BACKUP/geo_flow.dump" >/dev/null 2>&1 || die '数据库备份格式/完整性校验失败'

step '3/9 运行标准项目部署流程（构建、init、assets、app/reverb/web）'
bash "$ROOT/deploy-geoflow.sh" || die '标准部署流程失败；服务未进入专项验收' "docker compose ps; docker compose logs --tail=100 app web init assets"

step '4/9 重建 web 和 scheduler 以加载新 nginx 配置与源码镜像'
docker compose up -d --no-deps --force-recreate web scheduler || die 'web/scheduler 重建失败' 'docker compose ps; docker compose logs --tail=100 web scheduler'
docker exec geoflow-web nginx -t || die 'nginx 配置校验失败' 'docker compose logs --tail=100 web'
docker inspect -f '{{.Config.Image}}' geoflow-scheduler | grep -qx 'geoflow-app:latest' || die 'scheduler 未使用新构建镜像' 'docker inspect geoflow-scheduler --format "{{.Config.Image}}"'
docker inspect -f '{{.State.Running}}' geoflow-scheduler | grep -qx true || die 'scheduler 重建后未运行' 'docker compose logs --tail=100 scheduler'

step '5/9 安装 GEO schema 并核对版本'
docker exec "$APP_CT" php artisan geoflow:geo:schema
docker exec "$APP_CT" php artisan geoflow:geo:schema --status | tee "$BACKUP/schema-status.txt"
TARGET="$(sed -n 's/.*target version: *//p' "$BACKUP/schema-status.txt" | tr -d '[:space:]')"
INSTALLED="$(sed -n 's/.*installed version: *//p' "$BACKUP/schema-status.txt" | tr -d '[:space:]')"
[[ -n "$TARGET" && "$INSTALLED" == "$TARGET" ]] || die "schema 版本不匹配 target=$TARGET installed=$INSTALLED"

step '6/9 容器内运行 GEO 回归'
FILTER='GeoFlowCrawlIngestTest|GeoFlowGeoIsolationTest|GeoCollectionScheduleTest'
docker exec "$APP_CT" php vendor/bin/phpunit --do-not-cache-result --filter "$FILTER" || die 'GEO 回归失败；检查 PHPUnit 输出'

step '7/9 检查 scheduler 和 nginx 配置'
if ! docker inspect -f '{{.State.Running}}' geoflow-scheduler 2>/dev/null | grep -qx true; then
  docker compose up -d --no-deps scheduler || die 'scheduler 启动失败' 'docker compose logs --tail=100 scheduler'
fi
docker exec "$APP_CT" php artisan schedule:list | tee "$BACKUP/schedule-list.txt"
grep -q 'geoflow:geo:crawl-ingest' "$BACKUP/schedule-list.txt" || die '未发现 crawl-ingest 定时任务'
docker exec geoflow-scheduler test -r /var/www/html/docker-data/nginx-logs || die 'scheduler 无权读取 crawl log 目录'
docker exec "$APP_CT" php artisan geoflow:geo:crawl-ingest --json
docker exec "$DB_CT" pg_isready -U "$DB_USER" -d "$DB_NAME" >/dev/null || die '数据库健康检查失败'

step '8/9 HTTP 冒烟测试'
PORT="$(grep -E '^APP_PORT=' .env | cut -d= -f2 || true)"
PORT="${PORT:-18080}"
CODE=000
for _ in $(seq 1 40); do
  CODE="$(curl -sS -o /dev/null -w '%{http_code}' -H 'Host: geo.skyeah.cn' "http://127.0.0.1:$PORT/up" || true)"
  [[ "$CODE" == 200 ]] && break
  sleep 3
done
[[ "$CODE" == 200 ]] || die "健康端点返回 HTTP $CODE" 'docker compose logs --tail=100 app web'
LOGIN_CODE="$(curl -sS -o /dev/null -w '%{http_code}' -H 'Host: geo.skyeah.cn' "http://127.0.0.1:$PORT/$ADMIN_PATH/login" || true)"
printf 'health=/up HTTP %s; admin login HTTP %s\n' "$CODE" "$LOGIN_CODE"
[[ "$LOGIN_CODE" =~ ^(200|302)$ ]] || die "后台登录入口返回 HTTP $LOGIN_CODE"

step '9/9 最终状态'
docker compose ps
printf '\n专项验收通过。备份：%s/geo_flow.dump\n' "$BACKUP"


