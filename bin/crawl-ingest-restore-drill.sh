#!/usr/bin/env bash
set -Eeuo pipefail

# Restore the newest crawl-ingest dump into a disposable PostgreSQL container.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [[ $# -gt 1 ]]; then
  printf '用法：bash bin/crawl-ingest-restore-drill.sh [备份文件]\n' >&2
  exit 2
fi
if [[ $# -eq 1 ]]; then
  DUMP="$1"
else
  shopt -s nullglob
  DUMPS=("$ROOT"/backups/crawl-ingest/*/geo_flow.dump)
  shopt -u nullglob
  ((${#DUMPS[@]} > 0)) || { printf '没有找到 crawl-ingest 数据库备份\n' >&2; exit 1; }
  DUMP="${DUMPS[-1]}"
fi
[[ -f "$DUMP" && -s "$DUMP" ]] || { printf '备份文件不存在或为空：%s\n' "$DUMP" >&2; exit 1; }
command -v docker >/dev/null || { printf '未找到 Docker\n' >&2; exit 1; }
docker info >/dev/null 2>&1 || { printf 'Docker daemon 不可用\n' >&2; exit 1; }
docker inspect geoflow-postgres >/dev/null 2>&1 || { printf '生产 PostgreSQL 容器不存在；需用与备份兼容的 PostgreSQL 镜像\n' >&2; exit 1; }

IMAGE="$(docker inspect -f '{{.Config.Image}}' geoflow-postgres)"
DB_USER="$(grep -E '^DB_USERNAME=' .env | cut -d= -f2- | tr -d '\"' || true)"
DB_USER="${DB_USER:-geo_user}"
STAMP="$(date +%Y%m%d-%H%M%S)-$$"
NAME="geoflow-restore-drill-$STAMP"
DRILL_DB="geoflow_restore_drill"
DRILL_USER="postgres"
DRILL_PASS="$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"

cleanup() {
  docker stop "$NAME" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

printf '备份：%s\n' "$DUMP"
printf '临时容器：%s（镜像 %s）\n' "$NAME" "$IMAGE"
docker exec -i geoflow-postgres pg_restore --list < "$DUMP" >/dev/null || { printf '备份格式校验失败\n' >&2; exit 1; }
docker run --detach --rm --network none --name "$NAME" \
  --env POSTGRES_DB="$DRILL_DB" \
  --env POSTGRES_USER="$DRILL_USER" \
  --env POSTGRES_PASSWORD="$DRILL_PASS" \
  "$IMAGE" >/dev/null

READY=false
for _ in $(seq 1 60); do
  if docker exec "$NAME" pg_isready -U "$DRILL_USER" -d "$DRILL_DB" >/dev/null 2>&1; then
    READY=true
    break
  fi
  sleep 1
done
[[ "$READY" == true ]] || { printf '临时 PostgreSQL 60 秒内未就绪\n' >&2; exit 1; }

docker exec -i "$NAME" pg_restore --exit-on-error --no-owner --no-acl \
  -U "$DRILL_USER" -d "$DRILL_DB" < "$DUMP"
TABLES="$(docker exec "$NAME" psql -U "$DRILL_USER" -d "$DRILL_DB" -Atqc \
  "SELECT count(*) FROM pg_tables WHERE schemaname='public'")"
CRAWL_TABLES="$(docker exec "$NAME" psql -U "$DRILL_USER" -d "$DRILL_DB" -Atqc \
  "SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename IN ('crawl_logs','crawl_ingest_cursors')")"
[[ "$TABLES" =~ ^[0-9]+$ && "$TABLES" -gt 0 ]] || { printf '恢复后未发现 public 表\n' >&2; exit 1; }
[[ "$CRAWL_TABLES" == 2 ]] || { printf '恢复后 GEO crawl 表不完整：%s/2\n' "$CRAWL_TABLES" >&2; exit 1; }
printf '恢复演练通过：public 表 %s 张；GEO crawl 表 %s/2；生产库未触碰。\n' "$TABLES" "$CRAWL_TABLES"
printf '临时容器停止后自动清理，原备份保留：%s\n' "$DUMP"
