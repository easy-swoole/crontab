# EasySwoole Crontab

基于 Swoole 自定义进程的五段式 Cron 调度组件。一个 Scheduler 负责整分钟判断，普通任务共享 Worker，特权任务各用一个独立 Worker。支持暂停、恢复、动态改规则、异步投递和同步执行。

本文对应 **3.0 接口**。需要 PHP 8.2 及以上的 8.x 版本、Swoole 6.2.0 或以上版本、`easyswoole/process:^1.0.3` 和 `easyswoole/cron-expression:^1.0.1`。在源码目录运行 `composer install` 安装依赖。2.x 用户请先阅读文末的迁移说明。

## 快速开始

在服务启动前完成配置、任务注册和进程挂载。将以下示例保存为 `server.php`，运行 `php server.php`，访问 `http://127.0.0.1:9501/` 查询任务状态。

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use EasySwoole\Crontab\Config;
use EasySwoole\Crontab\Crontab;
use EasySwoole\Crontab\JobInterface;
use EasySwoole\Process\ProcessRegistry;

class HeartbeatJob implements JobInterface
{
    public function jobName(): string
    {
        return 'Heartbeat';
    }

    public function crontabRule(): string
    {
        return '* * * * *';
    }

    public function run(): int
    {
        $now = time();
        echo date('Y-m-d H:i:s', $now) . " 执行心跳任务\n";
        return $now;
    }

    public function onException(\Throwable $throwable): void
    {
        error_log($throwable->getMessage());
    }
}

$config = new Config();
$config->setServerName('Demo');
$config->setTempDir(sys_get_temp_dir());
$crontab = new Crontab($config);
$crontab->register(new HeartbeatJob());

$registry = new ProcessRegistry();
$crontab->attachRegistry($registry);

