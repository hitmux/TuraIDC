<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\EmailCanonicalizer;
use PHPUnit\Framework\TestCase;

final class EmailCanonicalizerTest extends TestCase
{
    public function test_normalizes_gmail_dots_plus_quotes_and_googlemail_variants(): void
    {
        $expected = 'testuser@gmail.com';
        $variants = [
            'testuser@gmail.com',
            'TESTUSER@GMAIL.COM',
            ' t.e.s.t.u.s.e.r@gmail.com ',
            'test.user+promo@gmail.com',
            'testuser@googlemail.com',
            'Test.User+abc@GOOGLEMAIL.COM.',
            '"test.user+xyz"@gmail.com',
        ];

        foreach ($variants as $variant) {
            self::assertSame($expected, EmailCanonicalizer::canonical($variant), "变体未能归一化：{$variant}");
        }
    }

    public function test_non_gmail_preserves_dots_but_strips_plus_alias(): void
    {
        self::assertSame('alice.bob@qq.com', EmailCanonicalizer::canonical('Alice.Bob+tag@QQ.COM'));
        self::assertSame('alice.bob@163.com', EmailCanonicalizer::canonical('alice.bob@163.com.'));
    }

    public function test_domain_hierarchy_returns_domain_and_parent_domains(): void
    {
        self::assertSame(
            ['a.b.tempmail.test', 'b.tempmail.test', 'tempmail.test'],
            EmailCanonicalizer::domainHierarchy('A.B.TempMail.Test.')
        );
    }

    public function test_rejects_malformed_emails_and_domains(): void
    {
        self::assertNull(EmailCanonicalizer::canonical(''));
        self::assertNull(EmailCanonicalizer::canonical('not-an-email'));
        self::assertNull(EmailCanonicalizer::canonical('@gmail.com'));
        self::assertNull(EmailCanonicalizer::canonical('user@'));
        self::assertNull(EmailCanonicalizer::normalizeDomain('localhost'));
        self::assertNull(EmailCanonicalizer::normalizeDomain('bad domain.com'));
    }
}
