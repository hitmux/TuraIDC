<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\AiAssistant\Services;

use App\Exceptions\BusinessException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiUsageDaily;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Integrations\Data\AiUsage;

/**
 * 额度与熔断：用户日额度、全站日额度、全站日成本三道闸。
 *
 * 计数落 ai_usage_daily（按天按用户一行），不依赖 Redis，天然可对账。
 * 超限不抛 500，而是 42900 + 中文提示，前端据此提示「明天再来」。
 */
final class AiQuotaService
{
    public function __construct(private readonly AiConfig $config) {}

    /**
     * @return array{daily_messages: int, daily_tokens: int, used_messages: int, used_tokens: int, resets_at: string|null}
     */
    public function snapshot(User $user): array
    {
        $row = $this->todayRow((int) $user->id);

        return [
            'daily_messages' => $this->config->userDailyMessages(),
            'daily_tokens' => $this->config->userDailyTokens(),
            'used_messages' => (int) ($row?->messages ?? 0),
            'used_tokens' => (int) (($row?->prompt_tokens ?? 0) + ($row?->completion_tokens ?? 0)),
            'resets_at' => now()->addDay()->startOfDay()->format('Y-m-d H:i:s'),
        ];
    }

    public function assertWithinQuota(User $user): void
    {
        $snapshot = $this->snapshot($user);
        $maxMessages = $snapshot['daily_messages'];
        $maxTokens = $snapshot['daily_tokens'];

        if ($maxMessages > 0 && $snapshot['used_messages'] >= $maxMessages) {
            throw new BusinessException('今日 AI 对话次数已用完，请明天再试', 42900, 429);
        }
        if ($maxTokens > 0 && $snapshot['used_tokens'] >= $maxTokens) {
            throw new BusinessException('今日 AI 用量已用完，请明天再试', 42900, 429);
        }

        $this->assertGlobalBudget();
    }

    /**
     * 校验额度并在启用了每日次数上限时以原子条件更新预占 1 条消息额度，防止并发穿透日限额。
     *
     * @return string|null 预占成功时返回对应日期（YYYY-MM-DD）；未启用次数上限时返回 null
     */
    public function reserveWithinQuota(User $user): ?string
    {
        $snapshot = $this->snapshot($user);
        $maxMessages = $snapshot['daily_messages'];
        $maxTokens = $snapshot['daily_tokens'];

        if ($maxTokens > 0 && $snapshot['used_tokens'] >= $maxTokens) {
            throw new BusinessException('今日 AI 用量已用完，请明天再试', 42900, 429);
        }

        $this->assertGlobalBudget();

        if ($maxMessages <= 0) {
            return null;
        }

        $userId = (int) $user->id;
        $today = now()->toDateString();
        $this->ensureDayRow($userId, $today);

        $reserved = AiUsageDaily::query()
            ->where('day', $today)
            ->where('user_id', $userId)
            ->where('messages', '<', $maxMessages)
            ->increment('messages', 1, ['updated_at' => now()]);

        if ($reserved !== 1) {
            throw new BusinessException('今日 AI 对话次数已用完，请明天再试', 42900, 429);
        }

        return $today;
    }

    /**
     * 调用异常未完成时释放预占的消息额度。
     */
    public function releaseReservedMessage(User $user, string $day): void
    {
        AiUsageDaily::query()
            ->where('day', $day)
            ->where('user_id', (int) $user->id)
            ->where('messages', '>', 0)
            ->decrement('messages', 1, ['updated_at' => now()]);
    }

    public function assertGlobalBudget(): void
    {
        $today = now()->toDateString();
        $totals = AiUsageDaily::query()
            ->where('day', $today)
            ->selectRaw('COALESCE(SUM(prompt_tokens + completion_tokens), 0) AS tokens, COALESCE(SUM(cost_cents), 0) AS cost')
            ->first();

        $tokens = (int) ($totals->tokens ?? 0);
        $cost = (int) ($totals->cost ?? 0);

        $maxTokens = $this->config->globalDailyTokens();
        if ($maxTokens > 0 && $tokens >= $maxTokens) {
            throw new BusinessException('站点今日 AI 总额度已用尽，请明天再试或联系管理员', 42900, 429);
        }

        $maxCost = $this->config->globalDailyCostCents();
        if ($maxCost > 0 && $cost >= $maxCost) {
            throw new BusinessException('站点今日 AI 成本已达上限，请明天再试或联系管理员', 42900, 429);
        }
    }

    public function record(User $user, AiUsage $usage, int $messageDelta = 1, ?string $day = null): void
    {
        $userId = (int) $user->id;
        $targetDay = $day !== null && trim($day) !== '' ? trim($day) : now()->toDateString();
        $this->ensureDayRow($userId, $targetDay);

        $promptTokens = max($usage->promptTokens, 0);
        $completionTokens = max($usage->completionTokens, 0);
        $tokens = $promptTokens + $completionTokens;
        $cost = (int) ceil($tokens / 1000 * $this->config->costPerThousandTokensCents());
        $messagesIncrement = max($messageDelta, 0);

        AiUsageDaily::query()
            ->where('day', $targetDay)
            ->where('user_id', $userId)
            ->incrementEach([
                'messages' => $messagesIncrement,
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'cost_cents' => $cost,
            ], ['updated_at' => now()]);
    }

    private function ensureDayRow(int $userId, string $day): void
    {
        $now = now();
        DB::table('ai_usage_daily')->insertOrIgnore([
            'day' => $day,
            'user_id' => $userId,
            'messages' => 0,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'cost_cents' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function todayRow(int $userId): ?AiUsageDaily
    {
        return AiUsageDaily::query()
            ->where('day', now()->toDateString())
            ->where('user_id', $userId)
            ->first();
    }
}
