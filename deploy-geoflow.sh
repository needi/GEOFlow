#!/usr/bin/env bash
# =============================================================================
#  deploy-geoflow.sh —— 部署 geo.skyeah.cn 测试实例（宿主 root 执行）
#  用法：bash /opt/1panel/apps/hermes-agent/hermes-agent/data/geoflow/deploy-geoflow.sh
#  行为：只 pull/build/启动，不删除任何数据；重复执行是安全的（迁移幂等）
#  端口：仅监听 127.0.0.1:18080，由 1Panel 反代到 geo.skyeah.cn
#  预计：10~20 分钟（首次要装 composer 依赖和构建前端）
# =============================================================================
set -uo pipefail
cd "$(dirname "$(readlink -f "$0")")" || exit 1
LOG="deploy-$(date +%Y%m%d-%H%M).log"
exec > >(tee -a "$LOG") 2>&1

step(){ printf '\n===== %s =====\n' "$*"; }
fail(){ printf '\n[失败] %s\n排查命令：\n%s\n' "$1" "$2"; exit 1; }

step "0 环境检查 $(date -Is)"
command -v docker >/dev/null || fail "没有 docker" "systemctl status docker"
docker compose version >/dev/null 2>&1 || fail "docker compose 插件缺失" "docker compose version"
[ -f .env ] || fail ".env 不存在（当前目录 $PWD）" "ls -l $PWD/.env"
grep -q '^APP_URL=https://geo.skyeah.cn' .env || fail ".env 的 APP_URL 不是 https://geo.skyeah.cn" "grep APP_URL .env"
echo "docker: $(docker --version)"
free -m | sed -n '1,2p'

step "1 端口检查"
AP=$(grep -E '^APP_PORT=' .env | head -1 | cut -d= -f2)
echo "APP_PORT=$AP"
if ss -ltn 2>/dev/null | grep -qE ":$AP\b"; then
  if docker inspect geoflow-web >/dev/null 2>&1 \
    && docker inspect -f '{{range $p, $bindings := .NetworkSettings.Ports}}{{range $bindings}}{{.HostPort}}{{"\n"}}{{end}}{{end}}' geoflow-web | grep -qx "$AP"; then
    echo "127.0.0.1:$AP 已由现有 geoflow-web 占用，允许原地升级"
  else
    ss -ltnp | grep ":$AP"
    fail "$AP 已被其他进程占用，先处理占用方" "ss -ltnp | grep :$AP"
  fi
else
  echo "127.0.0.1:$AP 空闲"
fi

step "2 拉取基础镜像（postgres / redis）"
docker compose pull postgres redis || fail "基础镜像拉取失败（Docker Hub 网络）" "bash ../bin/docker-mirror.sh"

step "3 启动数据库并等待就绪"
docker compose up -d postgres redis
st=none
for i in $(seq 1 60); do
  st=$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' geoflow-postgres 2>/dev/null || echo none)
  [ "$st" = "healthy" ] && break
  sleep 2
done
[ "$st" = "healthy" ] || fail "postgres 60 秒未就绪" "docker logs --tail 80 geoflow-postgres"
echo "postgres: healthy"

step "4 构建 PHP 镜像（php:8.4-cli + gd/pgsql/redis 扩展，3~8 分钟）"
docker compose build init || fail "PHP 镜像构建失败（常见：内存不足或 apt 网络）" "docker compose build init"

step "5 初始化：composer install + 建库迁移 + 建管理员（5~10 分钟）"
docker compose run --rm init || fail "初始化失败" "docker compose logs --tail=150 init"

step "6 前端构建（npm ci + vite build，2~5 分钟）"
docker compose run --rm assets || fail "前端构建失败" "docker compose logs --tail=150 assets"

step "7 启动 app / reverb / web"
docker compose up -d --no-deps app reverb web || fail "服务启动失败" "docker compose ps; docker compose logs --tail=80 app"

step "8 验收（容器内健康检查）"
code=000
for i in $(seq 1 40); do
  code=$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: geo.skyeah.cn' http://127.0.0.1:$AP/up || true)
  [ "$code" = "200" ] && break
  sleep 3
done
echo "/up => $code"
curl -s -o /dev/null -w '后台登录页 => %{http_code}\n' -H 'Host: geo.skyeah.cn' http://127.0.0.1:$AP/geo_admin/login
docker compose ps
[ "$code" = "200" ] || fail "本地健康检查未通过" "docker compose logs --tail=100 app; docker compose logs --tail=40 web"

step "完成 $(date -Is)"
echo "后台账号：admin；初始密码见宿主机 $PWD/.admin-pw（请勿复制到日志或聊天）"
echo "本机验证：curl -I -H 'Host: geo.skyeah.cn' http://127.0.0.1:$AP/up"
echo "停止（不删数据）：docker compose stop"
echo "日志文件：$PWD/$LOG"