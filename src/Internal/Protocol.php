<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Internal;

use EasySwoole\Crontab\Protocol\Response;
use JsonException;

/** @internal 四字节网络序包体长度 + UTF-8 JSON。 */
final class Protocol
{
    public const COMMAND_EXEC_JOB = 1;
    public const COMMAND_DISPATCH_JOB = 2;
    public const MAX_PACKAGE_SIZE = 2 * 1024 * 1024;
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public static function bodyLength(string $header): ?int
    {
        if (strlen($header) !== 4) {
            return null;
        }
        $length = unpack('N', $header)[1];
        return $length > 0 && $length <= self::MAX_PACKAGE_SIZE - 4 ? $length : null;
    }

    public static function request(int $command, string $jobName): string
    {
        $body = json_encode(['command' => $command, 'jobName' => $jobName], self::JSON_FLAGS);
        if (strlen($body) + 4 > self::MAX_PACKAGE_SIZE) {
            throw new \LengthException('crontab request is too large');
        }
        return pack('N', strlen($body)) . $body;
    }

    /** @return array{command: int, jobName: string}|null */
    public static function decodeRequest(string $body): ?array
    {
        $data = json_decode($body, true, 4);
        if (!is_int($data['command'] ?? null) || !is_string($data['jobName'] ?? null) || $data['jobName'] === '') {
            return null;
        }
        return ['command' => $data['command'], 'jobName' => $data['jobName']];
    }

    public static function response(Response $response): string
    {
        $result = $response->getResult();
        if (is_string($result) && strlen($result) > self::MAX_PACKAGE_SIZE - 4) {
            return self::response(new Response(Response::STATUS_RESULT_TOO_LARGE));
        }
        try {
            $body = json_encode([
                'status' => $response->getStatus(),
                'result' => $result,
                'msg' => $response->getMsg(),
            ], self::JSON_FLAGS);
        } catch (JsonException) {
            return self::response(new Response(Response::STATUS_RESULT_ENCODE_ERROR));
        }
        if (strlen($body) + 4 > self::MAX_PACKAGE_SIZE) {
            return self::response(new Response(Response::STATUS_RESULT_TOO_LARGE));
        }
        return pack('N', strlen($body)) . $body;
    }

    public static function decodeResponse(string $body, int $command): ?Response
    {
        $data = json_decode($body, true, 4);
        if (!is_int($data['status'] ?? null) || !array_key_exists('result', $data) || !array_key_exists('msg', $data)) {
            return null;
        }
        $status = $data['status'];
        $result = $data['result'];
        $msg = $data['msg'];
        if (($result !== null && ($status !== Response::STATUS_OK || (!is_string($result) && !is_int($result))))
            || ($msg !== null && !is_string($msg))) {
            return null;
        }
        $valid = match ($status) {
            Response::STATUS_ILLEGAL_PACKAGE, Response::STATUS_DISPATCH_FAILED,
            Response::STATUS_UNKNOWN_COMMAND, Response::STATUS_JOB_NOT_EXIST => true,
            Response::STATUS_ACCEPTED => $command === self::COMMAND_DISPATCH_JOB,
            Response::STATUS_OK, Response::STATUS_JOB_EXEC_ERROR, Response::STATUS_RESULT_ENCODE_ERROR,
            Response::STATUS_RESULT_TOO_LARGE => $command === self::COMMAND_EXEC_JOB,
            default => false,
        };
        return $valid ? new Response($status, $result, $msg) : null;
    }
}
