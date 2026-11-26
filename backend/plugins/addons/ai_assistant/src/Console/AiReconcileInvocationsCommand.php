<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\AiAssistant\Console;

use App\Support\SensitiveDataSanitizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiToolInvocation;

/** 仅收敛本地状态，不重新执行工具或联系上游；人工核对入口仅向 Artisan 运维开放。 */
final class AiReconcileInvocationsCommand extends Command
{
    protected $signature = 'ai:reconcile-invocations
        {--invocation= : 已完成人工核对的调用编号}
        {--outcome= : 人工核实结果：confirmed 或 failed}
        {--reason= : 核对依据，不得包含凭据或密码}';

    protected $description = '将过期 AI 调用标记为未知，或登记人工核对后的最终结果';

    public function handle(): int
    {
        $id = $this->option('invocation');
        $outcome = $this->option('outcome');
        $reason = trim((string) $this->option('reason'));
        if ($id === null && $outcome === null && $reason === '') {
            $changed = AiToolInvocation::query()
                ->where('status', AiToolInvocation::STATUS_PROCESSING)
                ->where('lease_expires_at', '<=', now())
                ->update([
                    'status' => AiToolInvocation::STATUS_UNKNOWN,
                    'error_code' => 'processing_lease_expired',
                    'lease_expires_at' => null,
                    'updated_at' => now(),
                ]);
            $this->info('已将 '.$changed.' 条过期调用标记为 unknown，未执行任何工具。');

            return self::SUCCESS;
        }

        if (! ctype_digit((string) $id) || (int) $id < 1
            || ! in_array($outcome, [AiToolInvocation::STATUS_CONFIRMED, AiToolInvocation::STATUS_FAILED], true)
            || $reason === '' || mb_strlen($reason) > 1000) {
            $this->error('人工核对须同时提供有效 invocation、outcome（confirmed/failed）及 1 至 1000 字的 reason。');

            return self::FAILURE;
        }

        $changed = DB::transaction(function () use ($id, $outcome, $reason): int {
            $invocation = AiToolInvocation::query()->lockForUpdate()->find((int) $id);
            if (! $invocation instanceof AiToolInvocation || $invocation->status !== AiToolInvocation::STATUS_UNKNOWN) {
                return 0;
            }
            $result = (array) $invocation->result;
            $result['reconciliation'] = [
                'source' => 'artisan',
                'outcome' => $outcome,
                'reason' => SensitiveDataSanitizer::sanitizeText($reason),
                'recorded_at' => now()->toIso8601String(),
            ];

            return AiToolInvocation::query()->whereKey((int) $id)
                ->where('status', AiToolInvocation::STATUS_UNKNOWN)
                ->update([
                    'status' => $outcome,
                    'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'error_code' => $outcome === AiToolInvocation::STATUS_FAILED ? 'reconciled_failed' : null,
                    'confirmed_at' => now(),
                    'lease_expires_at' => null,
                    'updated_at' => now(),
                ]);
        });
        if ($changed !== 1) {
            $this->error('仅允许收口当前状态为 unknown 的调用；记录不存在或已被处理。');

            return self::FAILURE;
        }
        $this->info('人工核对结果已登记，未执行任何工具。');

        return self::SUCCESS;
    }
}
