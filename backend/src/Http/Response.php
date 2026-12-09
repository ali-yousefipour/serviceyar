<?php

declare(strict_types=1);

namespace ServiceYar\Http;

final class Response
{
    public static function json(array $payload, int $status = 200): never
    {
        \ServiceYar\Monitoring\AuditContext::response($payload,$status);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        exit;
    }
}
