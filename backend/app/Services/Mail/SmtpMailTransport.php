<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Support\PublicIpPolicy;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;

class SmtpMailTransport
{
    private const MIN_TIMEOUT_SECONDS = 1;

    private const MAX_TIMEOUT_SECONDS = 30;

    private const DEFAULT_TIMEOUT_SECONDS = 8;

    /**
     * @param  array<string, mixed>  $account
     */
    public function sendHtml(array $account, string $to, string $subject, string $html): void
    {
        // 收件人先判：空/非法时抛永久失败，让调用方一次判死而不是按队列重投 3 次。
        // 这一步必须在真正连 SMTP 之前——坏地址重投永远不会成功。
        $recipient = MailRecipient::normalize($to);
        if ($recipient === null) {
            throw MailDeliveryException::permanent(
                '收件人邮箱为空或格式非法',
                MailDeliveryClassifier::REASON_INVALID_RECIPIENT,
            );
        }

        $host = trim((string) ($account['host'] ?? ''));
        $port = (int) (($account['port'] ?? 0) ?: 0);
        $rawUsername = (string) ($account['username'] ?? '');
        $username = trim($rawUsername);
        $password = (string) ($account['password'] ?? '');
        $fromName = str_replace(["\r", "\n"], '', trim((string) ($account['from_name'] ?? config('app.name', '图拉云'))));
        // 发件人地址允许与 SMTP 账号不同：未配置（留空）时回退使用账号，保持老配置行为不变。
        $rawFromAddress = (string) ($account['from_address'] ?? '');
        $rawFromAddress = trim($rawFromAddress, " \t") === '' ? $rawUsername : $rawFromAddress;
        $fromAddress = trim($rawFromAddress);

        if ($host === '' || $port <= 0 || $port > 65535 || $username === '' || $password === '') {
            // 通道未配置属于「站长还没配好」：按可重试处理（配好之后重投即可成功）
            throw MailDeliveryException::transient(
                '邮件接口配置不完整',
                MailDeliveryClassifier::REASON_CHANNEL_UNCONFIGURED,
            );
        }

        if (strpbrk($rawFromAddress, "\r\n") !== false || filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false) {
            throw MailDeliveryException::permanent(
                '发件人邮箱格式非法',
                MailDeliveryClassifier::REASON_INVALID_SENDER,
            );
        }

        $socketHost = $this->resolveSocketHost($host);
        $configuredEncryption = isset($account['encryption']) ? (string) $account['encryption'] : null;
        $encryption = $this->resolveEncryption($port, $configuredEncryption);
        if ($encryption === null && trim((string) $configuredEncryption) === '') {
            Log::warning('[mail:smtp] SMTP 端口 25 未配置加密方式，认证凭据将以明文传输，建议改用 TLS/SSL 或显式配置 encryption=none', [
                'host' => $host,
                'port' => $port,
            ]);
        }
        try {
            $mailer = Mail::build(array_replace(config('mail.mailers.smtp'), [
                'name' => 'smtp',
                'host' => $socketHost,
                'port' => $port,
                'username' => $username,
                'password' => $password,
                'encryption' => $encryption,
                'timeout' => $this->resolveTimeoutSeconds(
                    isset($account['timeout_seconds']) ? (int) $account['timeout_seconds'] : null
                ),
            ]));
            $transport = $mailer->getSymfonyTransport();
            $stream = $transport instanceof EsmtpTransport ? $transport->getStream() : null;
            if (! $stream instanceof SocketStream) {
                throw new \RuntimeException('SMTP socket stream missing');
            }

            $options = $stream->getStreamOptions();
            $options['ssl']['peer_name'] = rtrim(trim($host, '[]'), '.');
            $stream->setStreamOptions($options);

            $mailer->html($html, function ($message) use ($recipient, $subject, $fromAddress, $fromName): void {
                $message->to($recipient)->subject($subject)->from($fromAddress, $fromName);
            });
        } catch (Throwable $exception) {
            [$publicMessage, $category] = $this->classifyTransportError($exception);

            Log::warning('[mail:smtp] 邮件发送传输失败', [
                'host' => $host,
                'port' => $port,
                'category' => $category,
                'exception' => $exception::class,
                'message' => SensitiveDataSanitizer::sanitizeText($exception->getMessage()),
            ]);

            // 连接/超时/厂商拒绝：仅向调用方返回脱敏后的分类错误提示，原始异常处理链保留供系统排查
            throw MailDeliveryException::transient(
                $publicMessage,
                MailDeliveryClassifier::REASON_TRANSPORT_ERROR,
                $exception,
            );
        }
    }

