<?php
/**
 * Copyright 2012-2026 ShopeX (https://www.shopex.cn)
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

use Swoole\Process\Manager;
use Swoole\Process\Pool;
use Swoole\Process;
use Swoole\Coroutine;

class taskmgr_swprocess_manage
{
    private static $pid_file = '/var/run/swoole-taskmgr.pid';

    /**
     * 获取已运行队列manage进程pid
     */
    public function getPid()
    {
        if (file_exists(self::$pid_file)) {
            $pid = file_get_contents(self::$pid_file);
            if ($pid && Process::kill($pid, 0)) {
                return $pid;
            }
        }
        return false;
    }

    /**
     * 运行
     *
     * @param array|null $selection resolve_worker_selection 的返回值；null 表示全量
     * @throws \Exception
     */
    public function run($selection = null)
    {
        //写入pid
        if ($this->getPid()) {
            taskmgr_log::error('已启动不可重复启动', [], 'system');
            exit();
        }

        // 清理历史代际遗留的孤儿进程（上次主进程退出时未回收的 worker）
        self::killStaleWorkers();

        if ($selection === null) {
            $selection = taskmgr_whitelist::resolve_worker_selection();
        }

        $consumers = isset($selection['consumers']) ? $selection['consumers'] : array();
        $inits = isset($selection['inits']) ? $selection['inits'] : array();

        if (!$consumers && !$inits) {
            taskmgr_log::error('没有可启动的任务，请检查 --type / --task 参数', [], 'system');
            exit();
        }

        taskmgr_log::info(
            sprintf(
                '启动任务选择 types=[%s] tasks=[%s] consumers=%d inits=%d',
                implode(',', isset($selection['types']) ? $selection['types'] : array()),
                implode(',', isset($selection['tasks']) ? $selection['tasks'] : array()),
                count($consumers),
                count($inits)
            ),
            [],
            'system'
        );

        file_put_contents(self::$pid_file, getmypid());

        $pm = new Manager();

        // 消费任务
        foreach ($consumers as $taskName => $taskConf) {
            $workerNum = $taskConf['threadNum'] ?: 1;

            $pm->addBatch($workerNum, function (Pool $pool, int $workerId)use($taskName, $taskConf) {
                $process = $pool->getProcess($workerId);
                $process->name('taskmgr-'.$taskName);

                try {
                    list($result, $msg) = (new taskmgr_swtask_worker())->run($taskName, $taskConf);
                } catch (\Throwable $e) {
                    // PHP8 下 Error/TypeError/OOM 等不再静默杀死进程，记日志后由 Manager 重启 worker
                    $result = false;
                    $msg = sprintf('%s-%s异常: %s@%s:%d', $taskName, __CONNECTER_MODE, $e->getMessage(), $e->getFile(), $e->getLine());
                }

                if (!$result) {
                    $errorMsg = sprintf('%s(pid:%s,wid:%s)', $msg?:$taskName.'-任务未返回结果',getmypid(), $workerId);
                    taskmgr_log::error($errorMsg, [], 'system');
                    self::notifyConnecterFail($msg ?: $errorMsg);
                    if (false !== strpos((string)$msg, '服务未启用') || false !== strpos((string)$msg, '服务中断')) {
                        // redis 瞬断属可恢复故障：不 shutdown，worker 退出后由 Manager 拉起；
                        // sleep 避免驱动加载失败时 Manager 重启造成热自旋
                        sleep(5);
                        return;
                    }
                    // 非 redis 类的不可恢复失败才 shutdown
                    self::shutdownPoolOnce($pool);
                }
            },true);
        }

        // 订阅任务
        foreach ($inits as $taskName => $taskConf) {
            // 检查规则
            if (!taskmgr_swtask_parsecrontab::check($taskConf['rule'])) {
                taskmgr_log::error(sprintf('[%s]CRONTAB规则定义错误', $taskName), [], 'system');

                exit();
            }

            $pm->addBatch(1, function (Pool $pool, int $workerId)use($taskName, $taskConf) {
                $process = $pool->getProcess($workerId);
                $process->name('taskmgr-'.$taskName);


                // 每秒执行一次
                $timerId = Swoole\Timer::tick(1000, function(int $timer_id, $pool, $workerId, $taskName, $taskConf){

                    try {
                        list($result, $msg) = (new taskmgr_swtask_timer())->run($taskName, $taskConf);
                    } catch (\Throwable $e) {
                        // tick 回调里的未捕获异常会静默终止进程，这里兜底只记日志
                        $result = false;
                        $msg = sprintf('%s-timer异常: %s@%s:%d', $taskName, $e->getMessage(), $e->getFile(), $e->getLine());
                    }

                    if (!$result) {
                        $errorMsg = sprintf('%s(pid:%s,wid:%s)', $msg?:$taskName.'-任务未返回结果',getmypid(), $workerId);
                        taskmgr_log::error($errorMsg, [], 'system');
                        self::notifyConnecterFail($msg ?: $errorMsg);
                        // 不 shutdown：订阅进程每秒会重新 getDriver/pconnect，下一秒自动重连自愈
                    }

                }, $pool, $workerId, $taskName, $taskConf);

                $process->signal(SIGTERM, function ($sig) use ($timerId) {
                    if ($timerId !== null) {
                        Swoole\Timer::clear($timerId);
                    }
                    // Event::exit() 在协程容器里可能失效（信号事件常驻，run() 不返回），
                    // 兜底 1s 后强杀自己，避免 pool->shutdown() 永久等待 worker 退出
                    Swoole\Timer::after(1000, function () {
                        Swoole\Process::kill(getmypid(), SIGKILL);
                    });
                    Swoole\Event::exit();
                });
                
            },true);
        }

        // 日志清理
       $this->cleanupLogs($pm);

        $pm->start();

        // pool 全部退出后清理 pid；Swoole 守护进程仅 exit/Event::exit 可能仍空挂，需强制结束
        self::clearPidFile();
        taskmgr_log::info('taskmgr 主进程已退出', [], 'system');
        @Swoole\Event::exit();
        // 回收本代 worker 子进程，避免遗留孤儿继续运行（先 TERM 后 KILL）
        self::killChildWorkers(getmypid());
        // 确保进程退出，避免留下 php sw.php worker:start -d 空壳
        Process::kill(getmypid(), SIGKILL);
    }

    /**
     * 启动前清理历史代际遗留的 taskmgr 孤儿进程
     * （上次主进程 SIGKILL 自杀时未回收的 worker/domainqueue 进程，会导致多代进程叠加）
     */
    protected static function killStaleWorkers()
    {
        $self = (string) getmypid();
        exec("ps -eo pid=,args= | grep -E 'taskmgr-|sw\\.php worker' | grep -v grep", $lines);
        foreach ($lines as $line) {
            $pid = (int) trim(strtok(trim($line), ' '));
            if ($pid > 0 && (string)$pid !== $self) {
                taskmgr_log::info(sprintf('清理历史残留 taskmgr 进程 pid:%d', $pid), [], 'system');
                Process::kill($pid, SIGKILL);
            }
        }
    }

    /**
     * 主进程退出前回收本代 worker 子进程
     */
    protected static function killChildWorkers($ppid)
    {
        $ppid = (int)$ppid;
        $pids = array();
        if (is_dir('/proc')) {
            // 兼容 Alpine/BusyBox：ps 不支持 --ppid，直接读 /proc 取子进程
            foreach (glob('/proc/[0-9]*/status') as $statusFile) {
                $content = @file_get_contents($statusFile);
                if ($content && preg_match('/^PPid:\s*(\d+)/m', $content, $m) && (int)$m[1] === $ppid) {
                    $pids[] = (int)basename(dirname($statusFile));
                }
            }
        } else {
            exec(sprintf('ps -o pid= --ppid %d', $ppid), $lines);
            $pids = array_filter(array_map('intval', $lines ?: []));
        }
        if (!$pids) {
            return;
        }
        foreach ($pids as $pid) {
            Process::kill($pid, SIGTERM);
        }
        usleep(500000); // 给 0.5s 优雅退出窗口
        foreach ($pids as $pid) {
            if (Process::kill($pid, 0)) {
                Process::kill($pid, SIGKILL);
            }
        }
    }

    /**
     * Redis/队列「服务未启用」「服务中断」时推送企业微信告警
     *
     * @param string $msg
     * @return void
     */
    protected static function notifyConnecterFail($msg)
    {
        if (!$msg) {
            return;
        }
        // worker: xxx-redis服务未启用 / xxx-redis服务中断: ...
        // timer:  xxx-redis服务未启用 / xxx-redis服务中断
        if (false === strpos($msg, '服务未启用') && false === strpos($msg, '服务中断')) {
            return;
        }
        // 同一故障 60s 内只告警一次，避免 timer 每秒触发刷屏
        static $lastNotifyTime = [];
        $key = md5($msg);
        $now = time();
        if (isset($lastNotifyTime[$key]) && $now - $lastNotifyTime[$key] < 60) {
            return;
        }
        $lastNotifyTime[$key] = $now;
        try {
            taskmgr_notify_workwx::alertConnecterFail($msg);
        } catch (\Throwable $e) {
            taskmgr_log::error('企业微信告警调用异常: ' . $e->getMessage(), [], 'system');
        }
    }

    /**
     * 全进程只 shutdown 一次：对 pid file 非阻塞 flock，抢到的只停 pool
     * 不杀主进程、不删 pid（删 pid 会导致可重复 start，叠出多个主进程）
     *
     * @param Pool $pool
     * @return void
     */
    protected static function shutdownPoolOnce(Pool $pool)
    {
        $fp = @fopen(self::$pid_file, 'c+');
        if (!$fp) {
            try {
                $pool->shutdown();
            } catch (\Throwable $e) {
            }
            return;
        }

        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            return;
        }

        try {
            $pool->shutdown();
        } catch (\Throwable $e) {
            // Swoole 底层 kill/waitpid 失败时忽略
        }

        flock($fp, LOCK_UN);
        fclose($fp);
    }

    protected static function clearPidFile()
    {
        if (file_exists(self::$pid_file)) {
            @unlink(self::$pid_file);
        }
    }

    /**
     * 使用swoole manager协程清理日志，每10秒执行一次
     */
    public function cleanupLogs($pm)
    {
        $pm->addBatch(1, function (Pool $pool, int $workerId) {

            $process = $pool->getProcess($workerId);
            $process->name('taskmgr-cleanupLogs');

            // 使用 Swoole\Timer::tick 替代 process->tick
            $timerId = Swoole\Timer::tick(10000, function (int $timer_id)  {
                try {
                    $threeDaysAgo = date('Ymd', strtotime('-3 days'));
                    $logDir = taskmgr_log::getDirPath($threeDaysAgo);
                    taskmgr_log::info('日志目录: ' . $logDir, [], 'system');
                    if ($logDir && is_dir($logDir)) {
                        // 在这里添加实际的日志清理逻辑
                        $files = glob($logDir . '/*.log');
                        foreach ($files as $file) {
                            if (file_exists($file)) {
                                unlink($file);
                            }
                        }
                        
                        if (is_dir($logDir)) {
                            rmdir($logDir);
                            taskmgr_log::info('日志清理完成: ' . $logDir, [], 'system');
                        }
                    }
                } catch (\Throwable $e) {
                    taskmgr_log::error('日志清理异常: ' . $e->getMessage(), [], 'system');
                }
            });

            // 处理进程终止信号
            $process->signal(SIGTERM, function ($sig) use ($timerId) {
                if ($timerId !== null) {
                    Swoole\Timer::clear($timerId);
                }

                taskmgr_log::info('日志清理进程正在停止...', [], 'system');
                // Event::exit() 在协程容器里可能失效（信号事件常驻，run() 不返回），
                // 兜底 1s 后强杀自己，避免 pool->shutdown() 永久等待 worker 退出
                Swoole\Timer::after(1000, function () {
                    Swoole\Process::kill(getmypid(), SIGKILL);
                });
                Swoole\Event::exit();
            });

        }, true);
    }
}
