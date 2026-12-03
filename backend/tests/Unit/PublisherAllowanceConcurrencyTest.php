<?php

namespace Tests\Unit;

use App\Models\AdDelivery;
use App\Models\PublisherAccount;
use App\Models\PublisherTrustTier;
use App\Models\Server;
use App\Services\PublisherAllowanceService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use Throwable;

class PublisherAllowanceConcurrencyTest extends TestCase
{
    public function test_concurrent_servers_cannot_reserve_the_same_remaining_allowance(): void
    {
        if (getenv('PUBLISHER_PGSQL_TEST') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Opt in with PUBLISHER_PGSQL_TEST=1; requires local PostgreSQL and pcntl.');
        }
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $schema = 'publisher_allowance_test_'.bin2hex(random_bytes(6));
        config(['database.default' => 'pgsql', 'database.connections.pgsql.search_path' => $schema, 'database.connections.pgsql.database' => getenv('PUBLISHER_PGSQL_DATABASE') ?: 'voxelads']);
        DB::purge('pgsql');
        DB::statement('CREATE SCHEMA '.$schema);
        try {
            $this->assertSame($schema, DB::selectOne('select current_schema() as name')->name);
            Artisan::call('migrate', ['--force' => true]);
            PublisherTrustTier::where('is_default', true)->update(['hourly_impressions' => 5, 'daily_impressions' => 5]);
            $p = PublisherAccount::factory()->create();
            $deliveries = [];
            foreach (range(1, 2) as $i) {
                $server = Server::factory()->create(['publisher_account_id' => $p->id]);
                $deliveries[] = AdDelivery::factory()->create(['server_id' => $server->id, 'requested_player_count' => 4, 'requested_at' => now()])->id;
            }
            DB::disconnect('pgsql');
            $children = [];
            $signals = [];
            foreach ($deliveries as $id) {
                $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($sockets[0]);
                    fread($sockets[1], 1);
                    try {
                        DB::purge('pgsql');
                        $result = DB::transaction(function () use ($id, $p) {
                            $publisher = PublisherAccount::lockForUpdate()->findOrFail($p->id);
                            usleep(150000);

                            return app(PublisherAllowanceService::class)->reserve($publisher, AdDelivery::findOrFail($id));
                        }, 3);
                        DB::disconnect('pgsql');
                        exit($result ? 0 : 2);
                    } catch (Throwable $e) {
                        fwrite(STDERR, $e->getMessage());
                        exit(1);
                    }
                }
                $this->assertGreaterThan(0, $pid);
                fclose($sockets[1]);
                $children[] = $pid;
                $signals[] = $sockets[0];
            }
            foreach ($signals as $signal) {
                fwrite($signal, 'x');
                fclose($signal);
            }
            $codes = [];
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $codes[] = pcntl_wexitstatus($status);
            }
            sort($codes);
            $this->assertSame([0, 2], $codes);
            DB::purge('pgsql');
            $this->assertSame(1, DB::table('publisher_delivery_reservations')->count());
            $this->assertSame(8000, (int) PublisherAccount::findOrFail($p->id)->outstanding_charge_micros);
            $this->assertSame(4, (int) DB::table('publisher_usage_windows')->where('kind', 'hour')->value('reserved_impressions'));
        } finally {
            DB::purge('pgsql');
            DB::statement('DROP SCHEMA '.$schema.' CASCADE');
            DB::disconnect('pgsql');
            $app->flush();
            restore_error_handler();
            restore_exception_handler();
        }
    }
}