$http = new Swoole\Http\Server('127.0.0.1', 9501);
$registry->attachToServer($http);
$http->on('request', static function ($request, $response) use ($crontab): void {
    $response->header('Content-Type', 'application/json; charset=utf-8');
    $response->end(json_encode($crontab->getJobInfoList(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
});
$http->start();
```

## 注册和挂载

`register(JobInterface $job): static` 支持链式调用。每次注册读取一次 `jobName()` 和 `crontabRule()`，在父进程创建共享记录。注册成功后即可查询、暂停、恢复和改规则。名称重复、名称或规则无效、共享表写入失败都会抛出 `EasySwoole\Crontab\Exception\Exception`。

- 名称必须是非空、有效的 UTF-8，不含 NUL 字节，最长 **63 字节**。21 个常用汉字通常占 63 字节。
- 特权任务名用于 Unix socket 文件名，不能包含 `/`，也不能为 `normal` 或它的 ASCII 大小写变体。普通任务名仍区分大小写。
- `run(): string|int|null` 可返回 UTF-8 字符串、整数或 `null`。无返回数据时使用 `return null;`。`0`、空字符串和 `null` 都可以是成功结果，任务失败通过抛出异常表达。
- `onException(\Throwable $throwable): void` 接收原始任务异常。

同一 Worker 内会复用注册的 Job 对象。上一次执行还没结束时，下一轮调度、`dispatch()` 或 `rightNow()` 都可能在另一个协程中调用同一实例。特权任务也允许并发。请将单次执行的数据放在局部变量或协程上下文中，避免让 `run()` 和 `onException()` 通过可变成员属性传递本次任务的状态。需要互斥时请在业务层加锁。

特权任务实现 `PrivilegeJobInterface`。该接口继承 `JobInterface`，无需额外方法。请在挂载前注册，例如下面的任务拥有专用 Worker。

```php
class DedicatedHeartbeatJob extends HeartbeatJob implements \EasySwoole\Crontab\PrivilegeJobInterface
{
    public function jobName(): string
    {
        return 'DedicatedHeartbeat';
    }
}

$crontab->register(new DedicatedHeartbeatJob());
```

`attachRegistry(ProcessRegistry $registry): void` 向调用者的注册器添加一个 Scheduler，存在普通任务时添加一个普通 Worker，并为每个特权任务添加一个独立 Worker。每个 Worker 只接受分配给自己的任务。特权表示进程隔离，不提升系统权限，也不限制同一任务并发执行。

没有任务时挂载直接返回，可在注册后再挂载。成功挂载后，追加任务或重复挂载会抛出异常。登记中途失败时，原注册器可能已有部分定义，请换用新注册器重试。同一个注册器可以继续添加其他组件和自定义进程，最后通过 `attachToServer()` 或 `ProcessSupervisor` 统一托管。

## 配置和 Unix Socket

`Config` 支持构造数组和以下 setter，读取时使用对应 getter。构造 `Crontab` 时传入配置，也可以在挂载前通过 `getConfig()` 修改。挂载时确定本次服务运行的任务分组、路由和回调。运行期间不支持动态修改配置。

| 配置 | 默认值 | 说明 |
| --- | --- | --- |
| `setServerName(string $serverName)` | `EasySwoole` | 进程名称和 socket 文件名前缀 |
| `setTempDir(string $tempDir)` | `getcwd()` | 已存在且进程可写的目录 |
| `setOnWorkerStart(callable $callback)` | `null` | 接收 `Worker` 实例 |
| `setOnException(callable $callback)` | `null` | 接收任务异常回调再次抛出的异常、Worker 回复失败和 Scheduler 调度异常 |

普通 Worker 使用 `{tempDir}/{serverName}.CrontabWorker.normal.sock`，特权 Worker 使用 `{tempDir}/{serverName}.CrontabWorker.{jobName}.sock`。挂载时检查完整路径长度及同一注册器内已登记的 Unix socket 地址。Linux 路径最多 107 字节，macOS 最多 103 字节。任务名称长度合规不保证路径合规。同一目录内的不同服务请使用不同的 `serverName`。

同一目录内，挂载时比较 socket 文件名会忽略 ASCII 大小写，实际地址保留原始大小写。例如 `Backup` 和 `backup` 不能同时作为特权任务挂载。检查不做 Unicode 归一化，也不探测其他注册器或服务占用的地址。

```php
$config->setOnWorkerStart(static function (\EasySwoole\Crontab\Worker $worker): void {
    $name = $worker->getConfig()->getArg()['crontabWorkerName'];
    // normal 表示普通 Worker，其他值是专属任务名。可在此初始化进程内连接池。
});

$config->setOnException(static function (\Throwable $throwable): void {
    error_log((string) $throwable);
});
```

普通和特权 Worker 在初始化任务列表、共享表及回调之后、监听 socket 之前调用 `onWorkerStart`。Scheduler 不调用。回调抛出异常会中断本次 Worker 启动。

## 整分钟调度

使用五段式规则，依次为分钟、小时、日期、月份、星期。规则最长 **512 字节**，包含空格。时间使用 PHP 默认时区，请在启动前设置。

注册和修改规则、查询 `nextRunTime` 以及 Scheduler 判断当前分钟是否命中，统一使用 [EasySwoole CronExpression](https://github.com/easy-swoole/cron-expression)。注册和修改时还会试算下次执行时间。六段式秒级规则、单段别名和 `0 0 31 2 *` 等无可用日期的规则都会被拒绝。

| 表达式 | 执行时间 |
| --- | --- |
| `* * * * *` | 每分钟 |
| `*/5 * * * *` | 每五分钟 |
| `0 2 * * *` | 每天 02:00 |
| `0 9 * * 1-5` | 每周一至周五 09:00 |
| `0 9 * * MON-FRI/2` | 每周一、三、五 09:00 |
| `*/15,5 * * * *` | 每小时第 0、5、15、30、45 分钟 |

Scheduler 每次按系统时间对齐下一个整分钟，用同一时刻逐个判断活动任务，并通过独立协程向对应 Worker 投递，等待接收确认。全局异常回调正常返回后，调度可以继续。新一轮无需等待上一轮业务完成。

- 启动和重启从下一整分钟开始，错过的分钟不补跑。同一 Scheduler 对同一分钟最多扫描一次。
- 每次扫描使用当前生效的规则。投递前再次核对暂停状态和规则。暂停、修改规则不会撤回已经发出的请求。
- 自动调度仅等待 ACK，默认 1 秒。投递失败或未收到确认时，Scheduler 将 `SocketException` 交给全局异常回调，不自动重试。组件不承诺业务恰好执行一次。

### 控制任务

```php
$crontab->stop('Heartbeat');
$crontab->resume('Heartbeat');
$crontab->stopAll();
$crontab->resumeAll();
$crontab->resetJobRule('Heartbeat', '*/5 * * * *');
```

`stop()` 和 `resume()` 只控制自动调度。单项控制及 `resetJobRule()` 在写入成功时返回 `true`，任务不存在或写入失败时返回 `false`。规则非法会抛出异常并保留原规则。批量操作遍历调用时已注册的任务，单项失败仍继续处理其余任务，最终返回 `false`，不回滚已经成功的操作。

## 手动执行

在协程中调用。手动执行允许选择已暂停的任务。未注册任务或未挂载时抛出组件异常。超时参数以秒计，必须为有限正数，连接、发送和读取共用一次调用的时间预算。

| 方法 | 等待内容 | 成功条件 |
| --- | --- | --- |
| `rightNow(string $jobName, float $timeout = 3.0): Response` | 业务执行及结果 | `isSuccess()` |
| `dispatch(string $jobName, float $timeout = 1.0): Response` | Worker 校验命令及任务归属后的 ACK | `isAccepted()` |

```php
use EasySwoole\Crontab\Protocol\Response;

$response = $crontab->rightNow('Heartbeat');
if ($response->isSuccess()) {
    $result = $response->getResult();
} elseif ($response->isUnknown()) {
    error_log('请核实实际执行情况，避免重复执行');
} else {
    error_log($response->getMsg() ?? Response::getReasonPhrase($response->getStatus()));
}

// 另一次独立的手动调用。异步模式不返回业务数据。
$ack = $crontab->dispatch('Heartbeat');
if ($ack->isAccepted()) {
    echo "Worker 已接收任务\n";
}
```

ACK 只说明 Worker 已接单。异步和自动任务均忽略业务返回值。客户端超时不会取消任务，ACK 或同步响应丢失时任务仍可能执行。组件不会自动重发。

### 响应和异常

`EasySwoole\Crontab\Protocol\Response` 是不可变对象。`getStatus()` 返回整数，`getResult()` 返回 `string|int|null`，`getMsg()` 返回可选说明。`isUnknown()` 匹配 101 和 104。

| 状态 | 常量 | 含义 |
| --- | --- | --- |
| 0 | `STATUS_OK` | 同步执行成功 |
| 1 | `STATUS_ACCEPTED` | 异步任务已接收 |
| 101 | `STATUS_PACKAGE_READ_TIMEOUT` | 等待响应超时，结果未知 |
| 102 | `STATUS_ILLEGAL_PACKAGE` | Worker 拒绝非法请求 |
| 103 | `STATUS_DISPATCH_FAILED` | 连接失败或请求未完整投递 |
| 104 | `STATUS_RESULT_UNKNOWN` | 已完整写出，随后断连或响应无效 |
| 201 | `STATUS_UNKNOWN_COMMAND` | 不支持该命令 |
| 301 | `STATUS_JOB_NOT_EXIST` | 目标 Worker 不负责该任务 |
| 302 | `STATUS_JOB_EXEC_ERROR` | 任务执行抛出异常 |
| 303 | `STATUS_RESULT_ENCODE_ERROR` | 执行已完成，结果无法编码，例如字符串不是合法 UTF-8 |
| 304 | `STATUS_RESULT_TOO_LARGE` | 执行已完成，结果超出包容量 |

通信使用四字节网络序长度头和 JSON 包体。请求与响应各自最多 **2 MiB**，按编码后的完整包计算，包含长度头。303、304 不触发业务异常回调，也不覆盖最近的业务异常。

任务抛出异常时，Worker 先更新错误摘要和时间。同步调用会先尝试回复 `302`，再把原始异常交给 `JobInterface::onException()`。调用方收到回复时，异常回调可能还没有结束。任务回调再次抛出的异常交给 `Config::setOnException()` 配置的全局回调。

Worker 回复失败和 Scheduler 自动投递未获确认时，会将 `EasySwoole\Crontab\Exception\SocketException` 直接交给全局回调。通信异常不写入 `lastError`，也不触发任务的异常回调。ACK 发送失败时，Worker 仍会先执行已接收的任务，再报告通信异常。业务和回复同时失败时，即使通信异常回调抛出异常，原始业务异常也会交给任务处理。手动调用仍通过 `Response` 判断投递结果。

全局回调由发生异常的 Worker 或 Scheduler 执行。未配置该回调，或回调继续抛出异常时，异常交由 Process 处理，可能导致对应进程退出。请根据业务需要决定是否忽略、记录或上报通信异常。

## 查询状态

```php
$job = $crontab->getJobInfo('Heartbeat');  // 未注册时返回 null
$jobs = $crontab->getJobInfoList();       // 按 jobName 索引
$processes = $crontab->getProcessInfoList(); // 按 processId 索引
```

查询返回数组快照，修改数组不影响运行状态。无记录时列表为 `[]`。

| 任务字段 | 类型 | 含义 |
| --- | --- | --- |
| `jobName` | string | 任务名称 |
| `jobRule` | string | 当前规则 |
| `isStop` | bool | 是否暂停自动调度 |
| `runTimes` | int | 调用 `run()` 前递增，包含手动执行和失败的尝试 |
| `lastRunTime` | ?int | 最近开始执行的 Unix 时间戳，未执行时为 `null` |
| `nextRunTime` | ?int | 查询时按当前规则推算的下次计划时间，暂停时为 `null` |
| `lastError` | ?string | 最近一次异常的 UTF-8 摘要，最多 1024 字节，非法字节用 U+FFFD 替换 |
| `lastErrorTime` | ?int | 最近异常的 Unix 时间戳，无异常时为 `null` |

批量查询共用一个时间基准。下次计划时间不表示进程已经启动或任务一定会执行。后续执行成功不会清空历史错误。Scheduler 或 Worker 换代保留共享记录，整个服务重新启动时按注册值初始化。

进程列表仅查询当前实例的 Scheduler 和实际创建的 Worker。每项保留 `ProcessRegistry::getProcessInfo()` 的字段，包括 `processId`、`processName`、`pid`、`generation`、`shutdownAt` 和心跳信息。新进程登记后可读到新 PID。正常退出可检查 `shutdownAt`，强制终止可能保留旧记录，快照不能保证实时存活。

## 从 2.x 迁移

1. 将任务的 `run(): mixed` 或 `run(): void` 改为 `run(): string|int|null` 或兼容的更窄类型。无业务数据可声明 `run(): null` 并显式返回 `null`。
2. 用 `getJobInfo()` 和 `getJobInfoList()` 替代 `schedulerTable()`。将 `taskName/taskRule/taskRunTimes/taskLastRunTime/taskNextRunTime` 改为 `jobName/jobRule/runTimes/lastRunTime/nextRunTime`，按布尔值和可空字段读取。移除 `needRestJobTimer` 相关逻辑。
3. 用 `rightNow()` 或 `dispatch()` 替代 `sendToWorker()`。移除旧的 Command、Pack、UnixClient 调用和 Response setter。Config 与 Response 不再继承 SplBean。
4. Bridge 和 CLI 应直接使用新的查询接口及 `isUnknown()`。重载目标从对应组件实例获取。内部通信协议不兼容旧版，升级时完整重启服务。
5. 解析器从 `dragonmantank/cron-expression` 切换到 `easyswoole/cron-expression`，修复了带步长的星期范围漏判和混合列表跳过执行时间等问题。升级前请检查旧规则，负步长（`*/-5`）、倒序分钟范围（`10-3`）等会在注册或修改时被拒绝。只通过 `crontabRule()` 返回规则字符串的任务无需修改调用方式。

## 测试

```bash
composer install
./vendor/bin/phpunit --testsuite Unit --do-not-cache-result
./vendor/bin/phpunit --testsuite Integration --do-not-cache-result
```

集成测试使用真实子进程、临时 Unix socket 和回环 HTTP 服务，其中整分钟调度测试可能等待约一分钟。
