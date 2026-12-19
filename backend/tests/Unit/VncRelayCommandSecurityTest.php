<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\VncRelayCommand;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class VncRelayCommandSecurityTest extends TestCase
{
    public function test_connection_and_buffer_limits_stay_within_select_safety_bounds(): void
    {
        $reflection = new ReflectionClass(VncRelayCommand::class);

        $this->assertSame(256, $reflection->getConstant('MAX_CONNECTIONS'));
        $this->assertSame(67108864, $reflection->getConstant('MAX_GLOBAL_BUFFER_BYTES'));
        $this->assertSame(16384, $reflection->getConstant('UPSTREAM_HANDSHAKE_MAX_BYTES'));
    }

    public function test_apply_mask_matches_rfc6455_bytewise_xor_for_all_lengths(): void
    {
        $command = new VncRelayCommand;
        $method = new ReflectionMethod($command, 'applyMask');
        $method->setAccessible(true);

        $maskKey = "\x12\x34\x56\x78";
        foreach (['', 'a', 'ab', 'abc', 'abcd', 'hello world! vnc relay frame', random_bytes(1025)] as $payload) {
            $expected = '';
            $length = strlen($payload);
            for ($i = 0; $i < $length; $i++) {
                $expected .= chr(ord($payload[$i]) ^ ord($maskKey[$i % 4]));
            }

            $actual = $method->invoke($command, $payload, $maskKey);
            $this->assertSame($expected, $actual);
        }
    }

    public function test_waiting_for_one_upstream_does_not_prevent_another_session_from_forwarding(): void
    {
        [$waiting, $waitingPeer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        [$upstream, $upstreamPeer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        [$client, $clientPeer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $sockets = [$waiting, $waitingPeer, $upstream, $upstreamPeer, $client, $clientPeer];
        foreach ($sockets as $socket) {
            stream_set_blocking($socket, false);
        }

        try {
            $command = new VncRelayCommand;
            $connections = new \ReflectionProperty($command, 'connections');
            $connections->setValue($command, [
                1 => ['upstream' => $waiting, 'upstream_handshake' => [
                    'phase' => 'read', 'response' => '', 'deadline' => microtime(true) + 5,
                ]],
                2 => ['client' => $client, 'upstream' => $upstream, 'client_in' => '', 'client_out' => '',
                    'upstream_in' => '', 'upstream_out' => '', 'handshake_done' => true, 'upstream_alive' => false],
            ]);

            (new ReflectionMethod($command, 'advanceUpstreamHandshake'))->invoke($command, 1);
            $read = new ReflectionMethod($command, 'readUpstreamSocket');
            fwrite($upstreamPeer, "\x89\x00");
            $read->invoke($command, 2);
            $this->assertFalse($connections->getValue($command)[2]['upstream_alive']);
            $frame = "\x82\x03RFB";
            fwrite($upstreamPeer, $frame);
            $read->invoke($command, 2);
            $this->assertTrue($connections->getValue($command)[2]['upstream_alive']);
            (new ReflectionMethod($command, 'writeSocketBuffer'))->invoke($command, 2, 'client');
            $this->assertSame($frame, fread($clientPeer, 64));
            $this->assertSame('read', $connections->getValue($command)[1]['upstream_handshake']['phase']);
        } finally {
            foreach ($sockets as $socket) {
                fclose($socket);
            }
        }
    }

    public function test_frame_parser_rejects_payload_sizes_above_buffer_limit_before_reading_body(): void
    {
        $relay = new VncRelayCommand;
        $method = new ReflectionMethod($relay, 'extractFrame');
        $buffer = "\x82\x7f".pack('NN', 0, 2 * 1024 * 1024);
        $this->expectExceptionMessage('无效的 WebSocket 扩展长度');

        $method->invokeArgs($relay, [&$buffer, false]);
    }

    public function test_close_with_reason_flushes_close_frame_before_closing_socket(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair);
        [$serverSide, $clientPeer] = $pair;
        stream_set_blocking($serverSide, false);
        stream_set_blocking($clientPeer, false);

        try {
            $command = new class extends VncRelayCommand {};
            $reflection = new ReflectionClass(VncRelayCommand::class);
            $connectionsProp = $reflection->getProperty('connections');
            $connectionsProp->setAccessible(true);

            $connId = (int) $serverSide;
            // 放入大于常见 socket 写测试或验证 partial flush 场景：直接检测 writeSocketBuffer 后的关闭与数据完整。
            $connectionsProp->setValue($command, [
                $connId => [
                    'client' => $serverSide,
                    'client_in' => '',
                    'client_out' => '',
                    'upstream' => null,
                    'upstream_in' => '',
                    'upstream_out' => '',
                    'handshake_done' => true,
                    'close_after_flush' => false,
                    'token' => 'test-token',
                    'created_at' => time(),
                    'last_activity_at' => time(),
                ],
            ]);

            $closeMethod = new ReflectionMethod(VncRelayCommand::class, 'closeWithReason');
            $closeMethod->setAccessible(true);
            $closeMethod->invoke($command, $connId, 1011, '上游关闭测试');

            $received = '';
            for ($i = 0; $i < 10; $i++) {
                $chunk = @fread($clientPeer, 4096);
                if (is_string($chunk) && $chunk !== '') {
                    $received .= $chunk;
                }
                if ($received !== '') {
                    break;
                }
                usleep(5000);
            }

            $this->assertNotSame('', $received);
            // 验证 RFC 6455 close frame (FIN=1, opcode=0x8 => first byte 0x88) 完整送达对端
            $this->assertSame(0x88, ord($received[0]));
            $this->assertStringContainsString('上游关闭测试', $received);
            // 写完后连接已被 cleanly 关闭清理
            $this->assertArrayNotHasKey($connId, $connectionsProp->getValue($command));
        } finally {
            if (is_resource($clientPeer)) {
                @fclose($clientPeer);
            }
            if (is_resource($serverSide)) {
                @fclose($serverSide);
            }
        }
    }

    public function test_close_after_flush_keeps_connection_open_when_client_out_still_buffered(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair);
        [$serverSide, $clientPeer] = $pair;
        stream_set_blocking($serverSide, false);
        stream_set_blocking($clientPeer, false);

        try {
            $command = new VncRelayCommand;
            $reflection = new ReflectionClass(VncRelayCommand::class);
            $connectionsProp = $reflection->getProperty('connections');
            $connectionsProp->setAccessible(true);

            // 使用超过内核写缓冲的大 pending payload，强制 fwrite 只写出部分字节
            $largePending = str_repeat('X', 4 * 1024 * 1024);
            $connId = (int) $serverSide;
            $connectionsProp->setValue($command, [
                $connId => [
                    'client' => $serverSide,
                    'client_in' => '',
                    'client_out' => $largePending,
                    'upstream' => null,
                    'upstream_in' => '',
                    'upstream_out' => '',
                    'handshake_done' => true,
                    'close_after_flush' => false,
                    'token' => 'test-token',
                    'created_at' => time(),
                    'last_activity_at' => time(),
                ],
            ]);

            $closeMethod = new ReflectionMethod(VncRelayCommand::class, 'closeWithReason');
            $closeMethod->setAccessible(true);
            $closeMethod->invoke($command, $connId, 1011, '待刷完');

            $connections = $connectionsProp->getValue($command);
            $this->assertArrayHasKey($connId, $connections);
            $this->assertTrue((bool) ($connections[$connId]['close_after_flush'] ?? false));
            $this->assertTrue(is_resource($serverSide));
        } finally {
            if (is_resource($clientPeer)) {
                @fclose($clientPeer);
            }
            if (is_resource($serverSide)) {
                @fclose($serverSide);
            }
        }
    }

    public function test_connect_upstream_rejects_crlf_injection_and_parses_websocket_accept(): void
    {
        $command = new VncRelayCommand;
        $method = new ReflectionMethod($command, 'connectUpstream');
        $method->setAccessible(true);

        $cases = [
            [
                'host' => 'vnc.example.test',
                'port' => 6080,
                'path' => "ws\r\nX-Injected: 1",
                'origin' => 'https://console.example.test',
            ],
            [
                'host' => "vnc.example.test\r\nX-Host: evil",
                'port' => 6080,
                'path' => 'ws',
                'origin' => 'https://console.example.test',
            ],
            [
                'host' => 'vnc.example.test',
                'port' => 6080,
                'path' => 'ws',
                'origin' => "https://console.example.test\0evil",
            ],
        ];

        foreach ($cases as $params) {
            try {
                $method->invoke($command, $params);
                $this->fail('Expected CRLF/NUL header injection in VNC upstream params to be rejected.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('上游握手参数包含非法控制字符', $exception->getMessage());
            }
        }

        $parseHeaders = new ReflectionMethod($command, 'parseHttpHeaders');
        $parseHeaders->setAccessible(true);
        $headers = $parseHeaders->invoke($command, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nSec-WebSocket-Accept: abc123\r\n");
        $this->assertSame('abc123', $headers['sec-websocket-accept']);
    }
}
