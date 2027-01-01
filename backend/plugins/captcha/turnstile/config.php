<?php

declare(strict_types=1);

use TuraIDC\Plugins\Captcha\Turnstile\TurnstilePlugin;

return [
    'info' => [
        'domain' => 'captcha',
        'slug' => 'turnstile',
        'key' => 'turnstile',
        'name' => 'Cloudflare Turnstile',
        'version' => '1.0.0',
        'entry' => TurnstilePlugin::class,
        'capabilities' => ['config', 'verify', 'script'],
        'extra' => [
            'driver_binding' => [
                'binding_key' => 'captcha_driver',
                'provider_key' => 'turnstile',
            ],
        ],
    ],
    // 场景开关为 captcha 域各插件共用，见 plugins/captcha/scene-switches.php
    'config' => array_merge([
        'basic_notice' => [
            'title' => '配置说明',
            'type' => 'notice',
            'theme' => 'info',
            'content' => '在 Cloudflare 仪表盘 → Turnstile 新建 Widget，把「站点密钥」填入 Site Key、'
                .'「密钥」填入 Secret Key。Site Key 会下发前端，Secret Key 仅留在服务端，保存后不再明文回显。'
                .'Widget 的「域名」列表须包含实际访问本站的域名，否则前端组件会拒绝渲染。',
        ],
        'site_key' => [
            'title' => 'Site Key（站点密钥）',
            'type' => 'text',
            'value' => '',
            'required' => true,
            'placeholder' => '形如 0x4AAAAAAA...',
            'description' => '公开参数，用于前端初始化 Turnstile 组件。',
        ],
        'secret_key' => [
            'title' => 'Secret Key（密钥）',
            'type' => 'password',
            'value' => '',
            'required' => true,
            'secret' => true,
            'placeholder' => '形如 0x4AAAAAAA...',
            'description' => '服务端校验密钥，仅用于向 Cloudflare 兑换 token，不会下发前端。',
        ],

        'appearance_divider' => [
            'title' => '组件外观',
            'type' => 'divider',
            // 各项都有合理默认值，默认收起，避免管理员误改
            'collapsible' => true,
        ],
        'widget_appearance' => [
            'title' => '呈现方式',
            'type' => 'select',
            'value' => 'interaction-only',
            'required' => false,
            'options' => [
                ['label' => '无感（仅在需要交互时才显示）', 'value' => 'interaction-only'],
                ['label' => '始终显示验证组件', 'value' => 'always'],
                ['label' => '执行时显示', 'value' => 'execute'],
            ],
            'description' => '默认「无感」：点击提交后在后台静默完成验证，用户看不到任何组件；'
                .'仅当 Cloudflare 判定需要人工挑战时，才在提交按钮上方显示验证组件。'
                .'选择「始终显示」则每次都在按钮上方展示组件（含通过后的绿色提示）。',
        ],
        'widget_theme' => [
            'title' => '主题',
            'type' => 'select',
            'value' => 'auto',
            'required' => false,
            'options' => [
                ['label' => '跟随系统', 'value' => 'auto'],
                ['label' => '浅色', 'value' => 'light'],
                ['label' => '深色', 'value' => 'dark'],
            ],
        ],
        'widget_size' => [
            'title' => '尺寸',
            'type' => 'select',
            'value' => 'normal',
            'required' => false,
            'options' => [
                ['label' => '标准（300×65）', 'value' => 'normal'],
                ['label' => '自适应宽度', 'value' => 'flexible'],
                ['label' => '紧凑（150×140）', 'value' => 'compact'],
            ],
        ],
        'widget_language' => [
            'title' => '语言',
            'type' => 'select',
            'value' => 'zh-cn',
            'required' => false,
            'options' => [
                ['label' => '跟随浏览器', 'value' => 'auto'],
                ['label' => '简体中文', 'value' => 'zh-cn'],
                ['label' => '繁体中文', 'value' => 'zh-tw'],
                ['label' => 'English', 'value' => 'en'],
            ],
        ],

        'advanced_divider' => [
            'title' => '高级',
            'type' => 'divider',
            'collapsible' => true,
        ],
        'request_timeout' => [
            'title' => '校验请求超时（秒）',
            'type' => 'number',
            'value' => 10,
            'min' => 3,
            'max' => 30,
            'required' => false,
            'description' => '服务端向 Cloudflare 兑换 token 的 HTTP 超时。',
        ],
        'sdk_timeout' => [
            'title' => '组件加载超时（秒）',
            'type' => 'number',
            'value' => 15,
            'min' => 5,
            'max' => 60,
            'required' => false,
            'description' => '浏览器加载 Cloudflare 验证组件的超时。'
                .'challenges.cloudflare.com 在网络受限环境下可能长时间无响应而不报错，'
                .'超过此时长即提示用户「连接超时，请联系管理员」，避免按钮一直转圈。',
        ],
        'replay_ttl' => [
            'title' => '防重放缓存时长（秒）',
            'type' => 'number',
            'value' => 300,
            'min' => 60,
            'max' => 1800,
            'required' => false,
            'description' => 'Turnstile token 本身即为一次性凭据（约 300 秒过期）。'
                .'这里额外在本地记录已用过的 token，使重复提交在不请求 Cloudflare 的情况下即被拒绝。',
        ],

        'auth_pages_divider' => [
            'title' => '需登录界面门禁（仅需登录界面）',
            'type' => 'divider',
        ],
        'auth_pages_notice' => [
            'title' => '保护范围说明',
            'type' => 'notice',
            'theme' => 'info',
            'content' => '开启后，用户控制台与管理后台等所有需要登录才能访问的界面都会在进入前要求完成一次 Cloudflare Turnstile 人机验证；'
                .'官网首页、商品目录、帮助文档、公告等无需登录即可查看的公开页面不受影响。',
        ],
        'auth_pages_client_enabled' => [
            'title' => '用户控制台（登录后全部界面）',
            'type' => 'switch',
            'value' => true,
            'required' => false,
            'description' => '对用户控制台内全部需登录界面开启 Turnstile 人机验证门禁。',
        ],
        'auth_pages_admin_enabled' => [
            'title' => '管理后台（登录后全部界面）',
            'type' => 'switch',
            'value' => true,
            'required' => false,
            'description' => '对管理后台内全部需登录界面开启 Turnstile 人机验证门禁（可关闭作为逃生通道）。',
        ],
        'auth_pages_appearance' => [
            'title' => '需登录界面呈现方式',
            'type' => 'select',
            'value' => 'always',
            'required' => false,
            'options' => [
                ['label' => '始终显示验证组件（推荐）', 'value' => 'always'],
                ['label' => '无感（仅在需要交互时显示）', 'value' => 'interaction-only'],
                ['label' => '执行时显示', 'value' => 'execute'],
            ],
            'description' => '控制用户控制台与管理后台门禁页中 Turnstile 组件的展示方式。',
        ],
        'auth_pages_ttl_minutes' => [
            'title' => '验证通过有效时长（分钟）',
            'type' => 'number',
            'value' => 720,
            'min' => 5,
            'max' => 10080,
            'required' => false,
            'description' => '单次登录后界面验证通过后，在当前会话令牌内免重复挑战的时长（默认 720 分钟 = 12 小时）。',
        ],

        'register_interactive_divider' => [
            'title' => '注册交互式验证',
            'type' => 'divider',
        ],
        'register_interactive_enabled' => [
            'title' => '注册时强制交互式 Turnstile',
            'type' => 'switch',
            'value' => true,
            'required' => false,
            'description' => '开启后，注册页面始终以可见交互式形态（appearance: always）展示 Turnstile 验证组件，'
                .'不受上方全局无感模式影响，防止自动注册脚本绕过。',
        ],
        'register_site_key' => [
            'title' => '注册专用交互式 Site Key（可选）',
            'type' => 'text',
            'value' => '',
            'required' => false,
            'placeholder' => '留空则复用上方主 Site Key',
            'description' => '若在 Cloudflare 仪表盘单独创建了 Managed / Interactive 注册专用 Widget，可在此填入其 Site Key。',
        ],
        'register_secret_key' => [
            'title' => '注册专用交互式 Secret Key（可选）',
            'type' => 'password',
            'value' => '',
            'required' => false,
            'secret' => true,
            'placeholder' => '留空则复用上方主 Secret Key',
            'description' => '与注册专用 Site Key 配对的 Secret Key；留空时复用主 Secret Key。',
        ],
    ], require __DIR__.'/../scene-switches.php'),
];
