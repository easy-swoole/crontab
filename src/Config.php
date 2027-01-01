<?php

declare(strict_types=1);

namespace EasySwoole\Crontab;

class Config
{
    private string $serverName = 'EasySwoole';
    private string $tempDir;
    private mixed $onException = null;
    private mixed $onWorkerStart = null;

    public function __construct(?array $data = null)
    {
        $this->tempDir = getcwd();
        if (isset($data['serverName'])) {
            $this->setServerName($data['serverName']);
        }
        if (isset($data['tempDir']) && $data['tempDir'] !== '') {
            $this->setTempDir($data['tempDir']);
        }
        if (isset($data['onException'])) {
            $this->setOnException($data['onException']);
        }
        if (isset($data['onWorkerStart'])) {
            $this->setOnWorkerStart($data['onWorkerStart']);
        }
    }

    public function getServerName(): string
    {
        return $this->serverName;
    }

    public function setServerName(string $serverName): void
    {
        $this->serverName = $serverName;
    }

    public function getTempDir(): string
    {
        return $this->tempDir;
    }

    public function setTempDir(string $tempDir): void
    {
        $this->tempDir = $tempDir;
    }

    public function getOnException(): ?callable
    {
        return $this->onException;
    }

    public function setOnException(callable $onException): void
    {
        $this->onException = $onException;
    }

    public function getOnWorkerStart(): ?callable
    {
        return $this->onWorkerStart;
    }

    public function setOnWorkerStart(callable $onWorkerStart): void
    {
        $this->onWorkerStart = $onWorkerStart;
    }
}
