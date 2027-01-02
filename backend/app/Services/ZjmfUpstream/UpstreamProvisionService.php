<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\ClientServiceConsole\ServiceVncService;
use App\Services\Provisioning\ProvisionService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 上游模块命令（被魔方财务对接）：/provision/default。
 *
 * 魔方财务通过 func 分发全部模块命令：create/suspend/unsuspend/terminate 走生命周期，
 * on/off/reboot/hard_off/hard_reboot/vnc/status/reinstall/crack_pass/rescueSystem
 * （参考服务端拼写为 rescue_system，两种都接受）走实例操作。
 * id 为 TuraIDC 的 Service id（魔方财务本地存为 dcimid）。
 *
 * 未知 func 必须返回业务失败：魔方对 status=200 一律判定命令成功，
 * 静默受理会让面板按钮"点了没反应"且无任何提示。
 */
class UpstreamProvisionService
{
    public function __construct(
        private readonly ProvisionService $provisioning,
        private readonly ServicePowerService $power,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{status:int,msg:string}
     */
    public function execute(User $user, array $data): array
    {
        $serviceId = (int) ($data['id'] ?? 0);
        $func = strtolower(trim((string) ($data['func'] ?? '')));

        $service = Service::query()
            ->where('user_id', (int) $user->id)
            ->find($serviceId);

        if (! $service instanceof Service) {
            return ['status' => 400, 'msg' => '服务不存在'];
        }

        return match ($func) {
            'create' => $this->create($service),
            'suspend', 'unsuspend', 'terminate' => $this->executeLifecycleWithRenewLock($user, (int) $service->id, $func, $data),

            // 电源动作：动作键与 ClientServiceConsoleService::POWER_ACTIONS 一致
            'on', 'off', 'reboot', 'hard_off', 'hard_reboot' => $this->powerAction($service, $func),

            // VNC：魔方读取 data.url
            'vnc' => $this->vnc($user, $service),

            // 电源状态：魔方读取 data.status + data.des
            'status' => $this->status($user, $service),

            // 重装：魔方传 os（上游 OS id）与可选 port/format_data_disk
            'reinstall' => $this->reinstall($user, $service, $data),

            // 改密：魔方传 password
            'crack_pass' => $this->crackPass($user, $service, $data),

            // 救援系统：客户端发 rescueSystem，参考服务端认 rescue_system
            'rescuesystem', 'rescue_system' => $this->rescue($user, $service, $data),

            default => ['status' => 400, 'msg' => '不支持的模块命令：'.$func],
        };
    }

    /**
     * 实例操作统一异常兜底：内层服务抛出的业务异常转成协议内的 400 + 中文 msg。
     *
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    private function run(callable $callback, string $failMessage): array
    {
        try {
            return $callback();
        } catch (\Throwable $exception) {
            Log::warning('[zjmf-upstream] 模块命令失败', [
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return [
                'status' => 400,
                'msg' => $exception->getMessage() !== '' ? $exception->getMessage() : $failMessage,
            ];
        }
    }

    /**
     * @return array{status:int,msg:string}
     */
    private function powerAction(Service $service, string $action): array
    {
        $user = $service->user;
        if (! $user instanceof User) {
            return ['status' => 400, 'msg' => '服务所属用户不存在'];
        }

        $result = $this->run(
            fn (): array => $this->power->powerActionForUser($user, (int) $service->id, $action),
            '电源指令提交失败'
        );

        if ((int) ($result['status'] ?? 0) === 400) {
            return ['status' => 400, 'msg' => (string) ($result['msg'] ?? '电源指令提交失败')];
        }

        return ['status' => 200, 'msg' => (string) ($result['message'] ?? '指令已提交')];
    }

    /**
     * @return array{status:int,msg:string,data?:array<string,mixed>}
     */
    private function vnc(User $user, Service $service): array
    {
        $result = $this->run(
            fn (): array => app(ServiceVncService::class)->getVncUrlForUser($user, (int) $service->id),
            '获取VNC链接失败'
        );

        if ((int) ($result['status'] ?? 0) === 400) {
            return ['status' => 400, 'msg' => (string) ($result['msg'] ?? '获取VNC链接失败')];
        }

        $url = trim((string) ($result['url'] ?? ''));
        if ($url === '') {
            return ['status' => 400, 'msg' => '上游未返回VNC链接'];
        }

        return [
            'status' => 200,
            'msg' => (string) ($result['message'] ?? '获取VNC链接成功'),
            'data' => ['url' => $url],
        ];
    }

    /**
     * @return array{status:int,msg:string,data:array<string,mixed>}
     */
    private function status(User $user, Service $service): array
    {
        $result = $this->run(
            fn (): array => $this->power->getModuleStatusForUser($user, (int) $service->id, 'host'),
            '状态读取失败'
        );

        if ((int) ($result['status'] ?? 0) === 400) {
            return [
                'status' => 200,
                'msg' => (string) ($result['msg'] ?? '状态读取失败'),
                'data' => ['status' => 'unknown', 'des' => '未知'],
            ];
        }

        $state = strtolower(trim((string) ($result['status'] ?? '')));
        $description = trim((string) ($result['description'] ?? ''));

        return [
            'status' => 200,
            'msg' => $description,
            'data' => [
                'status' => $state !== '' ? $state : 'unknown',
                'des' => $description !== '' ? $description : '未知',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status:int,msg:string}
     */
    private function reinstall(User $user, Service $service, array $data): array
    {
        $osId = trim((string) ($data['os'] ?? $data['os_id'] ?? ''));
        if ($osId === '' || $osId === '0') {
            return ['status' => 400, 'msg' => '请选择操作系统'];
        }

        $result = $this->run(
            fn (): array => $this->power->reinstallForUser($user, (int) $service->id, ['os_id' => $osId]),
            '重装系统发起失败'
        );

        if ((int) ($result['status'] ?? 0) === 400) {
            return ['status' => 400, 'msg' => (string) ($result['msg'] ?? '重装系统发起失败')];
        }

        if (($rejected = $this->rejectSecondVerify($result, '重装')) !== null) {
            return $rejected;
        }

        return ['status' => 200, 'msg' => (string) ($result['message'] ?? '重装系统任务已提交')];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status:int,msg:string}
     */
    private function crackPass(User $user, Service $service, array $data): array
    {
        $password = trim((string) ($data['password'] ?? ''));
        if ($password === '') {
            return ['status' => 400, 'msg' => '密码不能为空'];
        }

        $result = $this->run(
            fn (): array => $this->power->resetPasswordForUser($user, (int) $service->id, ['password' => $password]),
            '重置密码发起失败'
        );

        if ((int) ($result['status'] ?? 0) === 400) {
            return ['status' => 400, 'msg' => (string) ($result['msg'] ?? '重置密码发起失败')];
        }

        if (($rejected = $this->rejectSecondVerify($result, '改密')) !== null) {
            return $rejected;
        }

        return ['status' => 200, 'msg' => (string) ($result['message'] ?? '重置密码指令已提交')];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status:int,msg:string}
     */
    private function rescue(User $user, Service $service, array $data): array
    {
        $system = trim((string) ($data['system'] ?? '1'));
        $system = in_array($system, ['1', '2'], true) ? $system : '1';

        $result = $this->run(
            fn (): array => $this->power->rescueForUser($user, (int) $service->id, ['system' => $system]),
            '进入救援模式失败'
        );

        if ((int) ($result['status'] ?? 0) === 400) {
            return ['status' => 400, 'msg' => (string) ($result['msg'] ?? '进入救援模式失败')];
        }

        if (($rejected = $this->rejectSecondVerify($result, '救援')) !== null) {
            return $rejected;
        }

        return ['status' => 200, 'msg' => (string) ($result['message'] ?? '救援模式指令已提交')];
    }

    /**
     * 上游要求二次验证时操作尚未受理：魔方对 status=200 一律判定成功，
     * 必须把「未受理」明确回报成 400，不能假装指令已提交。
     *
     * @param  array<string, mixed>  $result
     * @return array{status:int,msg:string}|null
     */
    private function rejectSecondVerify(array $result, string $actionLabel): ?array
    {
        if (empty($result['second_verify'])) {
            return null;
        }

        return ['status' => 400, 'msg' => '上游要求二次验证，'.$actionLabel.'尚未受理'];
    }

    /**
     * 与 ServiceRenewService 共享 lock:renew:service:{id}，防止上游生命周期操作与续费并发竞态；
     * 上游同步与行锁校验由 DownstreamLifecycleService 统一执行并 fail-closed。
     *
     * @param  array<string, mixed>  $data
     * @return array{status:int,msg:string}
     */
    private function executeLifecycleWithRenewLock(User $user, int $serviceId, string $action, array $data): array
    {
        try {
            return Cache::lock("lock:renew:service:{$serviceId}", 180)
                ->block(5, fn (): array => app(DownstreamLifecycleService::class)->execute($user, $serviceId, $action, $data));
        } catch (LockTimeoutException) {
            return ['status' => 400, 'msg' => '服务正在续费或执行生命周期操作，请稍后再试'];
        }
    }

    /**
     * @return array{status:int,msg:string}
     */
    private function create(Service $service): array
    {
        try {
            return Cache::lock("lock:renew:service:{$service->id}", 60)->block(5, function () use ($service): array {
                $validation = DB::transaction(function () use ($service): array {
                    $lockedService = Service::query()->lockForUpdate()->find((int) $service->id);
                    if (! $lockedService instanceof Service) {
                        return ['error' => ['status' => 400, 'msg' => '服务不存在']];
                    }

                    $status = (int) $lockedService->status;

                    if ($status === ServiceStatus::ACTIVE) {
                        return ['done' => ['status' => 200, 'msg' => '服务已开通']];
                    }

                    // 仅允许「开通中」的服务被 create 指令开通。
                    // 暂停(SUSPENDED)/到期(EXPIRED)/取消(CANCELLED)的服务不可用该指令复活，避免免费续期与复活已取消服务。
                    if ($status !== ServiceStatus::PENDING) {
                        return ['error' => ['status' => 400, 'msg' => '服务状态不支持开通']];
                    }

                    // 严格白名单校验：必须存在已支付账单；若关联订单存在，订单也必须处于已支付状态，
                    // 防止未支付、逾期、已取消或已退款账单/订单借由上游 create 指令免费开通服务。
                    $invoice = (int) ($lockedService->invoice_id ?? 0) > 0
                        ? Invoice::query()->lockForUpdate()->find((int) $lockedService->invoice_id)
                        : $lockedService->invoice()->lockForUpdate()->first();
                    if (! $invoice instanceof Invoice) {
                        return ['error' => ['status' => 400, 'msg' => '服务缺少关联账单']];
                    }

                    if ((int) $invoice->status !== InvoiceStatus::PAID) {
                        return ['error' => ['status' => 400, 'msg' => '账单未支付，无法开通']];
                    }

                    $order = (int) ($lockedService->order_id ?? 0) > 0
                        ? Order::query()->lockForUpdate()->find((int) $lockedService->order_id)
                        : $lockedService->order()->lockForUpdate()->first();
                    if ($order instanceof Order && (int) $order->status !== OrderStatus::PAID) {
                        return ['error' => ['status' => 400, 'msg' => '订单状态未支付，无法开通']];
                    }

                    return ['invoice' => $invoice];
                });

                if (isset($validation['done'])) {
                    return $validation['done'];
                }
                if (isset($validation['error'])) {
                    return $validation['error'];
                }

                /** @var Invoice $invoice */
                $invoice = $validation['invoice'];

                try {
                    $this->provisioning->processPaidInvoice($invoice);
                } catch (\Throwable $exception) {
                    Log::warning('[zjmf-upstream] 开通失败', [
                        'service_id' => (int) $service->id,
                        'error' => $exception->getMessage(),
                    ]);

                    return ['status' => 400, 'msg' => $exception->getMessage()];
                }

                return ['status' => 200, 'msg' => '开通指令已受理'];
            });
        } catch (LockTimeoutException) {
            return ['status' => 400, 'msg' => '服务正在续费或执行生命周期操作，请稍后再试'];
        }
    }
}
