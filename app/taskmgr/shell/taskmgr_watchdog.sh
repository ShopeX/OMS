#!/bin/bash
# taskmgr_watchdog.sh —— 按 whitelist.php 全量检查 taskmgr 进程，缺失则整机重启
# 路径不写死：优先取环境变量 TASKMGR_HOME（仓库根），其次从运行中的主进程 cmdline 自动解析
# crontab 用法（先 DRY_RUN 观察一天，无误报后去掉 DRY_RUN 正式启用）：
#   * * * * * TASKMGR_HOME=<仓库根> DRY_RUN=1 /path/to/repo/app/taskmgr/shell/taskmgr_watchdog.sh
#   * * * * * TASKMGR_HOME=<仓库根> /path/to/repo/app/taskmgr/shell/taskmgr_watchdog.sh
# 日志写入 taskmgr 统一日志目录 logs/<Ymd>/watchdog.log（与 taskmgr_log 同构，
# 随框架 cleanupLogs 三天自动清理）；可用 WATCHDOG_LOG 环境变量覆盖

resolve_base_dir() {
    # 1) 环境变量优先
    if [ -n "$TASKMGR_HOME" ] && [ -f "$TASKMGR_HOME/app/taskmgr/sw.php" ]; then
        echo "$TASKMGR_HOME"
        return
    fi
    # 2) 从运行中的主进程 cmdline 解析（php <repo>/app/taskmgr/sw.php worker:start）
    local cmdline swpath dir
    cmdline=$(ps -eo args= | grep '[s]w\.php worker:start' | head -1)
    if [ -n "$cmdline" ]; then
        swpath=$(echo "$cmdline" | awk '{for(i=1;i<=NF;i++) if($i ~ /sw\.php$/) print $i}')
        dir=$(dirname "$(dirname "$swpath")")   # app/taskmgr -> 仓库根
        if [ -f "$dir/app/taskmgr/sw.php" ]; then
            echo "$dir"
            return
        fi
    fi
    echo ""
}

BASE_DIR=$(resolve_base_dir)
if [ -z "$BASE_DIR" ]; then
    # 仓库路径未知的兜底：无法落到统一日志目录，临时写 /tmp
    echo "$(date '+%F %T')	无法定位仓库路径，请设置 TASKMGR_HOME" >> /tmp/taskmgr_watchdog.log
    exit 1
fi

# 日志落到 taskmgr 统一日志目录（日期子目录 + 文件名，同 taskmgr_log 布局，随 cleanupLogs 自动清理）
LOG_DIR="$BASE_DIR/app/taskmgr/logs/$(date +%Y%m%d)"
mkdir -p "$LOG_DIR" 2>/dev/null
LOG_FILE=${WATCHDOG_LOG:-$LOG_DIR/watchdog.log}
log() {
    echo "$(date '+%F %T')	$1" >> "$LOG_FILE"
}

# 从 whitelist.php 动态生成全量任务名（独立加载，不依赖 OMS 框架）：
#   get_all_task_list()  -> 消费/导出/rpc 等 worker 进程名
#   init_list()          -> domainqueue 订阅 / timer 进程名
REQUIRED_TASKS=$(php -r '
require $argv[1]."/app/taskmgr/lib/whitelist.php";
$names = array_merge(
    array_keys(taskmgr_whitelist::get_all_task_list()),
    array_keys(taskmgr_whitelist::init_list())
);
echo implode(" ", array_unique($names));' "$BASE_DIR")

if [ -z "$REQUIRED_TASKS" ]; then
    log "whitelist 加载失败，跳过本轮检查"
    exit 1
fi

missing=0
PS_OUT=$(ps aux)   # 只取一次进程快照，避免 150 次循环 fork
for t in $REQUIRED_TASKS; do
    if ! grep -q "[t]askmgr-$t$" <<<"$PS_OUT"; then
        log "缺失: taskmgr-$t"
        missing=1
    fi
done

# 主进程也要检查
grep -q '[s]w\.php worker:start' <<<"$PS_OUT" || { log "缺失: 主进程"; missing=1; }

[ $missing -eq 0 ] && exit 0

log "触发整机重启 BASE_DIR=$BASE_DIR"

# 只杀 php 进程（worker 进程名形如 {php} taskmgr-xxx），
# 避免误杀命令行恰好含 taskmgr 字样的其他进程（含本脚本自己）
PIDS=$(ps -eo pid=,comm=,args= | awk '$2 ~ /^php$/ && ($0 ~ /taskmgr-/ || $0 ~ /sw\.php worker/) {print $1}')
if [ "$DRY_RUN" = "1" ]; then
    log "DRY_RUN: 将杀进程 [$PIDS]，跳过执行"
    exit 0
fi
[ -n "$PIDS" ] && echo "$PIDS" | xargs -r kill -9
rm -f /var/run/swoole-taskmgr.pid
cd "$BASE_DIR" && php app/taskmgr/sw.php worker:start -d
