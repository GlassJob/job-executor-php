# glassjob/job-executor-php

把你的 PHP 程序接到 GlassJob，由任务中心按定时或手动触发来执行。程序启动后会一直连着中心，中心下发任务时调用你注册的处理类。需要 PHP 8.4 或更高版本。

这个包还带一个管理接口客户端，可以在代码里查询服务、触发执行、看日志。它和管理员后台是两套凭据，不要混用。

## 安装

```bash
composer require glassjob/job-executor-php
```

## 跑起来

准备好三样东西：任务中心的 WebSocket 地址、服务编码、执行器凭据。凭据在任务中心的「凭据」里创建，不是管理后台登录用的客户端密钥。下面这些值写在代码里，不要靠环境变量。

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use JobCenter\Client;
use JobCenter\Config;
use JobCenter\Job;
use JobCenter\JobContext;
use JobCenter\JobHandler;

final class MyJobHandler implements JobHandler
{
    public function handle(JobContext $job): void
    {
        $in = $job->bind(['name' => 'world']);
        $job->log()->info('开始', ['name' => $in['name']]);
        $job->setResult(['ok' => true]);
    }
}

$cfg = new Config();
$cfg->endpoint = 'ws://127.0.0.1:8080/v1/executor/ws';
$cfg->serviceCode = 'sdk.demo';
$cfg->credentialId = '凭据 ID';
$cfg->credentialSecret = '凭据密钥';
// 也可以只填一行：$cfg->credential = 'jcs_<id>.<secret>';
$cfg->instanceKey = 'php-executor-1'; // 同一台机器上要固定，便于认出是哪一个执行器

$client = new Client($cfg);
$client->registerJob(
    (new Job('my.job', MyJobHandler::class))
        ->name('我的任务')
        ->cron('0 0 2 * * *')
        ->incremental()
        ->builtinCompensation()
        ->cancellable()
);
$client->start();
```

构造函数只收任务编码和处理类。名称、Cron、超时和其他特征用链式方法补上，不调用就不会上传。

- `cron`：6 段，从秒开始，例如 `0 0 2 * * *` 表示每天 2:00。时区按任务中心的默认时区。
- `timeout`：秒数。不调用就是不超时。
- `schema`：任务参数的 JSON Schema（`params_schema`）。管理端按它渲染触发表单，中心按它校验参数。类型、`x-ui`、日期 `valueFormat` 等完整约定见任务中心文档 [params_schema 编写指南](https://github.com/GlassJob/job-center/blob/main/docs/params-schema.md)。
- `incremental` / `full` / `mixed`：数据范围。增量或混合任务会禁止并发，并用游标补偿。
- `builtinCompensation`：错过的触发只补跑一次，失败最多再试 3 次。`noCompensation` 则跳过、不重试。
- `cancellable`：处理逻辑会在取消时停下来。不调用时，已经派发出去的执行不能从管理端取消。

配置也可以单独放一个 PHP 文件，文件 `return` 一个 `Config` 对象，然后 `php worker.php /path/to/config.php`。

### 声明参数 Schema

```php
$client->registerJob(
    (new Job('instock.sync', InstockHandler::class))
        ->name('入库同步')
        ->schema([
            'type' => 'object',
            'properties' => [
                'start' => [
                    'type' => 'string',
                    'format' => 'date-time',
                    'x-ui' => [
                        'props' => ['valueFormat' => 'YYYY-MM-DD HH:mm:ss'],
                    ],
                ],
            ],
            'additionalProperties' => false,
        ])
);
```

写法说明与全部支持的类型见 [params_schema 编写指南](https://github.com/GlassJob/job-center/blob/main/docs/params-schema.md)。

## 要填的配置

| 配置 | 必填 | 说明 |
|------|------|------|
| `endpoint` | 是 | 任务中心地址，形如 `ws://主机:8080/v1/executor/ws` |
| `serviceCode` | 是 | 服务编码，和任务中心里的服务一致 |
| `credentialId` / `credentialSecret` | 是 | 执行器凭据。也可以只填 `credential`，格式 `jcs_<id>.<secret>` |
| `instanceKey` | 否 | 实例名称，最长 128 字。不填则用「主机名-进程号」 |
| `environment` | 否 | 环境名，默认 `dev` |
| `dataDir` | 否 | 网络断开时暂存执行结果的目录，默认 `./data` |

## 任务里可以做什么

处理类实现 `JobCenter\JobHandler`，中心每派一次任务就调用一次 `handle`。

- `$job->bind()`：读入这次执行带的参数。
- `$job->log()->info(...)`：写一条日志，任务中心执行详情里能看到。
- `$job->progress(50, '做到一半')`：上报进度。
- `$job->setResult(...)`：成功时交回结果。
- `$job->bindState()` / `$job->checkpoint()` / `$job->setNextState()`：读写这个任务的游标，下次执行还能接着用。
- 抛出 `JobCenter\RetryableException`：这次失败，并按调度上的重试策略再跑。
- 抛出 `JobCenter\NonRetryableException` 或其他异常：这次失败，不再重试。

执行器与中心短暂断开时，正在跑的任务不会停。重连后会把结果补报上去。任务已经跑完但中心还没恢复时，结果先写在 `dataDir` 里，中心恢复或执行器重启后再交。

## 在代码里触发任务

用的是管理端客户端密钥（任务中心「客户端」），不是上面的执行器凭据。地址是普通 HTTP，不要写成 `ws://`。

```php
$http = new JobCenter\Http\Client(new JobCenter\Http\Config(
    baseUrl: 'http://127.0.0.1:8080',
    clientId: '管理端客户端 ID',
    clientSecret: '管理端客户端密钥',
));

$svc = $http->findServiceByCode('sdk.demo');
$job = $http->findJobByCode($svc['id'], 'my.job');
$created = $http->triggerExecution($svc['id'], $job['id'], params: ['name' => 'world']);
$got = $http->getExecution($svc['id'], $job['id'], $created['execution_id']);
$logs = $http->getExecutionLogs($svc['id'], $job['id'], $created['execution_id']);
```

取消一次执行用 `cancelExecution`。日志是分段拉取的，没有实时推送。

| 配置 | 说明 |
|------|------|
| `baseUrl` | 任务中心 HTTP 地址，例如 `http://127.0.0.1:8080` |
| `clientId` / `clientSecret` | 管理端客户端 |
| `operatorId` / `operatorName` | 可选，记在审计里的操作者 |
| `timeoutSeconds` | 请求超时，默认 15 秒 |

## License

[Apache License 2.0](LICENSE)。
