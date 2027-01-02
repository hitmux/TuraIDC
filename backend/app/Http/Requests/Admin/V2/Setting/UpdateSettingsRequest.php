<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Setting;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Models\AdminUser;
use App\Models\Setting;
use App\Services\System\SettingService;
use App\Support\TextSanitizer;
use Illuminate\Validation\Validator;

class UpdateSettingsRequest extends AdminFormRequest
{
    /**
     * 原样落库的代码片段键：站长粘贴的统计代码是完整 HTML 片段（含 <script> 标签），
     * TextSanitizer::clean 的 strip_tags 会连标签带内容整段删掉，表现为「保存成功但内容消失」；
     * html_entity_decode 还会静默改写 JS 字符串里的实体。
     *
     * 安全边界：仅超级管理员（AdminPermissions::ALL）可修改本组键，普通子管理员即便拥有
     * SETTINGS_MANAGE 也必须 403 拒绝；每次变更均强制写入操作审计日志，且仅允许官网公开面注入。
     */
    public const RAW_CODE_KEYS = [
        'analytics_head_code',
    ];

    /** 单个代码片段最大允许 20KB，避免恶意或失误提交超大脚本拖垮缓存与页面渲染 */
    public const RAW_CODE_MAX_BYTES = 20480;

    public function authorize(): bool
    {
        $operator = $this->user();
        app(SettingService::class)->assertGenericGroupAuthorized(
            $this->normalizedGroupFromInput(),
            SettingService::GENERIC_OPERATION_WRITE,
            $operator instanceof AdminUser ? $operator : null,
        );

        return true;
    }

    public function rules(): array
    {
        return [
            'group' => ['nullable', 'string', 'max:50'],
            'settings' => ['required', 'array'],
            'per_page' => ['prohibited'],
            'pageSize' => ['prohibited'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $rawGroup = $this->input('group');
                if (is_string($rawGroup) && $rawGroup !== '') {
                    $normalizedInputGroup = strtolower(trim($rawGroup));
                    if ($rawGroup !== $normalizedInputGroup) {
                        $validator->errors()->add('group', '配置分组仅允许规范小写且不能包含前后空白');
                    }
                }

                $rawSettings = $this->input('settings', []);
                if (! is_array($rawSettings)) {
                    return;
                }

                $normalizedGroup = $this->normalizedGroupFromInput();
                $seenKeys = [];

                foreach ($rawSettings as $rawKey => $value) {
                    $keyStr = (string) $rawKey;
                    $normalizedKey = strtolower(trim($keyStr));

                    if ($normalizedKey === '') {
                        $validator->errors()->add('settings', '配置键名不能为空');

                        continue;
                    }

                    if ($keyStr !== $normalizedKey) {
                        $validator->errors()->add('settings.'.$keyStr, '配置键名仅允许规范小写且不能包含前后空白');
                    }

                    if (isset($seenKeys[$normalizedKey])) {
                        $validator->errors()->add('settings.'.$keyStr, '配置键名存在大小写或空白重复');
                    } else {
                        $seenKeys[$normalizedKey] = true;
                    }

                    if (! in_array($normalizedKey, self::RAW_CODE_KEYS, true)) {
                        continue;
                    }

                    if ($normalizedGroup !== 'basic') {
                        $validator->errors()->add('settings.'.$keyStr, '统计代码仅允许在基础设置分组中配置');
                    }

                    if ($value !== null && ! is_string($value)) {
                        $validator->errors()->add('settings.'.$keyStr, '统计代码必须为字符串');

                        continue;
                    }

                    if (is_string($value) && strlen($value) > self::RAW_CODE_MAX_BYTES) {
                        $validator->errors()->add('settings.'.$keyStr, '统计代码长度不能超过 20KB');
                    }
                }
            },
        ];
    }

    /**
     * 返回本次请求中涉及的原始代码片段键名列表。
     *
     * @return list<string>
     */
    public function rawCodeKeysInRequest(): array
    {
        $rawSettings = (array) $this->validated('settings', []);
        $normalizedKeys = array_values(array_unique(array_map(
            static fn (string|int $key): string => strtolower(trim((string) $key)),
            array_keys($rawSettings)
        )));

        return array_values(array_intersect(self::RAW_CODE_KEYS, $normalizedKeys));
    }

    public function group(): string
    {
        $group = strtolower(trim((string) $this->validated('group', 'system')));

        return $group !== '' ? $group : 'system';
    }

    private function normalizedGroupFromInput(): string
    {
        $group = strtolower(trim((string) $this->input('group', 'system')));

        return $group !== '' ? $group : 'system';
    }

    /**
     * 设置项落库前统一剥掉 HTML 标签。
     *
     * 站点名等设置会被 SEO 渲染拼进公开页 HTML，此前写入端不做任何消毒，全靠渲染
     * 端逐处转义兜底——任何新增的渲染路径只要漏一个 e()，就会重新变成存储型 XSS。
     * 现网 74 条设置中含 HTML 标签的为 0 条，说明没有任何设置项依赖标记，可安全剥离。
     *
     * 两类值跳过：
     * - Setting::isSensitiveKey() 标识的密钥/证书，值是任意字节串，剥标签会损坏内容；
     * - RAW_CODE_KEYS 与合法 JSON（如 home_hero.slides、traffic_package_catalog.items），
     *   属代码或结构化配置，整串剥标签会破坏结构，其内部文本由各自的渲染端负责转义。
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $settings = (array) $this->validated('settings', []);

        foreach ($settings as $key => $value) {
            $normalizedKey = strtolower(trim((string) $key));
            if (
                ! is_string($value)
                || Setting::isSensitiveKey($normalizedKey)
                || in_array($normalizedKey, self::RAW_CODE_KEYS, true)
            ) {
                continue;
            }

            if ($this->looksLikeJson($value)) {
                continue;
            }

            $settings[$key] = TextSanitizer::clean($value, preserveNewLines: true);
        }

        return $settings;
    }

    private function looksLikeJson(string $value): bool
    {
        $trimmed = trim($value);

        if (! str_starts_with($trimmed, '{') && ! str_starts_with($trimmed, '[')) {
            return false;
        }

        json_decode($trimmed, true);

        return json_last_error() === JSON_ERROR_NONE;
    }
}
