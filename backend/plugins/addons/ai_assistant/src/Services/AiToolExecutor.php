<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\AiAssistant\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiConversation;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiToolInvocation;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Tools\AiSchemaValidator;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Tools\AiTool;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Tools\AiToolContext;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Tools\AiToolRegistry;

/**
 * 工具执行器：风险分级 + 确认协议的唯一实现。
 *
 * 规则（写死在代码里，不依赖模型自觉）：
 * - read：立即执行；
 * - write：confirm 档位下生成待确认动作；auto_approve 档位下直接执行；
 * - dangerous：任何档位都必须用户确认（自动审批也不放行）；
 * - read_only 档位下 write/dangerous 一律拒绝并给出中文原因。
 */
final class AiToolExecutor
{
    private const MODE_ORDER = [
        AiConversation::MODE_READ_ONLY => 0,
        AiConversation::MODE_CONFIRM => 1,
        AiConversation::MODE_AUTO_APPROVE => 2,
    ];

    /** 不得落明文到 ai_tool_invocations.arguments 的敏感参数键 */
    private const SENSITIVE_ARGUMENT_KEYS = [
        'password',
        'password_confirmation',
        'old_password',
        'new_password',
        'secret',
        'api_key',
        'token',
    ];

    private const ENCRYPTED_SECRETS_KEY = '__encrypted_secrets';

