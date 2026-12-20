<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Mail\MailDeliveryClassifier;
use App\Services\Mail\MailDeliveryException;
use App\Services\Mail\SmtpMailTransport;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Tests\TestCase;

class SmtpMailTransportTest extends TestCase
{
    #[DataProvider('resolvedAddresses')]
    public function test_transport_pins_socket_and_keeps_tls_peer_name(string $ip, string $socketHost): void
    {
        $manager = new class($this->app) extends MailManager
        {
            public ?Mailer $builtMailer = null;

            public function build($config)
            {
                return $this->builtMailer = parent::build($config);
            }
        };
        Mail::swap($manager);
        Event::listen(MessageSending::class, static fn (): bool => false);

        $transport = new class($ip) extends SmtpMailTransport
        {
            public int $dnsLookups = 0;

            public function __construct(private readonly string $ip) {}

            protected function resolveHostAddresses(string $host): array
            {
                $this->dnsLookups++;

                return [$this->ip];
            }
        };
        $transport->sendHtml($this->account(), 'recipient@example.test', 'Hello', '<p>Hello</p>');

        $this->assertSame(1, $transport->dnsLookups);
        $smtp = $manager->builtMailer?->getSymfonyTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $smtp);
        $stream = $smtp->getStream();
        $this->assertInstanceOf(SocketStream::class, $stream);
        $this->assertSame($socketHost, $stream->getHost());
        $this->assertSame('smtp.example.test', $stream->getStreamOptions()['ssl']['peer_name']);
        $this->assertTrue($stream->isTLS());
    }

    public static function resolvedAddresses(): array
    {
        return [
            ['8.8.8.8', '8.8.8.8'],
            ['2606:4700:4700::1111', '[2606:4700:4700::1111]'],
        ];
    }

    public function test_invalid_sender_is_permanent_and_stops_before_dns(): void
    {
        $transport = $this->getMockBuilder(SmtpMailTransport::class)
            ->onlyMethods(['resolveHostAddresses'])
            ->getMock();
        $transport->expects($this->never())->method('resolveHostAddresses');

        try {
            $transport->sendHtml(
                $this->account() + ['from_address' => "sender@example.test\r\n"],
                'recipient@example.test',
                'Hello',
                '<p>Hello</p>',
            );
            $this->fail('发件人含换行时必须拒收');
        } catch (MailDeliveryException $exception) {
            $this->assertFalse($exception->isRetryable());
            $this->assertSame(MailDeliveryClassifier::REASON_INVALID_SENDER, $exception->failureReason);
        }
    }

    public function test_port_25_without_explicit_encryption_logs_plaintext_warning(): void
    {
        Log::spy();
        Event::listen(MessageSending::class, static fn (): bool => false);

        $transport = new class extends SmtpMailTransport
        {
            protected function resolveHostAddresses(string $host): array
            {
                return ['8.8.8.8'];
            }
        };

        $transport->sendHtml(
            ['port' => 25] + $this->account(),
            'recipient@example.test',
            'Hello',
            '<p>Hello</p>',
        );

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, '端口 25 未配置加密方式'));
    }

    private function account(): array
    {
        return [
            'host' => 'smtp.example.test',
            'port' => 465,
            'username' => 'sender@example.test',
            'password' => 'test-password',
        ];
    }
}
