#!/usr/bin/env bash
set -Eeuo pipefail

# Run PHPUnit in a disposable, network-isolated container with a source-only copy.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
SUITE="${1:-all}"
case "$SUITE" in
  all) TEST_ARGS=(tests/Unit tests/Feature) ;;
  unit) TEST_ARGS=(tests/Unit) ;;
  feature) TEST_ARGS=(tests/Feature) ;;
  batch:*)
    BATCH_ONLY="${SUITE#batch:}"
    [[ "$BATCH_ONLY" =~ ^[1-9][0-9]*$ ]] || { printf '批次编号必须为正整数\n' >&2; exit 2; }
    TEST_ARGS=(tests/Unit tests/Feature)
    ;;
  batches:*)
    BATCH_LIST="${SUITE#batches:}"
    [[ "$BATCH_LIST" =~ ^[1-9][0-9]*(,[1-9][0-9]*)*$ ]] || { printf '批次列表格式错误\n' >&2; exit 2; }
    IFS=, read -r -a BATCHES <<< "$BATCH_LIST"
    TEST_ARGS=(tests/Unit tests/Feature)
    ;;
  *) printf '用法：bash bin/isolated-phpunit.sh [all|unit|feature|batch:N|batches:N,N,...]\n' >&2; exit 2 ;;
esac
command -v docker >/dev/null || { printf '未找到 Docker\n' >&2; exit 1; }
docker info >/dev/null 2>&1 || { printf 'Docker daemon 不可用\n' >&2; exit 1; }
IMAGE="${PHPUNIT_IMAGE:-geoflow-app:latest}"
docker image inspect "$IMAGE" >/dev/null 2>&1 \
  || { printf '应用镜像在本机不可用：%s\n' "$IMAGE" >&2; exit 1; }
STAMP="$(date +%Y%m%d-%H%M%S)"
REPORT_DIR="$ROOT/backups/isolated-tests/$STAMP"
mkdir -p "$REPORT_DIR"
REPORT="$REPORT_DIR/phpunit-$SUITE.log"
NAME="geoflow-phpunit-$STAMP-$$"
WORK="/tmp/geoflow-phpunit-$STAMP-$$"

