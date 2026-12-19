<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AuditDataIntegrityMigrationTest extends TestCase
{
    private const CREDENTIALS_MIGRATION = '2026_11_17_000001_protect_agent_api_credentials';

    private const DATA_INTEGRITY_MIGRATION = '2026_12_19_000003_enforce_audit_data_integrity';

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.sqlite' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('sqlite');
    }

    /** @return array<string, array{string}> */
    public static function unusableKeys(): array
    {
        return [
            'empty' => [''],
            'wrong length' => ['invalid-key'],
        ];
    }

    #[DataProvider('unusableKeys')]
    public function test_agent_credential_migration_checks_app_key_before_creating_table(string $key): void
    {
        $this->setMigrationKeys($key);

        $this->assertMigrationBlocked(self::CREDENTIALS_MIGRATION, '请配置有效的现有 APP_KEY');

        $this->assertFalse(Schema::hasTable('agent_applications'));
    }

    public function test_agent_credential_migration_can_retry_with_previous_key(): void
    {
        $oldKey = Encrypter::generateKey('aes-256-cbc');
        $newKey = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
        $previousCiphertext = (new Encrypter($oldKey, 'aes-256-cbc'))->encryptString('previous-value');

        Schema::create('agent_applications', static function (Blueprint $table): void {
            $table->id();
            $table->text('api_key')->nullable();
            $table->text('api_key_ciphertext')->nullable();
        });
        DB::table('agent_applications')->insert([
            ['id' => 1, 'api_key' => null, 'api_key_ciphertext' => $previousCiphertext],
            ['id' => 2, 'api_key' => 'unmigrated-value', 'api_key_ciphertext' => null],
        ]);

        $this->setMigrationKeys($newKey);
        $this->assertMigrationBlocked(self::CREDENTIALS_MIGRATION, '现有凭据无法解密');
        $this->assertFalse(Schema::hasColumn('agent_applications', 'api_key_hash'));
        $this->assertSame('unmigrated-value', DB::table('agent_applications')->where('id', 2)->value('api_key'));

        $this->setMigrationKeys($newKey, ['base64:'.base64_encode($oldKey)]);
        $this->assertSame(0, $this->migrate(self::CREDENTIALS_MIGRATION));
        $this->assertNull(DB::table('agent_applications')->where('id', 2)->value('api_key'));
        $this->assertSame($previousCiphertext, DB::table('agent_applications')->where('id', 1)->value('api_key_ciphertext'));
        $this->assertSame('unmigrated-value', Crypt::decryptString(
            DB::table('agent_applications')->where('id', 2)->value('api_key_ciphertext')
        ));
    }

    public function test_duplicate_referral_invoices_block_upgrade_before_ddl(): void
    {
        $this->createDataIntegrityTables();
        DB::table('referral_rewards')->insert([
            ['invoice_id' => 7],
            ['invoice_id' => 7],
            ['invoice_id' => null],
            ['invoice_id' => null],
        ]);

        $this->assertMigrationBlocked(self::DATA_INTEGRITY_MIGRATION, '有 1 个账单关联多条返利');

        $this->assertSame(4, DB::table('referral_rewards')->count());
        $this->assertFalse(Schema::hasIndex('referral_rewards', ['invoice_id'], 'unique'));
        $this->assertFalse(Schema::hasIndex('api_key_usage_logs', ['channel', 'created_at']));
        $this->assertSame([], Schema::getForeignKeys('users'));
    }

    public function test_orphaned_customer_group_blocks_upgrade_before_ddl(): void
    {
        $this->createDataIntegrityTables();
        DB::table('users')->insert(['customer_group_id' => 99]);

        $this->assertMigrationBlocked(self::DATA_INTEGRITY_MIGRATION, '有 1 个用户引用不存在的客户组');

        $this->assertSame(99, DB::table('users')->value('customer_group_id'));
        $this->assertFalse(Schema::hasIndex('referral_rewards', ['invoice_id'], 'unique'));
        $this->assertFalse(Schema::hasIndex('api_key_usage_logs', ['channel', 'created_at']));
    }

    public function test_upgrade_adds_missing_constraints_and_is_idempotent(): void
    {
        $this->createDataIntegrityTables();
        DB::table('referral_rewards')->insert([['invoice_id' => null], ['invoice_id' => null], ['invoice_id' => 7]]);
        DB::table('customer_groups')->insert(['id' => 1]);
        DB::table('users')->insert(['id' => 1, 'customer_group_id' => 1]);

        $this->assertSame(0, $this->migrate(self::DATA_INTEGRITY_MIGRATION));
        $migration = require database_path('migrations/'.self::DATA_INTEGRITY_MIGRATION.'.php');
        $migration->up();

        $this->assertTrue(Schema::hasIndex('referral_rewards', 'referral_rewards_invoice_id_idx'));
        $this->assertTrue(Schema::hasIndex('referral_rewards', ['invoice_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('api_key_usage_logs', ['channel', 'created_at']));
        $this->assertTrue(Schema::hasIndex('users', ['customer_group_id']));

        DB::table('customer_groups')->where('id', 1)->delete();
        $this->assertDatabaseHas('users', ['id' => 1, 'customer_group_id' => null]);

        $this->expectException(QueryException::class);
        DB::table('referral_rewards')->insert(['invoice_id' => 7]);
    }

    /** @param list<string> $previous */
    private function setMigrationKeys(string $key, array $previous = []): void
    {
        config(['app.key' => $key, 'app.previous_keys' => $previous]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    private function migrate(string $migration): int
    {
        return Artisan::call('migrate', ['--path' => 'database/migrations/'.$migration.'.php', '--force' => true]);
    }

    private function assertMigrationBlocked(string $migration, string $message): void
    {
        try {
            $this->migrate($migration);
            $this->fail('迁移应当中止');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }

        $this->assertDatabaseMissing('migrations', ['migration' => $migration]);
    }

    private function createDataIntegrityTables(): void
    {
        Schema::create('referral_rewards', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_id')->nullable();
            $table->index('invoice_id', 'referral_rewards_invoice_id_idx');
        });
        Schema::create('api_key_usage_logs', static function (Blueprint $table): void {
            $table->id();
            $table->string('channel');
            $table->foreignId('user_id');
            $table->timestamps();
            $table->index(['channel', 'user_id', 'created_at'], 'api_key_usage_logs_channel_user_created_at_idx');
        });
        Schema::create('customer_groups', static function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_group_id')->nullable();
        });
    }
}