    public function __construct(
        private readonly AiToolRegistry $registry,
        private readonly AiSchemaValidator $validator,
        private readonly AiConfig $config,
        private readonly AiConfirmToken $tokens,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{tool: string, risk: string, status: string, summary: string, data: mixed, pending: array<string, mixed>|null, invocation_id: int}
     */
    public function dispatch(AiToolContext $context, string $toolName, array $arguments, ?int $messageId = null): array
    {
        $tool = $this->registry->get($toolName);
        if (! $tool instanceof AiTool || ! $this->registry->isToolEnabled($toolName)) {
            return $this->outcome($toolName, 'read', 'failed', '该能力不存在或未授权，无法执行', null, 0);
        }

        $effectiveMode = $this->resolveEffectivePermissionMode($context->permissionMode);

        if ($effectiveMode === AiConversation::MODE_READ_ONLY && $tool->risk() !== AiTool::RISK_READ) {
            return $this->outcome(
                $toolName,
                $tool->risk(),
                'rejected',
                '当前处于「仅可查看」模式，不能执行该操作；请引导用户把权限切到「完全权限」',
                null,
                0,
            );
        }

        try {
            $clean = $this->validator->validate($tool->parameters(), $this->stripReserved($arguments));
        } catch (BusinessException $exception) {
            return $this->outcome($toolName, $tool->risk(), 'failed', $exception->getMessage(), null, 0);
        }

        $needsConfirm = $tool->risk() === AiTool::RISK_DANGEROUS
            || ($tool->risk() === AiTool::RISK_WRITE && $effectiveMode !== AiConversation::MODE_AUTO_APPROVE);

        if ($needsConfirm) {
            $invocation = $this->createPending($context, $tool, $clean, $messageId);
            $presented = $this->presentPending($invocation);

            return [
                'tool' => $tool->name(),
                'risk' => $tool->risk(),
                'status' => 'pending',
                'summary' => '等待用户确认：'.(string) ($presented['title'] ?? $tool->name()),
                'data' => [
                    'status' => 'awaiting_confirmation',
                    'action_id' => (int) $invocation->id,
                    'instruction' => '动作已挂起等待用户在确认卡片上点击确认，不要声称已经执行完成',
                ],
                'pending' => $presented,
                'invocation_id' => (int) $invocation->id,
            ];
        }

        return $this->executeNow($context, $tool, $clean, $messageId);
    }

    /**
     * 用户点击确认后执行。
     *
     * @return array{tool: string, risk: string, status: string, summary: string, data: mixed}
     */
    public function confirm(AiToolInvocation $invocation, string $token): array
    {
        $this->assertConfirmable($invocation, $token);

        [$conversation, $tool, $effectiveMode] = $this->assertLiveExecutionAllowed($invocation);

        $storedArguments = is_array($invocation->arguments) ? $invocation->arguments : [];
        $rawArguments = $this->restorePendingArguments($storedArguments);
        $scrubbedArguments = $this->scrubArgumentsForStorage($storedArguments);

        $this->claimPendingInvocation($invocation, $scrubbedArguments);

        $context = new AiToolContext(
            $invocation->user,
            $conversation,
            (string) ($conversation->channel ?: 'console'),
            $effectiveMode,
            'ai-confirm-'.$invocation->id,
            (string) $invocation->idempotency_key,
        );

        try {
            $clean = $this->validator->validate($tool->parameters(), $this->stripReserved($rawArguments));
        } catch (BusinessException $exception) {
            $this->markFailed($invocation, $exception->getMessage());

            return ['tool' => $tool->name(), 'risk' => $tool->risk(), 'status' => 'failed', 'summary' => $exception->getMessage(), 'data' => null];
        }

        return $this->runAndRecord($context, $tool, $clean, $invocation, AiToolInvocation::STATUS_CONFIRMED);
    }

    public function reject(AiToolInvocation $invocation): void
    {
        $scrubbedArguments = $this->scrubArgumentsForStorage(is_array($invocation->arguments) ? $invocation->arguments : []);

        $updated = AiToolInvocation::query()
            ->whereKey($invocation->getKey())
            ->where('status', AiToolInvocation::STATUS_PENDING)
            ->update([
                'status' => AiToolInvocation::STATUS_REJECTED,
                'arguments' => (string) json_encode($scrubbedArguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'confirmed_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new BusinessException('该操作已处理，请刷新页面', 40900, 409);
        }

        $invocation->refresh();
    }

    public function assertConfirmable(AiToolInvocation $invocation, string $token): void
    {
        if ($invocation->isProcessing()) {
            if ($invocation->lease_expires_at?->isPast()) {
                AiToolInvocation::query()
                    ->whereKey($invocation->getKey())
                    ->where('status', AiToolInvocation::STATUS_PROCESSING)
                    ->where('lease_expires_at', '<=', now())
                    ->update([
                        'status' => AiToolInvocation::STATUS_UNKNOWN,
                        'error_code' => 'processing_lease_expired',
                        'lease_expires_at' => null,
                        'updated_at' => now(),
                    ]);

                throw new BusinessException('该操作执行结果未知，请联系人工核对后再继续', 40900, 409);
            }

            throw new BusinessException('该操作正在处理中，请稍后查看结果', 40900, 409);
        }

        if (! $invocation->isPending()) {
            throw new BusinessException('该操作已处理，请刷新页面', 40900, 409);
        }

        $expiresAt = $invocation->created_at?->copy()->addMinutes($this->config->confirmTtlMinutes());
        if (! $expiresAt || $expiresAt->isPast()) {
            $scrubbedArguments = $this->scrubArgumentsForStorage(is_array($invocation->arguments) ? $invocation->arguments : []);
            $expired = AiToolInvocation::query()->whereKey($invocation->getKey())
                ->where('status', AiToolInvocation::STATUS_PENDING)
                ->update([
                    'status' => AiToolInvocation::STATUS_FAILED,
                    'arguments' => (string) json_encode($scrubbedArguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'error_code' => 'expired',
                    'updated_at' => now(),
                ]);
            $invocation->refresh();
            if ($expired !== 1) {
                if ($invocation->isProcessing()) {
                    throw new BusinessException('该操作正在处理中，请稍后查看结果', 40900, 409);
                }
                if ($invocation->status === AiToolInvocation::STATUS_UNKNOWN) {
                    throw new BusinessException('该操作执行结果未知，请联系人工核对后再继续', 40900, 409);
                }

                throw new BusinessException('该操作已处理，请刷新页面', 40900, 409);
            }

            throw new BusinessException('确认已超时，请让助手重新发起该操作', 40900, 409);
        }

        if (! $this->tokens->verify($invocation, $token)) {
            throw new BusinessException('确认凭证无效，请刷新页面后重试', 40300, 403);
        }
    }

    /**
     * 确认执行前的实时策略复检：AI 总开关、入口开关、会话未删除、工具启用白名单与实时权限档位。
     *
     * @return array{0: AiConversation, 1: AiTool, 2: string}
     */
    private function assertLiveExecutionAllowed(AiToolInvocation $invocation): array
    {
        if (! $this->config->enabled()) {
            throw new BusinessException('AI 助手未启用', 42200, 422);
        }

        $conversation = AiConversation::query()->find((int) $invocation->conversation_id);
        if (! $conversation instanceof AiConversation || (int) $conversation->status !== AiConversation::STATUS_ACTIVE) {
            throw new BusinessException('对话不存在或已删除，无法执行该操作', 40400, 404);
        }

        $channel = (string) ($conversation->channel ?: 'console');
        if (! $this->config->channelEnabled($channel)) {
            throw new BusinessException('当前入口未开放 AI 助手', 42200, 422);
        }

        $toolName = (string) $invocation->tool_name;
        $tool = $this->registry->get($toolName);
        if (! $tool instanceof AiTool || ! $this->registry->isToolEnabled($toolName)) {
            throw new BusinessException('该能力不存在或未授权，无法执行', 40300, 403);
        }

        $effectiveMode = $this->resolveEffectivePermissionMode((string) $conversation->permission_mode);
        if ($effectiveMode === AiConversation::MODE_READ_ONLY && $tool->risk() !== AiTool::RISK_READ) {
            throw new BusinessException('当前处于「仅可查看」模式，不能执行该操作', 40300, 403);
        }

        return [$conversation, $tool, $effectiveMode];
    }

    private function resolveEffectivePermissionMode(?string $requested): string
    {
        $max = $this->config->maxPermissionMode();
        $candidate = $requested !== null && in_array($requested, AiConversation::PERMISSION_MODES, true)
            ? $requested
            : $this->config->defaultPermissionMode();

        $maxOrder = self::MODE_ORDER[$max] ?? 2;
        $candidateOrder = self::MODE_ORDER[$candidate] ?? 1;

        return $candidateOrder <= $maxOrder ? $candidate : $max;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{tool: string, risk: string, status: string, summary: string, data: mixed, pending: array<string, mixed>|null, invocation_id: int}
     */
    private function executeNow(AiToolContext $context, AiTool $tool, array $arguments, ?int $messageId): array
    {
        $invocation = AiToolInvocation::query()->create([
            'conversation_id' => (int) $context->conversation->id,
            'message_id' => $messageId,
            'user_id' => $context->userId(),
            'tool_name' => $tool->name(),
            'risk' => $tool->risk(),
            // 绝不把密码等敏感参数明文落库；执行时使用内存中的 $arguments
            'arguments' => $this->scrubArgumentsForStorage($arguments),
            'status' => AiToolInvocation::STATUS_PROCESSING,
            'processing_started_at' => now(),
            'lease_expires_at' => now()->addMinutes(5),
            'idempotency_key' => 'ai-inv-'.Str::uuid()->toString(),
        ]);

        $executed = $this->runAndRecord($context, $tool, $arguments, $invocation, AiToolInvocation::STATUS_DONE);

        return [
            'tool' => $executed['tool'],
            'risk' => $executed['risk'],
            'status' => $executed['status'],
            'summary' => $executed['summary'],
            'data' => $executed['data'],
            'pending' => null,
            'invocation_id' => (int) $invocation->id,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{tool: string, risk: string, status: string, summary: string, data: mixed}
     */
    private function runAndRecord(
        AiToolContext $context,
        AiTool $tool,
        array $arguments,
        AiToolInvocation $invocation,
        string $successStatus,
    ): array {
        $startedAt = microtime(true);

        try {
            $result = $tool->run($context, $arguments);
            $summary = (string) ($result['summary'] ?? '已完成');
            $data = $result['data'] ?? null;

            $invocation->status = $successStatus;
            $invocation->result = ['summary' => $summary];
            $invocation->duration_ms = (int) round((microtime(true) - $startedAt) * 1000);
            $invocation->confirmed_at = now();
            $invocation->lease_expires_at = null;
            if (! $this->saveProcessingOutcome($invocation)) {
                $summary = '该调用已进入对账流程，请查看核对记录';
                $data = null;
            }
        } catch (BusinessException $exception) {
            $summary = $exception->getMessage();
            $data = null;
            // 传输层也会将超时、断连等不确定结果包装为 BusinessException。
            // 只有明确的业务拒绝可以判定失败，服务端故障必须交由人工核对。
            if ($exception->getErrorCode() >= 50000 && $tool->risk() !== AiTool::RISK_READ) {
                $summary = '操作结果未知，请联系人工核对，勿重复提交';
                $this->markUnknown($invocation, $summary);
            } else {
                $this->markFailed($invocation, $summary);
            }
        } catch (Throwable $exception) {
            // 第三方/上游异常统一中文兜底，原文只进日志
            report($exception);
            $summary = '操作结果未知，请联系人工核对，勿重复提交';
            $data = null;
            $this->markUnknown($invocation, $summary);
        }

        return [
            'tool' => $tool->name(),
            'risk' => $tool->risk(),
            'status' => in_array($invocation->status, [AiToolInvocation::STATUS_CONFIRMED, AiToolInvocation::STATUS_DONE], true)
                ? 'done'
                : ($invocation->status === AiToolInvocation::STATUS_UNKNOWN ? 'unknown' : 'failed'),
            'summary' => $summary,
            'data' => $data,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function createPending(AiToolContext $context, AiTool $tool, array $arguments, ?int $messageId): AiToolInvocation
    {
        $meta = array_merge($this->encodePendingArguments($arguments), [
            '__title' => $tool->title($arguments),
            '__description' => $tool->description(),
            '__summary' => $this->summarizeArguments($arguments),
            '__impact' => $tool->impact($arguments),
            '__amount_cents' => $tool->amountCents($arguments),
        ]);

        return AiToolInvocation::query()->create([
            'conversation_id' => (int) $context->conversation->id,
            'message_id' => $messageId,
            'user_id' => $context->userId(),
            'tool_name' => $tool->name(),
            'risk' => $tool->risk(),
            'arguments' => $meta,
            'status' => AiToolInvocation::STATUS_PENDING,
            'idempotency_key' => 'ai-inv-'.Str::uuid()->toString(),
        ]);
    }

    /**
     * 待确认阶段加密存放密码等敏感参数，明文绝不落库；确认/拒绝/过期时立即清除密文。
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function encodePendingArguments(array $arguments): array
    {
        $stored = [];
        $secrets = [];

        foreach ($arguments as $key => $value) {
            if (is_string($key) && $this->isSensitiveArgumentKey($key)) {
                $secrets[$key] = $value;
                $stored[$key] = '[REDACTED]';

                continue;
            }

            $stored[$key] = $value;
        }

        if ($secrets !== []) {
            $stored[self::ENCRYPTED_SECRETS_KEY] = Crypt::encryptString(
                (string) json_encode($secrets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            );
        }

        return $stored;
    }

    /**
     * 确认执行时从加密载荷还原敏感参数（仅存于内存）。
     *
     * @param  array<string, mixed>  $storedArguments
     * @return array<string, mixed>
     */
    private function restorePendingArguments(array $storedArguments): array
    {
        $encrypted = $storedArguments[self::ENCRYPTED_SECRETS_KEY] ?? null;
        unset($storedArguments[self::ENCRYPTED_SECRETS_KEY]);

        if (! is_string($encrypted) || trim($encrypted) === '') {
            return $storedArguments;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new BusinessException('待确认参数解密失败，请重新发起该操作', 42200, 422);
        }

        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                $storedArguments[$key] = $value;
            }
        }

        return $storedArguments;
    }

    /**
     * 清除密文载荷并掩码所有敏感参数键，用于落盘审计。
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function scrubArgumentsForStorage(array $arguments): array
    {
        unset($arguments[self::ENCRYPTED_SECRETS_KEY]);

        $scrubbed = [];
        foreach ($arguments as $key => $value) {
            if (is_string($key) && $this->isSensitiveArgumentKey($key)) {
                $scrubbed[$key] = '[REDACTED]';

                continue;
            }

            $scrubbed[$key] = is_array($value) ? $this->scrubArgumentsForStorage($value) : $value;
        }

        return $scrubbed;
    }

    private function isSensitiveArgumentKey(string $key): bool
    {
        $normalized = strtolower(trim($key));
        if ($normalized === '' || str_starts_with($normalized, '__')) {
            return false;
        }

        if (in_array($normalized, self::SENSITIVE_ARGUMENT_KEYS, true)) {
            return true;
        }

        return str_contains($normalized, 'password') || str_contains($normalized, 'secret');
    }

    /**
     * @return array<string, mixed>
     */
    private function presentPending(AiToolInvocation $invocation): array
    {
        $arguments = is_array($invocation->arguments) ? $invocation->arguments : [];
        $token = $this->tokens->issue($invocation);

        $invocation->confirm_token_hash = $this->tokens->hash($token);
        $invocation->save();

        return [
            'id' => (int) $invocation->id,
            'tool' => (string) $invocation->tool_name,
            'risk' => (string) $invocation->risk,
            'title' => (string) ($arguments['__title'] ?? $invocation->tool_name),
            'description' => (string) ($arguments['__description'] ?? ''),
            'arguments_summary' => (string) ($arguments['__summary'] ?? ''),
            'impact' => (string) ($arguments['__impact'] ?? ''),
            'amount_cents' => is_numeric($arguments['__amount_cents'] ?? null) ? (int) $arguments['__amount_cents'] : null,
            'expires_at' => (string) ($invocation->created_at?->copy()->addMinutes($this->config->confirmTtlMinutes())->format('Y-m-d H:i:s') ?? ''),
            'confirm_token' => $token,
        ];
    }

    /**
     * 去掉确认卡片用的元字段，只把业务参数交给工具。
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function stripReserved(array $arguments): array
    {
        $clean = [];
        foreach ($arguments as $key => $value) {
            if (is_string($key) && str_starts_with($key, '__')) {
                continue;
            }
            $clean[$key] = $value;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function summarizeArguments(array $arguments): string
    {
        $parts = [];
        foreach ($arguments as $key => $value) {
            if (is_string($key) && $this->isSensitiveArgumentKey($key)) {
                $parts[] = $key.'=******';

                continue;
            }
            if (is_scalar($value) || $value === null) {
                $parts[] = $key.'='.(string) $value;

                continue;
            }
            $parts[] = $key.'='.(string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        return implode('，', $parts);
    }

    private function markFailed(AiToolInvocation $invocation, string $reason): void
    {
        $invocation->status = AiToolInvocation::STATUS_FAILED;
        $invocation->result = ['summary' => $reason];
        $invocation->error_code = 'tool_failed';
        $invocation->lease_expires_at = null;
        $invocation->confirmed_at = now();
        $this->saveProcessingOutcome($invocation);
    }

    private function markUnknown(AiToolInvocation $invocation, string $reason): void
    {
        $invocation->status = AiToolInvocation::STATUS_UNKNOWN;
        $invocation->error_code = 'external_result_unknown';
        $invocation->result = ['summary' => $reason];
        $invocation->lease_expires_at = null;
        $invocation->confirmed_at = now();
        $this->saveProcessingOutcome($invocation);
    }

    /** 过期租约或人工对账已经改变状态时，慢请求不得覆盖新的审计结论。 */
    private function saveProcessingOutcome(AiToolInvocation $invocation): bool
    {
        $changed = AiToolInvocation::query()->whereKey($invocation->getKey())
            ->where('status', AiToolInvocation::STATUS_PROCESSING)
            ->update($invocation->getDirty());
        $invocation->refresh();

        return $changed === 1;
    }

    /**
     * @param  array<string, mixed>  $scrubbedArguments
     */
    private function claimPendingInvocation(AiToolInvocation $invocation, array $scrubbedArguments): void
    {
        $now = now();
        $claimed = AiToolInvocation::query()
            ->whereKey($invocation->getKey())
            ->where('status', AiToolInvocation::STATUS_PENDING)
            ->update([
                'status' => AiToolInvocation::STATUS_PROCESSING,
                'arguments' => (string) json_encode($scrubbedArguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'processing_started_at' => $now,
                'lease_expires_at' => $now->copy()->addMinutes(5),
                'updated_at' => $now,
            ]);

        if ($claimed === 1) {
            $invocation->refresh();

            return;
        }

        $current = AiToolInvocation::query()->find($invocation->getKey());
        if ($current?->isProcessing() && $current->lease_expires_at?->isPast()) {
            AiToolInvocation::query()
                ->whereKey($invocation->getKey())
                ->where('status', AiToolInvocation::STATUS_PROCESSING)
                ->where('lease_expires_at', '<=', $now)
                ->update([
                    'status' => AiToolInvocation::STATUS_UNKNOWN,
                    'error_code' => 'processing_lease_expired',
                    'lease_expires_at' => null,
                    'updated_at' => $now,
                ]);
        }

        throw new BusinessException('该操作已被其他请求领取或结果未知，请联系人工核对', 40900, 409);
    }

    /**
     * @return array{tool: string, risk: string, status: string, summary: string, data: mixed, pending: null, invocation_id: int}
     */
    private function outcome(string $tool, string $risk, string $status, string $summary, mixed $data, int $invocationId): array
    {
        return [
            'tool' => $tool,
            'risk' => $risk,
            'status' => $status,
            'summary' => $summary,
            'data' => $data,
            'pending' => null,
            'invocation_id' => $invocationId,
        ];
    }
}