cleanup() {
  docker rm -f "$NAME" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

printf '报告：%s\n临时容器：%s\n' "$REPORT" "$NAME"
printf '测试范围：%s；源码来自当前项目工作树；仅依赖安装阶段联网；不挂载宿主目录。\n' "$SUITE"
docker run -d --name "$NAME" --network bridge --memory="${PHPUNIT_CONTAINER_MEMORY:-1g}" \
  --memory-swap="${PHPUNIT_CONTAINER_MEMORY:-1g}" \
  --entrypoint sh "$IMAGE" -c 'while :; do sleep 3600; done' >/dev/null
docker exec "$NAME" mkdir -p "$WORK"
if ! docker exec "$NAME" sh -c 'command -v python3 >/dev/null 2>&1 && command -v rsync >/dev/null 2>&1'; then
  printf '隔离测试镜像缺少 python3 或 rsync；请重建镜像后重试：%s\n' "$IMAGE" >&2
  exit 1
fi

# Package this exact working tree, excluding secrets, VCS metadata and runtime data.
tar -C "$ROOT" \
  --exclude='./.git' \
  --exclude='./.env' --exclude='./.env.*' --exclude='./.env.*.local' \
  --exclude='./.admin-pw' --exclude='./password' --exclude='./status' \
  --exclude='./bin/isolated-phpunit.sh' \
  --exclude='./storage' --exclude='./public/uploads' --exclude='./public/storage' \
  --exclude='./bootstrap/cache' --exclude='./docker-data' --exclude='./backups' \
  --exclude='./node_modules' --exclude='./vendor/bin/.phpunit' \
  -cf - . | docker exec -i "$NAME" tar -C "$WORK" -xf -
for ENV_TEMPLATE in .env.example .env.prod.example .env.ui-v3.example; do
  if [[ -f "$ROOT/$ENV_TEMPLATE" ]]; then
    tar -C "$ROOT" -cf - "$ENV_TEMPLATE" | docker exec -i "$NAME" tar -C "$WORK" -xf -
  fi
done

# Feature tests that mutate public/themes need the shipped fixture tree, but only in isolation.
docker exec "$NAME" mkdir -p "$WORK/storage/framework/testing" "$WORK/storage/framework/cache/data" \
  "$WORK/storage/framework/sessions" "$WORK/storage/framework/views" "$WORK/storage/logs" \
  "$WORK/public/uploads" "$WORK/public/storage" "$WORK/bootstrap/cache"
for PUBLIC_DIR in themes icons assets; do
  if [[ -d "$ROOT/public/$PUBLIC_DIR" ]]; then
    tar -C "$ROOT/public" -cf - "$PUBLIC_DIR" | docker exec -i "$NAME" tar -C "$WORK/public" -xf -
  fi
done

if ! docker exec -w "$WORK" "$NAME" sh -c 'test -x vendor/bin/phpunit'; then
  if ! docker exec -w "$WORK" "$NAME" composer install --no-interaction --prefer-dist --no-scripts; then
    printf '隔离容器 Composer 依赖安装失败；未运行 PHPUnit。\n' >&2
    exit 1
  fi
fi
docker network disconnect bridge "$NAME"

MAX_FILES_PER_BATCH="${PHPUNIT_BATCH_FILES:-20}"
[[ "$MAX_FILES_PER_BATCH" =~ ^[1-9][0-9]*$ ]] || { printf 'PHPUNIT_BATCH_FILES 必须是正整数\n' >&2; exit 2; }
FIND_ROOTS=()
for TEST_ROOT in "${TEST_ARGS[@]}"; do FIND_ROOTS+=("$WORK/$TEST_ROOT"); done
mapfile -t TEST_FILES < <(docker exec "$NAME" find "${FIND_ROOTS[@]}" -type f -name '*Test.php' -print | sort)
((${#TEST_FILES[@]} > 0)) || { printf '隔离容器未找到测试文件\n' >&2; exit 1; }

RESULT=0
TOTAL_BATCHES=$(((${#TEST_FILES[@]} + MAX_FILES_PER_BATCH - 1) / MAX_FILES_PER_BATCH))
if [[ -n "${BATCH_ONLY:-}" ]]; then
  ((BATCH_ONLY <= TOTAL_BATCHES)) || { printf '批次 %s 超出范围（共 %s 批）\n' "$BATCH_ONLY" "$TOTAL_BATCHES" >&2; exit 2; }
  BATCHES=("$BATCH_ONLY")
elif [[ -z "${BATCHES+x}" ]]; then
  BATCHES=()
  for ((N=1; N<=TOTAL_BATCHES; N++)); do BATCHES+=("$N"); done
fi
for BATCH in "${BATCHES[@]}"; do
  ((BATCH <= TOTAL_BATCHES)) || { printf '批次 %s 超出范围（共 %s 批）\n' "$BATCH" "$TOTAL_BATCHES" >&2; exit 2; }
done
for BATCH in "${BATCHES[@]}"; do
  START=$(((BATCH - 1) * MAX_FILES_PER_BATCH))
  FILES=("${TEST_FILES[@]:START:MAX_FILES_PER_BATCH}")
  RELATIVE_FILES=()
  for FILE in "${FILES[@]}"; do RELATIVE_FILES+=("${FILE#"$WORK"/}"); done
  printf '\n=== PHPUnit batch %d: %d/%d files ===\n' "$BATCH" "$((START + ${#FILES[@]}))" "${#TEST_FILES[@]}" | tee -a "$REPORT"
  set +e
  docker exec -w "$WORK" "$NAME" php -d memory_limit=768M vendor/bin/phpunit \
    --do-not-cache-result "${RELATIVE_FILES[@]}" 2>&1 | tee -a "$REPORT"
  BATCH_RESULT=${PIPESTATUS[0]}
  set -e
  printf 'Batch %d exit code: %d\n' "$BATCH" "$BATCH_RESULT" | tee -a "$REPORT"
  if [[ "$BATCH_RESULT" -ne 0 ]]; then RESULT=1; fi
done
printf '\nPHPUnit batches run: %d; test files in suite: %d; overall exit code: %d\n' "${#BATCHES[@]}" "${#TEST_FILES[@]}" "$RESULT" | tee -a "$REPORT"
if [[ "$RESULT" -ne 0 ]]; then
  printf '存在失败批次；完整报告：%s\n' "$REPORT" >&2
  exit "$RESULT"
fi
if [[ -n "${BATCH_ONLY:-}" || "${#BATCHES[@]}" -lt "$TOTAL_BATCHES" ]]; then
  printf '隔离测试批次通过（非全量）；报告：%s\n' "$REPORT"
else
  printf '所有隔离测试批次通过；报告：%s\n' "$REPORT"
fi