    /**
     * 校验全部 A/AAAA 记录，连接时使用其中一个已通过校验的数值地址。
     */
    private function resolveSocketHost(string $host): string
    {
        $normalized = strtolower(trim($host));
        $ipCandidate = str_starts_with($normalized, '[') && str_ends_with($normalized, ']')
            ? substr($normalized, 1, -1)
            : $normalized;

        if ($ipCandidate === '' || str_contains($ipCandidate, '://') || str_contains($ipCandidate, '/') || str_contains($ipCandidate, '@')) {
            throw MailDeliveryException::transient(
                'SMTP 主机地址格式非法',
                MailDeliveryClassifier::REASON_TRANSPORT_ERROR,
            );
        }

        if (filter_var($ipCandidate, FILTER_VALIDATE_IP) !== false) {
            if (! $this->allowsPrivateRelay() && ! PublicIpPolicy::allows($ipCandidate)) {
                Log::warning('[mail:smtp] 已拦截指向内网或保留地址的 SMTP 主机', [
                    'host' => $host,
                    'addresses' => [$ipCandidate],
                ]);

                throw MailDeliveryException::transient(
                    'SMTP 主机地址禁止使用内网或保留地址',
                    MailDeliveryClassifier::REASON_TRANSPORT_ERROR,
                );
            }

            return $this->formatSocketAddress($ipCandidate);
        }

        if (filter_var($normalized, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || preg_match('/\A(?:[0-9]+|0x[0-9a-f]+)(?:\.(?:[0-9]+|0x[0-9a-f]+)){0,3}\.?\z/', $normalized) === 1) {
            throw MailDeliveryException::transient(
                'SMTP 主机地址格式非法',
                MailDeliveryClassifier::REASON_TRANSPORT_ERROR,
            );
        }

        if ($this->allowsPrivateRelay()) {
            return $normalized;
        }

        $addresses = $this->resolveHostAddresses($normalized);
        if ($addresses === []) {
            Log::warning('[mail:smtp] SMTP 主机域名解析失败', [
                'host' => $host,
            ]);

            throw MailDeliveryException::transient(
                'SMTP 主机域名解析失败，请检查邮件服务器配置',
                MailDeliveryClassifier::REASON_TRANSPORT_ERROR,
            );
        }

        foreach ($addresses as $address) {
            if (! PublicIpPolicy::allows($address)) {
                Log::warning('[mail:smtp] 已拦截解析到内网或保留地址的 SMTP 主机', [
                    'host' => $host,
                    'addresses' => $addresses,
                ]);

                throw MailDeliveryException::transient(
                    'SMTP 主机地址禁止解析到内网或保留地址',
                    MailDeliveryClassifier::REASON_TRANSPORT_ERROR,
                );
            }
        }

        return $this->formatSocketAddress($addresses[0]);
    }

    private function formatSocketAddress(string $ip): string
    {
        $ip = trim($ip, '[] ');

        return str_contains($ip, ':') ? '['.$ip.']' : $ip;
    }

    /**
     * @return list<string>
     */
    protected function resolveHostAddresses(string $host): array
    {
        if (app()->environment('testing') && str_ends_with($host, '.test')) {
            return ['8.8.8.8'];
        }

        $addresses = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    $address = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
                    if ($address !== '') {
                        $addresses[] = $address;
                    }
                }
            }
        }

        if ($addresses === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $addresses = array_map('strval', $fallback);
            }
        }

        return array_values(array_unique(array_filter($addresses, static fn (string $address): bool => $address !== '')));
    }

    private function allowsPrivateRelay(): bool
    {
        $raw = array_key_exists('MAIL_SMTP_ALLOW_PRIVATE_RELAY', $_ENV)
            ? $_ENV['MAIL_SMTP_ALLOW_PRIVATE_RELAY']
            : (array_key_exists('MAIL_SMTP_ALLOW_PRIVATE_RELAY', $_SERVER)
                ? $_SERVER['MAIL_SMTP_ALLOW_PRIVATE_RELAY']
                : getenv('MAIL_SMTP_ALLOW_PRIVATE_RELAY'));

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function classifyTransportError(Throwable $exception): array
    {
        $message = strtolower($exception->getMessage());

        if (str_contains($message, 'timed out') || str_contains($message, 'timeout')) {
            return ['邮件服务器连接超时，请稍后重试', 'timeout'];
        }

        if (
            str_contains($message, '535')
            || str_contains($message, 'auth')
            || str_contains($message, 'credentials')
            || str_contains($message, 'username and password')
        ) {
            return ['SMTP 身份认证失败，请检查发信账号配置', 'authentication'];
        }

        if (
            str_contains($message, 'ssl')
            || str_contains($message, 'tls')
            || str_contains($message, 'certificate')
            || str_contains($message, 'handshake')
            || str_contains($message, 'stream_socket_enable_crypto')
        ) {
            return ['邮件服务器 TLS/SSL 安全连接失败，请检查加密配置', 'tls'];
        }

        if (
            str_contains($message, 'connection refused')
            || str_contains($message, 'unable to connect')
            || str_contains($message, 'could not connect')
            || str_contains($message, 'no route')
            || str_contains($message, 'network')
            || str_contains($message, 'getaddrinfo')
            || str_contains($message, 'dns')
        ) {
            return ['无法连接邮件服务器，请检查服务器网络与端口配置', 'connection'];
        }

        return ['邮件服务传输异常，请稍后重试', 'transport'];
    }

    private function resolveEncryption(int $port, ?string $configured): ?string
    {
        $normalized = trim((string) $configured);
        if ($normalized !== '') {
            return strtolower($normalized) === 'none' ? null : strtolower($normalized);
        }

        return match ($port) {
            465 => 'ssl',
            25 => null,
            default => 'tls',
        };
    }

    private function resolveTimeoutSeconds(?int $configured): int
    {
        if ($configured === null) {
            return self::DEFAULT_TIMEOUT_SECONDS;
        }

        return max(self::MIN_TIMEOUT_SECONDS, min(self::MAX_TIMEOUT_SECONDS, $configured));
    }
}
