<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth\V2\Passkey;

/**
 * 删除 Passkey：与注册挑战下发共用同一套 step-up 校验规则（当前密码，开启 2FA 时需附带验证码或恢复码）。
 */
class PasskeyDestroyRequest extends PasskeyRegisterOptionsRequest {}
