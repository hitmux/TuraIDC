<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Http\Resources\Finance\FinanceLedgerResource;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\AccountTransaction;
use App\Models\AgentGroup;
use App\Models\ApiKey;
use App\Models\CustomerGroup;
use App\Models\Invoice;
use App\Models\MemberLevel;
use App\Models\MessageLog;
use App\Models\OperationLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ReferralReward;
use App\Models\ReferralWithdrawal;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\UserTwoFactorRecoveryCode;
use App\Models\WebAuthnCredential;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\ClientServiceConsole\ServiceChangeRecovery;
use App\Services\ClientServiceConsole\ServiceSuspensionService;
use App\Services\Finance\FinanceLedgerQueryService;
use App\Services\Finance\InvoiceRefundResourceGuard;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Referral\ReferralService;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\User\Concerns\HandlesAdminUserServices;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use App\Support\AccountIdentifier;
use App\Support\DatabaseSchema;
use App\Support\SqlLike;
use App\Support\TextSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UserService
{
    use HandlesAdminUserServices;

    public function __construct(
        private ClientServiceConsoleService $clientServiceConsoleService,
        private ReferralService $referralService,
        private InvoiceService $invoiceService,
        private PaymentService $paymentService,
        private FinanceLedgerQueryService $financeLedgerQueryService,
        private NotificationService $notificationService,
        private OperationLogService $operationLogService,
        private ProvisionService $provisionService,
        private ServiceStatusSyncService $serviceStatusSyncService,
        private SettingService $settingService,
        private ?AccountService $accountService = null,
        private ?ServiceRenewService $renewService = null,
    ) {}

    /**
     * 用户列表 (管理端)
     */
    public function list(array $filters, int $perPage = 20)
    {
        $query = User::query()
            ->withReadAggregates()
            ->select([
                'id',
                'email',
                'phone',
                'nickname',
                'real_name',
                'verification_status',
                'is_verified',
                'status',
                'agent_group_id',
                'created_at',
            ])
            ->withCount([
                // 与详情页「现服务」、删除校验同口径：开通中/运行中/已暂停都算已开通实例，
                // 只算运行中会让「刚下单未开完」和「已暂停」的用户在列表里显示 0 个服务
                'services as opened_product_count' => fn ($serviceQuery) => $serviceQuery->whereIn('status', [
                    ServiceStatus::PENDING,
                    ServiceStatus::ACTIVE,
                    ServiceStatus::SUSPENDED,
                ]),
            ]);

        if (! empty($filters['user_id'])) {
            $query->where('id', (int) $filters['user_id']);
        }
        if (! empty($filters['keyword'])) {
            $query->search($filters['keyword']);
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['is_verified']) && $filters['is_verified'] !== '') {
            if ((int) $filters['is_verified'] === 1) {
                $query->where('verification_status', 2);
            } else {
                $query->where('verification_status', '<>', 2);
            }
        }
        if (isset($filters['verification_status']) && $filters['verification_status'] !== '') {
            $targetStatus = (int) $filters['verification_status'];

            $query->where('verification_status', $targetStatus);
        }

        return $query->orderByDesc('id')->paginate($perPage);
    }

    /**
     * 创建用户
     */
    public function create(array $data): User
    {
        $exists = User::where('email', $data['email'])->exists();
        throw_if($exists, new BusinessException('邮箱已存在'));
        $phone = AccountIdentifier::normalizeOptionalPhone((string) ($data['phone'] ?? ''));
        $this->assertUniquePhone($phone);

        $user = DB::transaction(function () use ($data, $phone) {
            $initialBalance = number_format((float) ($data['balance'] ?? 0), 2, '.', '');

            $user = User::create([
                'email' => $data['email'],
                'password' => $data['password'],
                'phone' => $phone,
                'status' => $data['status'] ?? 1,
                'nickname' => TextSanitizer::clean((string) ($data['nickname'] ?? '')),
            ]);

            $this->accounts()->updateAccount($user, [
                'cash_balance' => $initialBalance,
                'credit_limit' => number_format((float) ($data['credit_limit'] ?? 0), 2, '.', ''),
            ]);

            $this->referralService->ensureReferralCode($user);

            return $user;
        });

        return $this->reloadUserReadRelations($user);
    }

    /**
     * 更新用户
     */
    public function update(User $user, array $data): User
    {
        $baseUpdateData = [];
        foreach ([
            'phone',
            'status',
            'nickname',
            'company',
            'qq',
            'admin_note',
            'agent_group_id',
            'customer_group_id',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $baseUpdateData[$field] = $data[$field];
            }
        }

        foreach (['nickname', 'company', 'qq'] as $field) {
            if (array_key_exists($field, $baseUpdateData)) {
                $baseUpdateData[$field] = TextSanitizer::clean((string) $baseUpdateData[$field]);
            }
        }

        if (array_key_exists('admin_note', $baseUpdateData)) {
            $baseUpdateData['admin_note'] = TextSanitizer::clean((string) $baseUpdateData['admin_note'], true);
        }

        if (array_key_exists('phone', $baseUpdateData)) {
            // 无原始隐私权限的会话回显脱敏值（如 138****1234）时，任何入口
            // 都不应把 * 剥成残缺号码再入库；脱敏值一律视为“未修改”。
            if (str_contains((string) $baseUpdateData['phone'], '*')) {
                unset($baseUpdateData['phone']);
            } else {
                $baseUpdateData['phone'] = AccountIdentifier::normalizeOptionalPhone((string) $baseUpdateData['phone']);
                $this->assertUniquePhone($baseUpdateData['phone'], (int) $user->id);
            }
        }

        if (array_key_exists('agent_group_id', $baseUpdateData)) {
            $baseUpdateData['agent_group_id'] = $this->resolveAgentGroupId($baseUpdateData['agent_group_id']);
        }

        if (array_key_exists('customer_group_id', $baseUpdateData)) {
            $baseUpdateData['customer_group_id'] = $this->resolveCustomerGroupId($baseUpdateData['customer_group_id']);
        }

        $passwordChanged = ! empty($data['password']);
        if ($passwordChanged) {
            $baseUpdateData['password'] = $data['password'];
        }
        // 管理员重置客户密码默认同步吊销 Passkey，仅在显式传入 revoke_passkeys=false 时保留
        $revokePasskeysOnPasswordChange = ! array_key_exists('revoke_passkeys', $data)
            || filter_var($data['revoke_passkeys'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;

        $accountUpdateData = [];
        if (array_key_exists('credit_limit', $data)) {
            $accountUpdateData['credit_limit'] = number_format((float) $data['credit_limit'], 2, '.', '');
        }

        DB::transaction(function () use ($user, $baseUpdateData, $accountUpdateData, $passwordChanged, $revokePasskeysOnPasswordChange) {
            // 改密时先显式持有 users 行锁，与登录侧 AuthService::clientLogin 的
            // lockForUpdate 配对，把「改密 + 吊销 token」变成不可分割的临界区。
            //
            // 不能依赖下面 $user->update() 隐式产生的行锁：那要等 UPDATE 真正执行才
            // 获得，锁的获取时机会随 $baseUpdateData 的内容和语句顺序漂移；显式取锁让
            // 临界区从事务一开始就成立，意图也写在代码里而不是藏在副作用中。
            if ($passwordChanged) {
                User::query()->lockForUpdate()->find((int) $user->id);
            }

            if ($baseUpdateData !== []) {
                $user->update($baseUpdateData);
            }

            // 管理员改密后必须吊销该用户已签发的全部 token 与默认撤销全部 Passkey。
            if ($passwordChanged) {
                $user->tokens()->delete();

                if ($revokePasskeysOnPasswordChange && DatabaseSchema::hasTable('webauthn_credentials')) {
                    WebAuthnCredential::query()
                        ->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)
                        ->delete();
                }
            }

            if ($accountUpdateData !== []) {
                $this->accounts()->updateAccount($user, $accountUpdateData);
                $user->unsetRelation('account');
            }
        });

        return $this->reloadUserReadRelations($user);
    }

    /**
     * 禁用/启用
     */
    public function toggleStatus(User $user): User
    {
        $nextStatus = $user->status === 1 ? 0 : 1;
        $user->update(['status' => $nextStatus]);

        // 禁用账号时同步吊销全部已签发会话令牌，防止已登录态继续操作；
        // 刻意不物理删除 WebAuthnCredential：临时风控冻结解冻后硬件密钥应保持可用，
        // 冻结期间的登录与鉴权拦截已由 WebAuthnService / AuthService / EnsureClientAuthenticated 严格兜底。
        if ($nextStatus === 0) {
            $user->tokens()->delete();
        }

        return $this->reloadUserReadRelations($user);
    }

    /**
     * 管理员撤销指定客户的全部 Passkey 并吊销其全部会话令牌。
     */
    public function revokeUserPasskeys(User $user, array $context = []): int
    {
        $userId = (int) $user->id;

        $revokedCount = DB::transaction(function () use ($userId): int {
            $lockedUser = User::query()->lockForUpdate()->find($userId);

            if (! $lockedUser instanceof User) {
                throw new BusinessException('目标客户不存在', 40400, 404);
            }

            $count = 0;
            if (DatabaseSchema::hasTable('webauthn_credentials')) {
                $count = (int) WebAuthnCredential::query()
                    ->forIdentity(UserTwoFactor::TYPE_CLIENT, $userId)
                    ->delete();
            }

            $lockedUser->tokens()->delete();

            return $count;
        });

        $this->operationLogService->write(
            userId: ((int) ($context['operator_id'] ?? 0)) ?: null,
            userType: 'admin',
            action: 'admin.user.passkeys_revoked',
            module: 'auth',
            targetId: $userId,
            detail: [
                'client_user_id' => $userId,
                'passkeys_revoked' => $revokedCount,
                'tokens_revoked' => true,
                'operator_name' => (string) ($context['operator_name'] ?? ''),
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ],
            ipAddress: (string) ($context['ip_address'] ?? ''),
        );

        return $revokedCount;
    }

    /**
     * 删除用户（资产保护）：
     * 仅当无在用服务、无未付账单、账户余额为 0 时才允许删除，否则拒绝并提示先处理资产。
     */
    public function deleteUser(User $user, array $context = []): void
    {
        $activeServiceCount = Service::query()
            ->where('user_id', (int) $user->id)
            ->whereIn('status', [ServiceStatus::PENDING, ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED])
            ->count();
        throw_if($activeServiceCount > 0, new BusinessException('该用户存在在用服务，请先处理服务后再删除'));

        $unpaidInvoiceCount = Invoice::query()
            ->where('user_id', (int) $user->id)
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
            ->count();
        throw_if($unpaidInvoiceCount > 0, new BusinessException('该用户存在未付账单，请先处理账单后再删除'));

        $balance = (float) $user->balance;
        throw_if($balance != 0, new BusinessException('该用户账户仍有余额，请先清零后再删除'));

        // 事务内完整吊销凭据并软删：Sanctum 令牌、API Key、api_access_version、Passkey、2FA 绑定/挑战与软删保持原子一致
        DB::transaction(function () use ($user): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
            $userId = (int) $lockedUser->id;

            $lockedUser->tokens()->delete();

            if (DatabaseSchema::hasTable('api_keys')) {
                ApiKey::query()
                    ->where('user_id', $userId)
                    ->update(['status' => ApiKey::STATUS_DISABLED]);
            }

            if (DatabaseSchema::hasColumn('users', 'api_access_version')) {
                $lockedUser->forceFill([
                    'api_access_version' => (int) ($lockedUser->api_access_version ?? 0) + 1,
                ])->save();
            }

            if (DatabaseSchema::hasTable('webauthn_credentials')) {
                WebAuthnCredential::query()
                    ->forIdentity(UserTwoFactor::TYPE_CLIENT, $userId)
                    ->delete();
            }

            if (DatabaseSchema::hasTable('user_two_factor_recovery_codes')) {
                UserTwoFactorRecoveryCode::query()
                    ->forIdentity(UserTwoFactor::TYPE_CLIENT, $userId)
                    ->delete();
            }

            if (DatabaseSchema::hasTable('user_two_factors')) {
                UserTwoFactor::query()
                    ->forIdentity(UserTwoFactor::TYPE_CLIENT, $userId)
                    ->delete();
            }

            $this->purgeClientTwoFactorChallenges($userId);

            $lockedUser->delete();
        });

        $this->operationLogService->write(
            userId: ((int) ($context['operator_id'] ?? 0)) ?: null,
            userType: 'admin',
            action: 'user.deleted',
            module: 'user',
            targetId: (int) $user->id,
            detail: [
                'email' => (string) $user->email,
                'nickname' => (string) $user->nickname,
                'operator_name' => (string) ($context['operator_name'] ?? ''),
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ],
            ipAddress: (string) ($context['ip_address'] ?? ''),
        );
    }

    /**
     * 用户详情（含完整统计）
     */
    public function detail(User $user): array
    {
        $relations = ['memberLevel', 'account', 'agentGroup'];

        // 客户组表是可插拔的折扣配置：安装前的极简环境里没有这张表，加载会直接炸
        if (DatabaseSchema::hasTable('customer_groups')) {
            $relations[] = 'customerGroup';
        }

        $user->loadMissing($relations);
        $memberLevel = $user->memberLevel;
        $countStats = User::query()
            ->whereKey($user->id)
            ->withCount([
                // 「现服务数」口径与管理端用户列表「已开通服务」、删除校验保持一致：
                // 开通中/运行中/已暂停都算占用中的实例（已暂停只是暂时不可用，用户仍持有），
                // 只有已删除(3) 与异常(4) 不计入。三处口径不一致会造成
                // 「详情显示 0 个现服务，删除时却被拒」的矛盾。
                'services as service_active' => fn ($query) => $query->whereIn('status', [
                    ServiceStatus::PENDING,
                    ServiceStatus::ACTIVE,
                    ServiceStatus::SUSPENDED,
                ]),
                'services as service_total',
                'orders as order_total',
                'orders as order_pending' => fn ($query) => $query->where('status', 0),
                'tickets as ticket_open' => fn ($query) => $query->whereIn('status', [0, 1, 2]),
                'tickets as ticket_closed' => fn ($query) => $query->where('status', 3),
                'tickets as ticket_total',
                'invoices as invoice_unpaid' => fn ($query) => $query->where('status', 0),
                'invoices as invoice_paid' => fn ($query) => $query->where('status', 1),
            ])
            ->first();
        $orderTotal = (int) ($countStats->order_total ?? 0);
        $orderPending = (int) ($countStats->order_pending ?? 0);
        $invoiceUnpaid = (int) ($countStats->invoice_unpaid ?? 0);
        $invoicePaid = (int) ($countStats->invoice_paid ?? 0);

        if ($orderTotal === 0 && ($invoiceUnpaid > 0 || $invoicePaid > 0)) {
            $orderTotal = $invoiceUnpaid + $invoicePaid;
            $orderPending = $invoiceUnpaid;
        }

        $balanceSummary = $this->financeLedgerQueryService->summaryForClient($user, []);
        $invoiceSummary = Invoice::query()
            ->where('user_id', $user->id)
            ->selectRaw('COALESCE(SUM(CASE WHEN status = 0 THEN amount ELSE 0 END), 0) as unpaid_amount')
            ->first();
        $referralSummary = ReferralReward::query()
            ->where('referrer_user_id', $user->id)
            ->selectRaw('COUNT(*) as rewarded_orders_count')
            ->selectRaw('COALESCE(SUM(reward_amount), 0) as total_reward_amount')
            ->first();
        $directReferralCount = $this->referralService->directReferralCount((int) $user->id);
        $recentReferrals = $this->referralService->recentDirectReferrals((int) $user->id, 8, true);
        $withdrawSummary = ReferralWithdrawal::query()
            ->where('user_id', $user->id)
            ->selectRaw('COALESCE(SUM(CASE WHEN status = 0 THEN amount ELSE 0 END), 0) as withdrawing_amount')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = 1 THEN amount ELSE 0 END), 0) as withdrawn_amount')
            ->first();

        return [
            'user' => $user,
            'stats' => [
                'service_active' => (int) ($countStats->service_active ?? 0),
                'service_total' => (int) ($countStats->service_total ?? 0),
                'order_total' => $orderTotal,
                'order_pending' => $orderPending,
                'total_income' => (float) ($balanceSummary['total_in'] ?? 0),
                'total_expense' => (float) ($balanceSummary['total_out'] ?? 0),
                'unpaid_amount' => (float) ($invoiceSummary->unpaid_amount ?? 0),
                'ticket_open' => (int) ($countStats->ticket_open ?? 0),
                'ticket_closed' => (int) ($countStats->ticket_closed ?? 0),
                'ticket_total' => (int) ($countStats->ticket_total ?? 0),
                'invoice_unpaid' => $invoiceUnpaid,
                'invoice_paid' => $invoicePaid,
                'direct_referral_count' => $directReferralCount,
                'rewarded_orders_count' => (int) ($referralSummary->rewarded_orders_count ?? 0),
                'total_referral_reward' => (float) ($referralSummary->total_reward_amount ?? 0),
            ],
            'referral' => [
                'referral_code' => $user->referral_code,
                'referrer_user_id' => $user->referrer_user_id,
                'member_level' => $memberLevel instanceof MemberLevel ? [
                    'id' => $memberLevel->id,
                    'name' => $memberLevel->name,
                    'code' => $memberLevel->code,
                    'reward_rate' => (float) $memberLevel->reward_rate,
                ] : null,
                'total_sales_amount' => (float) $user->total_sales_amount,
                'referral_frozen_amount' => (float) $user->referral_frozen_amount,
                'referral_available_amount' => (float) $user->referral_available_amount,
                'referral_withdrawing_amount' => (float) ($withdrawSummary->withdrawing_amount ?? $user->referral_withdrawing_amount),
                'referral_withdrawn_amount' => (float) ($withdrawSummary->withdrawn_amount ?? $user->referral_withdrawn_amount),
                'recent_referrals' => $recentReferrals->map(fn (User $item) => [
                    'id' => $item->id,
                    'email' => $item->email,
                    'nickname' => $item->nickname,
                    'display_name' => $item->display_name,
                    'created_at' => $item->created_at?->format('Y-m-d H:i:s'),
                    'referred_at' => $item->referred_at?->format('Y-m-d H:i:s'),
                ])->values()->all(),
            ],
        ];
    }

    /**
     * 用户账单列表
     */
    public function invoices(User $user, array $filters, int $perPage = 20)
    {
        $query = $user->invoices()->with([
            'order:id,user_id,order_no,status,type,service_id,paid_at,product_id,billing_cycle,config_snapshot',
            'order.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
            'product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
            'service:id,name,status,expires_at',
            'payments',
            'items',
        ]);

        if (($filters['status'] ?? '') === '5') {
            $query->where(function ($builder) {
                $builder->whereHas('payments', fn ($paymentQuery) => $paymentQuery
                    ->whereGatewayKeyIn(PaymentGatewayCode::thirdPartyGateways())
                    ->where('status', PaymentStatus::REFUNDED))
                    ->orWhereHas('order', fn ($orderQuery) => $orderQuery->where('status', OrderStatus::REFUNDED));
            });
        } elseif (isset($filters['status']) && $filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['type'])) {
            $type = (string) $filters['type'];
            if (in_array($type, ['new', 'normal'], true)) {
                $query->whereIn('type', ['new', 'normal']);
            } else {
                $query->where('type', $type);
            }
        }

        $paginator = $query->orderByDesc('id')->paginate($perPage);
        $paginator->setCollection(
            $paginator->getCollection()->map(fn (Invoice $invoice) => $this->transformInvoiceListItem($invoice))
        );

        return $paginator;
    }

    public function invoiceDetail(User $user, int $invoiceId): array
    {
        $invoice = $this->findUserInvoice($user, $invoiceId);
        $invoice->loadMissing(['payments.callbacks', 'service', 'order']);

        $detail = $this->invoiceService->adminDetail($invoiceId);
        $paymentSummary = $this->buildInvoicePaymentSummary($invoice);
        $refundActions = $this->resolveInvoiceRefundActions($invoice, $paymentSummary);

        return [
            ...$detail,
            'payment_summary' => $detail['payment_summary'] ?? $paymentSummary,
            'refund_actions' => $refundActions,
        ];
    }

    public function manualInvoiceEntry(User $user, int $invoiceId, array $data, array $context = []): array
    {
        $invoice = $this->findUserInvoice($user, $invoiceId);

        $this->invoiceService->markPaidManually($invoice, [
            'amount' => $data['amount'],
            'paid_at' => $data['paid_at'],
            'payment_gateway' => $data['payment_gateway'] ?? 'manual',
            'trade_no' => $data['trade_no'] ?? '',
            'send_email' => (bool) ($data['send_email'] ?? false),
            'remark' => $data['remark'] ?? '',
            'sync_business_flow' => (bool) ($data['sync_business_flow'] ?? false),
        ], $context);

        return $this->invoiceDetail($user, $invoiceId);
    }

    public function sendInvoiceEmail(User $user, int $invoiceId, array $context = []): array
    {
        $invoice = $this->findUserInvoice($user, $invoiceId);
        $invoice->loadMissing([
            'order.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
            'payments.callbacks',
            'items',
        ]);

        throw_if(trim((string) $user->email) === '', new BusinessException('用户未绑定邮箱，无法发送账单邮件'));

        $thirdPartyPayments = $invoice->payments
            ->filter(fn (Payment $payment) => $payment->isThirdPartyGateway())
            ->values();
        $latestPayment = $thirdPartyPayments->first(fn (Payment $payment) => (int) $payment->status === PaymentStatus::SUCCESS)
            ?? $thirdPartyPayments->first();
        $isPaidInvoice = (int) $invoice->status === InvoiceStatus::PAID;
        $templateCode = $isPaidInvoice
            ? NotificationService::TEMPLATE_PAYMENT_SUCCESS
            : NotificationService::TEMPLATE_CLIENT_ORDER_PENDING;

        $this->notificationService->sendTemplateEmail((string) $user->email, $templateCode, [
            'site_name' => (string) config('idc.site_name', config('app.name', '图拉云')),
            'display_name' => (string) $user->display_name,
            'notice_title' => $isPaidInvoice ? '账单支付确认' : '账单支付提醒',
            'invoice_no' => (string) $invoice->invoice_no,
            'order_no' => $invoice->order !== null ? (string) $invoice->order->order_no : '',
            'product_name' => (string) ($invoice->order->display_product_name ?? ''),
            'amount' => number_format((float) $invoice->amount, 2, '.', ''),
            'paid_amount' => number_format((float) ($latestPayment->amount ?? $invoice->amount), 2, '.', ''),
            'status_label' => (string) (InvoiceStatus::$labels[$invoice->status] ?? (string) $invoice->status),
            'due_at' => $invoice->due_date ? $invoice->due_date->format('Y-m-d H:i:s') : '',
            'paid_at' => $invoice->paid_at ? $invoice->paid_at->format('Y-m-d H:i:s') : '',
            'payment_method' => $latestPayment ? $this->resolvePaymentGatewayLabel($latestPayment->gatewayKey()) : '',
            'trade_no' => (string) ($latestPayment->trade_no ?? ''),
            'notice_message' => $isPaidInvoice
                ? '该账单已支付完成，如有疑问请联系管理员。'
                : '该账单当前仍待支付，请尽快完成付款。',
        ]);

        $this->operationLogService->write(
            userId: ((int) ($context['operator_id'] ?? 0)) ?: null,
            userType: 'admin',
            action: 'invoice.email.sent',
            module: 'order',
            targetId: (int) ($invoice->order_id ?: 0) ?: null,
            detail: [
                'invoice_id' => $invoice->id,
                'invoice_no' => $invoice->invoice_no,
                'user_id' => $user->id,
                'user_email' => $user->email,
                'operator_name' => (string) ($context['operator_name'] ?? ''),
            ],
            ipAddress: (string) ($context['ip_address'] ?? ''),
        );

        return $this->invoiceDetail($user, $invoiceId);
    }

    public function refundInvoice(User $user, int $invoiceId, array $data, array $context = []): array
    {
        $invoice = $this->findUserInvoice($user, $invoiceId);
        $invoice->loadMissing([
            'order',
            'payments.callbacks',
        ]);

        $paymentSummary = $this->buildInvoicePaymentSummary($invoice);
        $refundActions = $this->resolveInvoiceRefundActions($invoice, $paymentSummary);
        $refundMethod = trim((string) ($data['refund_method'] ?? 'balance'));
        $scope = (array) ($data['scope'] ?? ['order', 'payment']);

        throw_if(
            ! ($refundActions['can_balance'] ?? false) && ! ($refundActions['can_original'] ?? false),
            new BusinessException((string) ($refundActions['blocked_reason'] ?? '当前账单不支持退款'))
        );

        // 账单关联订单时，与 refundOrder() 保持同一推广奖励可退性前置校验与审计留痕；
        // 实际追回动作在 PaymentService 退款事务内原子执行，杜绝跨入口绕过与 TOCTOU。
        if ($invoice->order instanceof Order) {
            $this->referralService->assertOrderRewardRefundable(
                $invoice->order, isset($data['amount']) ? (float) $data['amount'] : null
            );
        }

        $result = match ($refundMethod) {
            'balance' => $this->paymentService->refundInvoiceToBalance($user, $invoice, [
                'amount' => $data['amount'] ?? null,
                'remark' => $data['remark'] ?? '',
                'scope' => $scope,
            ], $context, true),
            'original' => $this->refundInvoiceByOriginalRoute($user, $invoice, $paymentSummary, $refundActions, $data, $context),
            default => throw new BusinessException('不支持的退款方式'),
        };

        if (($result['already_refunded'] ?? false) !== true) {
            $refund = (array) ($result['refund'] ?? []);

            $this->operationLogService->write(
                userId: ((int) ($context['operator_id'] ?? 0)) ?: null,
                userType: 'admin',
                action: 'invoice.refund',
                module: 'order',
                targetId: (int) ($invoice->order_id ?: 0) ?: null,
                detail: [
                    'invoice_id' => (int) $invoice->id,
                    'invoice_no' => (string) $invoice->invoice_no,
                    'refund_method' => (string) ($refund['refund_method'] ?? $refundMethod),
                    'refund_amount' => (string) ($refund['refund_amount'] ?? ''),
                    'refund_reason' => (string) ($refund['refund_reason'] ?? ''),
                    'trade_no' => (string) ($refund['trade_no'] ?? ''),
                    'operator_name' => (string) ($context['operator_name'] ?? ''),
                ],
                ipAddress: (string) ($context['ip_address'] ?? ''),
            );
        }

        return array_merge($this->invoiceDetail($user, $invoiceId), [
            'document_links' => [
                'refund_id' => isset($result['refund_id']) ? (int) $result['refund_id'] : null,
                'refund_invoice_id' => isset($result['refund_invoice_id']) ? (int) $result['refund_invoice_id'] : null,
                'recharge_record_id' => isset($result['recharge_record_id']) ? (int) $result['recharge_record_id'] : null,
            ],
        ]);
    }

    /**
     * 从服务实例发起退款（管理端 → 用户 → 产品/服务 → 退款）
     */
    public function refundService(
        User $user,
        int $serviceId,
        array $data,
        array $context = [],
        bool $enforceResourceGuard = true,
    ): array {
        $service = Service::query()
            ->where('id', $serviceId)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $order = $service->order;
        throw_if(! $order, new BusinessException('该服务未关联账单，无法退款'));
        $orderUserId = (int) $order->user_id;
        throw_if($orderUserId !== (int) $user->id, new BusinessException('账单与用户不匹配'));

        // 服务入口只操作订单唯一关联的账单；多张账单时禁止按 HasOne 任取一张。
        $invoices = Invoice::query()
            ->where('order_id', (int) $order->id)
            ->where('user_id', $orderUserId)
            ->orderBy('id')
            ->get();
        throw_if(
            $invoices->count() > 1,
            new BusinessException('该订单关联多张账单，请从账单入口选择目标账单后核对退款')
        );
        $targetInvoice = $invoices->first();
        $order->loadMissing(['user']);

        $result = $this->paymentService->refundOrder($order, [
            'refund_method' => $data['refund_method'] ?? 'balance',
            'amount' => $data['amount'] ?? null,
            'remark' => $data['remark'] ?? '',
        ], $context, $targetInvoice instanceof Invoice ? (int) $targetInvoice->id : null, $enforceResourceGuard);

        $freshOrder = $order->fresh();
        $freshInvoice = $targetInvoice instanceof Invoice ? $targetInvoice->fresh() : null;
        $freshOrderStatus = $freshOrder instanceof Order ? (int) $freshOrder->status : (int) $order->status;
        $isFullRefund = ($freshOrderStatus === OrderStatus::REFUNDED)
            || ($freshInvoice instanceof Invoice && (int) $freshInvoice->status === InvoiceStatus::REFUNDED);
        $shouldCancelService = $isFullRefund || ! empty($data['terminate_service']);

        // 全额退款（或显式要求终止服务）完成后，持行锁将服务置为 CANCELLED，防止「已退款但服务仍继续运行」
        $serviceCancelled = false;
        if ($shouldCancelService) {
            $serviceCancelled = DB::transaction(function () use ($service, $user): bool {
                $lockedService = Service::query()
                    ->where('id', (int) $service->id)
                    ->where('user_id', (int) $user->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedService instanceof Service && (int) $lockedService->status !== ServiceStatus::CANCELLED) {
                    $lockedService->forceFill([
                        'status' => ServiceStatus::CANCELLED,
                        'suspended_reason' => '服务已退款取消',
                    ])->save();

                    return true;
                }

                return false;
            });
        }

        // 事务提交后同步通知 ZJMF 下游并尽力销毁上游宿主机（失败仅落盘待补做标记，不回滚已完成退款）；
        // 内部编排方（如 AutoRefundService）已自行依据站点策略控制下游推送与上游退订时，可通过内部上下文标记避免重复执行或绕过策略开关。
        $skipDownstreamPush = (bool) ($context['skip_downstream_push'] ?? false);
        $skipUpstreamTermination = (bool) ($context['skip_upstream_termination'] ?? false);
        if ($serviceCancelled) {
            if (! $skipDownstreamPush) {
                PushServiceToZjmfDownstreamJob::dispatch(
                    (int) $service->id,
                    ZjmfDownstreamPushService::TYPE_TERMINATE
                );
            }

            if (! $skipUpstreamTermination) {
                $freshService = $service->fresh() ?? $service;
                $upstreamTerminated = app(ServiceSuspensionService::class)
                    ->tryTerminateUpstream($freshService, '管理员退款终止');

                if (! $upstreamTerminated) {
                    DB::transaction(function () use ($service): void {
                        $locked = Service::query()->lockForUpdate()->find((int) $service->id);
                        if (! $locked instanceof Service) {
                            return;
                        }
                        $provisionData = is_array($locked->provision_data ?? null) ? $locked->provision_data : [];
                        $provisionData['admin_refund_upstream_terminate_pending'] = true;
                        $provisionData['admin_refund_upstream_terminate_pending_at'] = now()->toDateTimeString();
                        $locked->forceFill(['provision_data' => $provisionData])->save();
                    });
                }
            }
        }

        if (($result['already_refunded'] ?? false) !== true) {
            $refund = (array) ($result['refund'] ?? []);

            $this->operationLogService->write(
                userId: ((int) ($context['operator_id'] ?? 0)) ?: null,
                userType: 'admin',
                action: 'service.refund',
                module: 'order',
                targetId: (int) $order->id,
                detail: [
                    'service_id' => (int) $service->id,
                    'service_name' => (string) ($service->name ?? ''),
                    'order_no' => (string) $order->order_no,
                    'invoice_id' => (int) ($targetInvoice->id ?? 0),
                    'refund_method' => (string) ($refund['refund_method'] ?? ''),
                    'refund_amount' => (string) ($refund['refund_amount'] ?? ''),
                    'refund_reason' => (string) ($refund['refund_reason'] ?? ''),
                    'trade_no' => (string) ($refund['trade_no'] ?? ''),
                    'service_cancelled' => $shouldCancelService,
                    'operator_name' => (string) ($context['operator_name'] ?? ''),
                ],
                ipAddress: (string) ($context['ip_address'] ?? ''),
            );
        }

        $service->refresh();
        $service->loadMissing(['order.invoice', 'product']);

        return [
            'service_id' => (int) $service->id,
            'service_status' => (int) $service->status,
            'order_id' => (int) $order->id,
            'order_status' => $freshOrderStatus,
            'refund' => $result['refund'] ?? [],
            'already_refunded' => (bool) ($result['already_refunded'] ?? false),
        ];
    }

    /**
     * 清理指定客户名下在途的 2FA 登录挑战缓存，阻断已软删账号继续兑换既有 challenge_token。
     */
    private function purgeClientTwoFactorChallenges(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        $cache = Cache::store('redis_volatile');
        $activeKey = '2fa:active_challenges:'.UserTwoFactor::TYPE_CLIENT.':'.$userId;
        $active = $cache->get($activeKey, []);
        if (is_array($active)) {
            foreach (array_keys($active) as $tokenHash) {
                if (is_string($tokenHash) && $tokenHash !== '') {
                    $cache->forget('2fa:challenge:'.$tokenHash);
                }
            }
        }
        $cache->forget($activeKey);
    }

    /**
     * 用户余额变动记录
     */
    public function balanceLogs(User $user, array $filters, int $perPage = 20): array
    {
        $normalizedFilters = $this->normalizeBalanceLogFiltersToLedger($filters);
        $paginator = $this->financeLedgerQueryService->paginatorForUser($user, $normalizedFilters, $perPage);
        $summary = $this->financeLedgerQueryService->summaryForClient($user, $normalizedFilters);

        return [
            'paginator' => $paginator,
            'resource_class' => FinanceLedgerResource::class,
            'summary' => [
                'total_income' => (float) ($summary['total_in'] ?? 0),
                'total_expense' => (float) ($summary['total_out'] ?? 0),
                'cash_balance' => (float) $user->balance,
                'total_count' => (int) ($summary['total_count'] ?? 0),
            ],
        ];
    }

    /**
     * 用户工单列表
     */
    public function tickets(User $user, array $filters, int $perPage = 20): array
    {
        $query = $user->tickets()->with('service:id,name');

        if (isset($filters['status']) && $filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['priority']) && $filters['priority'] !== '') {
            $query->where('priority', $filters['priority']);
        }

        $paginator = $query->orderByDesc('id')->paginate($perPage);
        $now = now();
        $currentMonthStart = $now->copy()->startOfMonth();
        $previousMonthStart = $currentMonthStart->copy()->subMonth();
        $currentYearStart = $now->copy()->startOfYear();
        $previousYearStart = $currentYearStart->copy()->subYear();

        $summary = Ticket::query()
            ->where('user_id', $user->id)
            ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) as this_month', [$currentMonthStart])
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END), 0) as last_month',
                [$previousMonthStart, $currentMonthStart]
            )
            ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) as this_year', [$currentYearStart])
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END), 0) as last_year',
                [$previousYearStart, $currentYearStart]
            )
            ->first();

        return [
            'paginator' => $paginator,
            'summary' => [
                'this_month' => (int) ($summary->this_month ?? 0),
                'last_month' => (int) ($summary->last_month ?? 0),
                'this_year' => (int) ($summary->this_year ?? 0),
                'last_year' => (int) ($summary->last_year ?? 0),
            ],
        ];
    }

    /**
     * 用户操作日志
     */
    public function operationLogs(int $userId, array $filters, int $perPage = 20)
    {
        $query = OperationLog::where('user_id', $userId)->where('user_type', 'client');

        if (! empty($filters['keyword'])) {
            $query->where('action', 'like', SqlLike::contains((string) $filters['keyword']));
        }

        // 用范围比较而不是 whereDate()：whereDate 会把列包进 DATE() 函数，
        // operation_logs 已有 16 万行，函数包裹后 created_at 上的索引直接失效。
        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', $filters['start_date'].' 00:00:00');
        }

        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<=', $filters['end_date'].' 23:59:59');
        }

        if (! empty($filters['ip_address'])) {
            $query->where('ip_address', 'like', SqlLike::contains((string) $filters['ip_address']));
        }

        if (! empty($filters['source'])) {
            if ($filters['source'] === 'api') {
                $query->whereNotNull('context->method');
            } else {
                $query->whereNull('context->method');
            }
        }

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    /**
     * 用户短信日志
     */
    public function smsLogs(User $user, int $perPage = 20): LengthAwarePaginator
    {
        $phone = trim((string) $user->phone);
        if ($phone === '') {
            return $this->emptyPaginator($perPage);
        }

        $query = $this->buildUserSmsLogQuery($phone);
        if ($query === null) {
            return $this->emptyPaginator($perPage);
        }

        $paginator = $query
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $paginator->setCollection(
            $paginator->getCollection()->map(function ($log) {
                $item = $log->toArray();
                $item['params_json'] = $this->normalizeNotificationParams($item['params_json'] ?? []);

                return $item;
            })
        );

        return $paginator;
    }

    /**
     * 用户邮件日志
     */
    public function emailLogs(User $user, int $perPage = 20): LengthAwarePaginator
    {
        $email = trim((string) $user->email);
        if ($email === '') {
            return $this->emptyPaginator($perPage);
        }

        $query = $this->buildUserEmailLogQuery($email);
        if ($query === null) {
            return $this->emptyPaginator($perPage);
        }

        return $query
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    private function normalizeBalanceLogFiltersToLedger(array $filters): array
    {
        $eventType = trim((string) ($filters['event_type'] ?? ''));

        return array_filter([
            'tab' => match ($eventType) {
                'recharge', 'manual_recharge' => 'recharge',
                'consume', 'refund', 'invoice_payment', 'invoice_refund' => 'invoices',
                'adjust', 'admin_deduct', 'manual_deduction', 'system_adjustment' => 'adjustment',
                default => 'balance',
            },
            'event_type' => match ($eventType) {
                'consume' => 'invoice_payment',
                'refund' => 'invoice_refund',
                'adjust' => 'system_adjustment',
                'admin_deduct' => 'manual_deduction',
                'referral_withdraw_approved' => 'referral_credit_cash',
                default => $eventType !== '' ? $eventType : null,
            },
        ], static fn ($value) => $value !== null);
    }

    private function assertUniquePhone(?string $phone, ?int $ignoreUserId = null): void
    {
        if ($phone === null || $phone === '') {
            return;
        }

        $query = User::query()->where('phone', $phone);
        if ($ignoreUserId !== null) {
            $query->where('id', '<>', $ignoreUserId);
        }

        if ($query->exists()) {
            throw new BusinessException('手机号已被注册');
        }
    }

    /**
     * 校验并归一化代理组 ID，返回 null 表示不设置（或清除）代理组。
     */
    private function resolveAgentGroupId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $agentGroupId = (int) $value;
        throw_unless(
            $agentGroupId > 0 && Schema::hasTable('agent_groups')
                && AgentGroup::query()->whereKey($agentGroupId)->exists(),
            new BusinessException('代理组不存在')
        );

        return $agentGroupId;
    }

    /**
     * 校验并归一化客户组 ID，返回 null 表示清除指派（清除后回到默认客户组）。
     */
    private function resolveCustomerGroupId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $customerGroupId = (int) $value;
        throw_unless(
            $customerGroupId > 0 && Schema::hasTable('customer_groups')
                && CustomerGroup::query()->whereKey($customerGroupId)->exists(),
            new BusinessException('客户组不存在')
        );

        return $customerGroupId;
    }

    private function reloadUserReadRelations(User $user): User
    {
        $relations = ['account'];

        return $user->fresh($relations) ?? $user->loadMissing($relations);
    }

    private function accounts(): AccountService
    {
        return $this->accountService ??= app(AccountService::class);
    }

    private function buildUserSmsLogQuery(string $phone): ?Builder
    {
        if (! Schema::hasTable('message_logs')) {
            return null;
        }

        return MessageLog::query()
            ->where('channel', 'sms')
            ->where('recipient', $phone)
            ->selectRaw('id, recipient as phone, template_code, content, params_json, status, provider, request_id, error_msg, sent_at, created_at, updated_at, origin_type');
    }

    private function buildUserEmailLogQuery(string $email): ?Builder
    {
        if (! Schema::hasTable('message_logs')) {
            return null;
        }

        return MessageLog::query()
            ->where('channel', 'email')
            ->where('recipient', $email)
            ->selectRaw('id, template_code, recipient as to_email, subject, content, status, error_msg, sent_at, created_at, updated_at');
    }

    private function emptyPaginator(int $perPage): LengthAwarePaginator
    {
        return new LengthAwarePaginator([], 0, $perPage);
    }

    private function normalizeNotificationParams(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function findUserInvoice(User $user, int $invoiceId): Invoice
    {
        return $user->invoices()
            ->whereKey($invoiceId)
            ->firstOrFail();
    }

    private function refundInvoiceByOriginalRoute(
        User $user,
        Invoice $invoice,
        ?array $paymentSummary,
        array $refundActions,
        array $data,
        array $context = [],
    ): array {
        throw_if(
            ! ($refundActions['can_original'] ?? false),
            new BusinessException((string) ($refundActions['original_blocked_reason'] ?? $refundActions['blocked_reason'] ?? '当前支付方式不支持原路退款'))
        );

        $gateway = (string) ($paymentSummary['gateway'] ?? '');

        if ($gateway === 'balance') {
            return $this->paymentService->refundInvoiceToBalance($user, $invoice, [
                'amount' => $data['amount'] ?? null,
                'remark' => $data['remark'] ?? '后台按原余额路径退款',
            ], $context, true);
        }

        $normalizedGateway = PaymentGatewayCode::normalize($gateway);
        throw_if(
            $invoice->type !== InvoiceType::RECHARGE && ! $this->paymentService->gatewaySupportsRefund($normalizedGateway),
            new BusinessException('当前支付方式不支持原路退款')
        );

        return $this->invoiceService->refundByPaymentMethod($invoice, [
            'amount' => $data['amount'] ?? ($paymentSummary['amount'] ?? null),
            'remark' => $data['remark'] ?? '后台发起原路退款',
        ], $context);
    }

    private function resolvePaymentGatewayLabel(string $gateway): string
    {
        return match ($gateway) {
            PaymentGatewayCode::ALIPAY => PaymentGatewayCode::label(PaymentGatewayCode::ALIPAY),
            PaymentGatewayCode::EPAY => PaymentGatewayCode::label(PaymentGatewayCode::EPAY),
            PaymentGatewayCode::GORIXPAY => PaymentGatewayCode::label(PaymentGatewayCode::GORIXPAY),
            'wechat' => '微信支付',
            'balance' => '余额支付',
            'bank_transfer' => '银行转账',
            'offline' => '线下支付',
            default => '手动入账',
        };
    }

    private function transformInvoiceListItem(Invoice $invoice): array
    {
        $detail = $this->invoiceService->adminListItem($invoice);
        $paymentSummary = $this->buildInvoicePaymentSummary($invoice);
        $refundActions = $this->resolveInvoiceRefundActions($invoice, $paymentSummary);

        return [
            ...$detail,
            'created_at' => (string) ($detail['created_at'] ?? $invoice->created_at?->format('Y-m-d H:i:s')),
            'due_date' => (string) ($detail['due_date'] ?? $invoice->due_date?->format('Y-m-d')),
            'paid_at' => (string) ($detail['paid_at'] ?? $invoice->paid_at?->format('Y-m-d H:i:s')),
            'payment_summary' => $detail['payment_summary'] ?? $paymentSummary,
            'refund_actions' => $refundActions,
        ];
    }

    private function buildInvoicePaymentSummary(Invoice $invoice): ?array
    {
        if (! $invoice->relationLoaded('payments')) {
            $invoice->loadMissing(['payments' => fn ($query) => $query->orderByDesc('id')]);
        }

        $payment = $this->resolvePrimaryInvoicePayment($invoice->payments, $invoice->type === InvoiceType::RECHARGE);

        if (! $payment instanceof Payment) {
            return $this->buildBalancePaymentSummary($invoice);
        }

        $refund = (array) data_get((array) ($payment->callback_raw ?? []), 'refund', []);

        return [
            'id' => (int) $payment->id,
            'payment_no' => (string) $payment->payment_no,
            'gateway' => $payment->gatewayKey(),
            'gateway_key' => $payment->gatewayKey(),
            'gateway_label' => $this->resolvePaymentGatewayLabel($payment->gatewayKey()),
            'trade_no' => (string) ($payment->trade_no ?? ''),
            'amount' => number_format((float) $payment->amount, 2, '.', ''),
            'status' => (int) $payment->status,
            'status_label' => $this->resolvePaymentStatusLabel((int) $payment->status),
            'paid_at' => $payment->paid_at?->format('Y-m-d H:i:s'),
            'refund_method' => (string) ($refund['refund_method'] ?? ''),
            'refund_method_label' => (string) ($refund['refund_method_label'] ?? ''),
            'refund_reason' => (string) ($refund['refund_reason'] ?? ''),
            'refunded_at' => (string) ($refund['refunded_at'] ?? ($refund['gmt_refund_pay'] ?? '')),
        ];
    }

    /**
     * 余额支付不创建 Payment 行，但仍然必须在管理端显示为可退款的余额支付。
     * 仅当账单存在对应的负向 invoice_payment 流水时才生成合成摘要，
     * 避免把未支付/零元账单误判为可退款。
     */
    private function buildBalancePaymentSummary(Invoice $invoice): ?array
    {
        if (! in_array((int) $invoice->status, [InvoiceStatus::PAID, InvoiceStatus::PARTIALLY_REFUNDED], true)
            || (float) ($invoice->paid_amount ?? 0) <= 0) {
            return null;
        }

        $hasBalancePayment = AccountTransaction::query()
            ->where('user_id', (int) $invoice->user_id)
            ->where('event_type', FinanceLedgerEventType::INVOICE_PAYMENT)
            ->where('source_type', 'invoice')
            ->where('source_id', (int) $invoice->id)
            ->where('change_amount', '<', 0)
            ->exists();

        if (! $hasBalancePayment) {
            return null;
        }

        return [
            'id' => 0,
            'payment_no' => '',
            'gateway' => PaymentGatewayCode::BALANCE,
            'gateway_key' => PaymentGatewayCode::BALANCE,
            'gateway_label' => $this->resolvePaymentGatewayLabel(PaymentGatewayCode::BALANCE),
            'trade_no' => '',
            'amount' => number_format((float) $invoice->paid_amount, 2, '.', ''),
            'status' => PaymentStatus::SUCCESS,
            'status_label' => $this->resolvePaymentStatusLabel(PaymentStatus::SUCCESS),
            'paid_at' => (string) ($invoice->paid_at ?? ''),
            'refund_method' => '',
            'refund_method_label' => '',
            'refund_reason' => '',
            'refunded_at' => '',
        ];
    }

    private function resolvePrimaryInvoicePayment(iterable $payments, bool $recharge = false): ?Payment
    {
        $collection = collect($payments)
            ->filter(fn (Payment $payment) => $payment->isThirdPartyGateway())
            ->values();

        // 已转入余额的异常支付（重复支付/超额支付）不作为主支付单：
        // 其金额已退回用户余额，展示与退款决策均不应再按该支付单处理。
        $isRefundablePayment = fn (Payment $payment): bool => in_array((int) $payment->status, [PaymentStatus::SUCCESS, PaymentStatus::REFUNDED], true)
            && ($recharge || ! (bool) data_get((array) ($payment->callback_raw ?? []), 'credited_to_balance', false));

        return $collection
            ->first(fn (Payment $payment) => $isRefundablePayment($payment)
                && ! (bool) data_get((array) ($payment->callback_raw ?? []), 'duplicate_paid', false))
            ?? $collection->first($isRefundablePayment);
    }

    private function resolveInvoiceRefundActions(Invoice $invoice, ?array $paymentSummary): array
    {
        $paymentGateway = PaymentGatewayCode::normalize((string) ($paymentSummary['gateway_key'] ?? $paymentSummary['gateway'] ?? ''));
        $normalizedInvoiceType = InvoiceType::normalize((string) ($invoice->type ?? ''));
        $supportsOriginalRefund = $this->paymentService->gatewaySupportsRefund($paymentGateway);
        $partialOriginalRefundBlocked = (int) $invoice->status === InvoiceStatus::PARTIALLY_REFUNDED;
        $blockedReason = '';
        $originalBlockedReason = '';
        $canBalance = false;
        $canOriginal = false;

        if (! in_array((int) $invoice->status, [InvoiceStatus::PAID, InvoiceStatus::PARTIALLY_REFUNDED], true)) {
            $blockedReason = '仅已支付账单支持退款';
        } elseif (in_array($normalizedInvoiceType, [InvoiceType::REFUND, InvoiceType::DEDUCTION, InvoiceType::REFERRAL_CREDIT], true)) {
            $blockedReason = '该类型账单不支持退款';
        } elseif (round((float) ($invoice->paid_amount ?? 0), 2) <= 0) {
            $blockedReason = '0 元账单不支持退款';
        } elseif (($paymentSummary['status'] ?? null) === PaymentStatus::REFUNDED
            && ! $partialOriginalRefundBlocked) {
            $blockedReason = '该账单已完成退款';
        } elseif ($invoice->type === InvoiceType::RECHARGE) {
            $canOriginal = (int) $invoice->status === InvoiceStatus::PAID
                && $supportsOriginalRefund
                && (int) ($paymentSummary['status'] ?? 0) === PaymentStatus::SUCCESS;
            $blockedReason = $canOriginal ? '' : '未找到可原路冲回的充值支付';
            $originalBlockedReason = $blockedReason;
        } elseif ((! $invoice->order instanceof Order || ServiceChangeRecovery::confirmedNotApplied($invoice->order, $invoice) !== true)
            && ($resourceBlockedReason = app(InvoiceRefundResourceGuard::class)->blockedReason($invoice)) !== null) {
            $blockedReason = $resourceBlockedReason;
        } elseif (! is_array($paymentSummary) || $paymentGateway === PaymentGatewayCode::BALANCE) {
            // 余额支付 / 内部账务结算的账单没有第三方支付单：余额扣款走
            // account_transactions，不产生 payments 记录。这类账单原路退款
            // 无从下手（没有网关交易号），但「退回余额」完全可行——
            // PaymentService::refundInvoiceToBalance() 只校验账单状态与用户
            // 归属，不依赖 payment。此前这里直接判「未找到可退款的支付记录」
            // 把两种退款方式一起禁掉，余额支付的账单因此完全退不了款
            // （生产账单 INV202612171944043199：先充值 13 元再用余额付 20 元）。
            $canBalance = true;
            $originalBlockedReason = '该账单以余额支付，没有第三方交易可原路退回，请使用「退回余额」';
        } else {
            $canBalance = true;
            $canOriginal = $supportsOriginalRefund;

            // 混付账单：余额部分无法走第三方网关原路退款，全额会超过该笔交易实收金额，
            // 仅允许「退回余额」，禁止原路退款并给出明确原因。
            $primaryPaymentAmount = round((float) ($paymentSummary['amount'] ?? 0), 2);
            $invoicePaidAmount = round((float) ($invoice->paid_amount ?? $invoice->amount ?? 0), 2);
            $involvesBalance = $primaryPaymentAmount > 0
                && $invoicePaidAmount - $primaryPaymentAmount > 0.0001;

            if ($partialOriginalRefundBlocked) {
                // 网关部分退款已落地后，继续走原路会在 PaymentService 内被拒绝，因此这里提前关闭该入口。
                $canOriginal = false;
                $originalBlockedReason = '部分退款账单不能再次原路退款，请使用「退回余额」';
            } elseif ($involvesBalance) {
                $canOriginal = false;
                $originalBlockedReason = '该账单包含余额支付，无法全额原路退款，请使用「退回余额」';
            } elseif (! $canOriginal) {
                $originalBlockedReason = '当前支付方式不支持原路退款';
            }
        }

        return [
            'can_balance' => $canBalance,
            'can_original' => $canOriginal,
            'blocked_reason' => $blockedReason,
            'original_blocked_reason' => $originalBlockedReason,
        ];
    }

    private function resolvePaymentStatusLabel(int $status): string
    {
        return match ($status) {
            PaymentStatus::SUCCESS => '已支付',
            PaymentStatus::FAILED => '失败',
            PaymentStatus::REFUNDED => '已退款',
            PaymentStatus::CANCELLED => '已取消',
            default => '未支付',
        };
    }
}
