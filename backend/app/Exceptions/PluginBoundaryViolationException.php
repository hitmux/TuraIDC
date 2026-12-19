<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * 插件 Provider 违反系统边界（如注册非授权路由、全局中间件或系统级调度）时抛出。
 */
class PluginBoundaryViolationException extends BusinessException
{
    /**
     * @param  array<string, mixed>|null  $context
     */
    public function __construct(string $message = '插件 Provider 违反系统边界限制，已拒绝激活', int $errorCode = 42200, int $httpStatus = 422, ?array $context = null)
    {
        parent::__construct($message, $errorCode, $httpStatus, $context);
    }
}
