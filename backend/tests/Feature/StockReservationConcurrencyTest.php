<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class StockReservationConcurrencyTest extends TestCase
{
    public function test_two_processes_with_stale_prechecks_cannot_both_reserve_the_last_unit(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('此回归需要真实 MySQL 行锁');
        }
        $product = Product::query()->create(['name' => '并发库存合成夹具', 'product_type' => 'server', 'pricing' => ['monthly' => '1.00'], 'stock' => 1, 'status' => 1]);
        $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$id = (int) $argv[1];
$initial = App\Models\Product::findOrFail($id)->stock;
echo "READY\n";
fflush(STDOUT);
while (! is_file($argv[2])) {
    clearstatcache(true, $argv[2]);
    usleep(1000);
}
$started = microtime(true);
try {
    Illuminate\Support\Facades\DB::transaction(function () use ($id) {
        $product = App\Models\Product::query()->lockForUpdate()->findOrFail($id);
        usleep(150000);
        App\Support\StockReservation::reserve($product, 1);
    });
    $result = 'reserved';
} catch (App\Exceptions\BusinessException $exception) {
    $result = 'rejected';
}
echo json_encode(['initial' => (int) $initial, 'result' => $result, 'elapsed' => microtime(true) - $started])."\n";
PHP;
        $processes = [];
        $barrier = sys_get_temp_dir().'/stock-barrier-'.bin2hex(random_bytes(12));
        try {
            foreach ([1, 2] as $unused) {
                $process = new Process([PHP_BINARY, '-r', $script, (string) $product->id, $barrier], base_path(), ['APP_ENV' => 'testing', 'XDEBUG_MODE' => 'off']);
                $process->setTimeout(15);
                $process->start();
                $process->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'READY'));
                $processes[] = $process;
            }
            touch($barrier);
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), '库存子进程执行失败');
                $lines = explode("\n", trim($process->getOutput()));
                $results[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
            }
            $this->assertSame([1, 1], array_column($results, 'initial'));
            $outcomes = array_column($results, 'result');
            sort($outcomes);
            $this->assertSame(['rejected', 'reserved'], $outcomes);
            $this->assertGreaterThan(0.25, max(array_column($results, 'elapsed')));
            $this->assertSame(0, (int) $product->fresh()->stock);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            @unlink($barrier);
            $product->forceDelete();
        }
    }
}
