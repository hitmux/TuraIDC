<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class ServiceConsoleAreaRejectionTest extends TestCase
{
    public function test_missing_or_forged_ticket_is_rejected_without_server_error_or_ticket_echo(): void
    {
        foreach (['', 'synthetic-forged-console-ticket'] as $ticket) {
            $response = $this->get('/api/v2/client/services/999999/console-area/content?ticket='.rawurlencode($ticket));
            $this->assertGreaterThanOrEqual(400, $response->status());
            $this->assertLessThan(500, $response->status());
            $response->assertSee('访问凭证已失效');
            if ($ticket !== '') {
                $response->assertDontSee($ticket);
            }
        }
    }
}
