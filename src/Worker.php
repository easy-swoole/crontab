<?php

declare(strict_types=1);

namespace EasySwoole\Crontab;

use EasySwoole\Crontab\Exception\SocketException;
use EasySwoole\Crontab\Internal\JobTable;
use EasySwoole\Crontab\Internal\Protocol;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Process\Socket\AbstractUnixProcess;
use Swoole\Coroutine\Socket;
use Throwable;

class Worker extends AbstractUnixProcess
{
    /** @var array<array-key, JobInterface> */
    private array $jobs;
    private JobTable $table;
    private mixed $onException = null;

    public function run(mixed $arg): void
    {
        $this->table = $arg['jobTable'];
        $this->jobs = $arg['jobs'];
        $this->onException = $arg['onException'];
        if ($arg['onWorkerStart'] !== null) {
            $arg['onWorkerStart']($this);
        }
        parent::run($arg);
    }

    public function onAccept(Socket $socket): void
    {
        $header = $socket->recvAll(4, 1.0);
        if ($header === false || strlen($header) !== 4) {
            $this->reject($socket, Response::STATUS_DISPATCH_FAILED);
            return;
        }
        $length = Protocol::bodyLength($header);
        if ($length === null) {
            $this->reject($socket, Response::STATUS_ILLEGAL_PACKAGE);
            return;
        }
        $body = $socket->recvAll($length, 1.0);
        if ($body === false || strlen($body) !== $length) {
            $this->reject($socket, Response::STATUS_DISPATCH_FAILED);
            return;
        }
        $request = Protocol::decodeRequest($body);
        if ($request === null) {
            $this->reject($socket, Response::STATUS_ILLEGAL_PACKAGE);
            return;
        }
        $command = $request['command'];
        if ($command !== Protocol::COMMAND_EXEC_JOB && $command !== Protocol::COMMAND_DISPATCH_JOB) {
            $this->reject($socket, Response::STATUS_UNKNOWN_COMMAND);
            return;
        }
        $name = $request['jobName'];
        if (!isset($this->jobs[$name])) {
            $this->reject($socket, Response::STATUS_JOB_NOT_EXIST);
            return;
        }

        $async = $command === Protocol::COMMAND_DISPATCH_JOB;
        $replyError = null;
        if ($async) {
            // ACK 发送失败也要先执行已接收的任务，再通知全局回调。
            $replyError = $this->reply($socket, new Response(Response::STATUS_ACCEPTED), $name);
        }

        $job = $this->jobs[$name];
        $this->table->recordStart($name);
        $jobError = null;
        $result = null;
        try {
            $result = $job->run();
        } catch (Throwable $error) {
            $jobError = $error;
            $this->table->recordError($name, $error->getMessage());
        }

        if (!$async) {
            $status = $jobError === null ? Response::STATUS_OK : Response::STATUS_JOB_EXEC_ERROR;
            $replyError = $this->reply($socket, new Response($status, $result), $name);
        }

        try {
            if ($replyError !== null) {
                $this->notify($replyError);
            }
        } finally {
            // 即使通信异常继续向外抛出，也要把原始业务异常交给任务。
            if ($jobError !== null) {
                $this->notifyJob($job, $jobError);
            }
        }
    }

    private function notifyJob(JobInterface $job, Throwable $error): void
    {
        try {
            $job->onException($error);
        } catch (Throwable $callbackError) {
            $this->notify($callbackError);
        }
    }

    private function notify(Throwable $error): void
    {
        if ($this->onException === null) {
            throw $error;
        }
        ($this->onException)($error);
    }

    private function reject(Socket $socket, int $status): void
    {
        $error = $this->reply($socket, new Response($status));
        if ($error !== null) {
            $this->notify($error);
        }
    }

    private function reply(Socket $socket, Response $response, ?string $name = null): ?SocketException
    {
        try {
            $packet = Protocol::response($response);
            $length = strlen($packet);
            $written = $socket->sendAll($packet, 1.0);
            if ($written === $length) {
                return null;
            }
            return new SocketException(sprintf(
                'crontab: worker reply failed for %s (status %d, sent %d/%d bytes): %s',
                $name ?? 'rejected request',
                $response->getStatus(),
                $written,
                $length,
                $socket->errMsg
            ), $socket->errCode);
        } finally {
            $socket->close();
        }
    }
}
