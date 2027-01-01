<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Protocol;

final readonly class Response
{
    public const STATUS_OK = 0;
    public const STATUS_ACCEPTED = 1;
    public const STATUS_PACKAGE_READ_TIMEOUT = 101;
    public const STATUS_ILLEGAL_PACKAGE = 102;
    public const STATUS_DISPATCH_FAILED = 103;
    public const STATUS_RESULT_UNKNOWN = 104;
    public const STATUS_UNKNOWN_COMMAND = 201;
    public const STATUS_JOB_NOT_EXIST = 301;
    public const STATUS_JOB_EXEC_ERROR = 302;
    public const STATUS_RESULT_ENCODE_ERROR = 303;
    public const STATUS_RESULT_TOO_LARGE = 304;

    public function __construct(
        private int $status,
        private string|int|null $result = null,
        private ?string $msg = null
    ) {
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getResult(): string|int|null
    {
        return $this->result;
    }

    public function getMsg(): ?string
    {
        return $this->msg;
    }

    public function isSuccess(): bool
    {
        return $this->status === self::STATUS_OK;
    }

    public function isAccepted(): bool
    {
        return $this->status === self::STATUS_ACCEPTED;
    }

    public function isUnknown(): bool
    {
        return $this->status === self::STATUS_PACKAGE_READ_TIMEOUT || $this->status === self::STATUS_RESULT_UNKNOWN;
    }

    public static function getReasonPhrase(int $status): string
    {
        return match ($status) {
            self::STATUS_OK => 'OK',
            self::STATUS_ACCEPTED => 'crontab: job accepted',
            self::STATUS_PACKAGE_READ_TIMEOUT => 'crontab: reply timed out, outcome unknown',
            self::STATUS_ILLEGAL_PACKAGE => 'crontab: illegal package',
            self::STATUS_DISPATCH_FAILED => 'crontab: job dispatch failed',
            self::STATUS_RESULT_UNKNOWN => 'crontab: outcome unknown',
            self::STATUS_UNKNOWN_COMMAND => 'crontab: unknown command',
            self::STATUS_JOB_NOT_EXIST => 'crontab: job not found on this worker',
            self::STATUS_JOB_EXEC_ERROR => 'crontab: job execution failed',
            self::STATUS_RESULT_ENCODE_ERROR => 'crontab: job completed but result encoding failed',
            self::STATUS_RESULT_TOO_LARGE => 'crontab: job completed but result is too large',
            default => '',
        };
    }
}
