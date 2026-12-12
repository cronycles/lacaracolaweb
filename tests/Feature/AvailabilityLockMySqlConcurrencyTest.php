<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AvailabilityBlock;
use App\Models\PaymentAttempt;
use App\Models\PaymentOffer;
use App\Models\PricingRule;
use App\Models\Setting;
use App\Services\AvailabilityLockService;
use App\Services\AvailabilityService;
use App\Services\Payments\PaymentOfferService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;
use Throwable;

class AvailabilityLockMySqlConcurrencyTest extends TestCase
{
    private const TEST_DATABASE = 'lacaracola_stripe_payments_test';

    protected function setUp(): void
    {
        if (
            getenv('AVAILABILITY_MYSQL_TEST') !== '1'
            || getenv('DB_CONNECTION') !== 'mysql'
            || getenv('DB_HOST') !== '127.0.0.1'
            || getenv('DB_PORT') !== '3307'
            || getenv('DB_DATABASE') !== self::TEST_DATABASE
            || getenv('DB_URL') !== ''
            || getenv('DB_SOCKET') !== ''
        ) {
            $this->markTestSkipped('Requires the dedicated local MySQL availability test database.');
        }

        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires the pcntl extension to start concurrent database workers.');
        }

        parent::setUp();

        $connection = config('database.connections.mysql');

        if (
            config('database.default') !== 'mysql'
            || $connection['host'] !== '127.0.0.1'
            || (string) $connection['port'] !== '3307'
            || $connection['database'] !== self::TEST_DATABASE
            || filled($connection['url'])
            || filled($connection['unix_socket'])
        ) {
            $this->markTestSkipped('Refusing to migrate unless MySQL resolves to the dedicated local test database.');
        }

        $this->artisan('migrate:fresh');
    }

    public function test_overlapping_availability_transactions_are_serialized(): void
    {
        try {
            DB::purge();

            [$firstPid, $firstSocket] = $this->startAvailabilityAttempt(announceLock: true);
            stream_set_timeout($firstSocket, 10);
            $signal = fgets($firstSocket);

            if (trim((string) $signal) !== 'locked') {
                pcntl_waitpid($firstPid, $status);
                $result = trim((string) stream_get_contents($firstSocket));
                fclose($firstSocket);
                $this->fail('The first MySQL worker did not acquire the availability lock: '.$result);
            }

            [$secondPid, $secondSocket] = $this->startAvailabilityAttempt(announceLock: false);

            pcntl_waitpid($firstPid, $firstStatus);
            pcntl_waitpid($secondPid, $secondStatus);

            $firstResult = trim((string) stream_get_contents($firstSocket));
            $secondResult = trim((string) stream_get_contents($secondSocket));
            fclose($firstSocket);
            fclose($secondSocket);

            $this->assertSame(0, pcntl_wexitstatus($firstStatus), $firstResult);
            $this->assertSame(0, pcntl_wexitstatus($secondStatus), $secondResult);
            $this->assertSame('created', $firstResult);
            $this->assertSame('unavailable', $secondResult);
            $this->assertDatabaseCount('availability_blocks', 1);
        } finally {
            DB::table('availability_blocks')
                ->whereDate('start_date', '2030-12-10')
                ->delete();
        }
    }

    public function test_concurrent_direct_offer_submissions_create_only_one_hold(): void
    {
        config(['apartment.booking.hide_price_from' => null]);
        Setting::set('stripe_enabled', '1');
        PricingRule::create([
            'start_month' => 6,
            'start_day' => 10,
            'end_month' => 6,
            'end_day' => 12,
            'price_per_night' => 10000,
        ]);

        $input = [
            'checkin' => '2032-06-10',
            'checkout' => '2032-06-13',
            'adults' => 2,
            'children' => 0,
            'first_name' => 'Mario',
            'last_name' => 'Rossi',
            'email' => 'mario@example.test',
            'phone' => '333 1234567',
            'phone_prefix' => '+39',
            'accepted_terms' => '1',
        ];
        DB::purge();

        $workers = [
            $this->startDirectOfferWorker($input),
            $this->startDirectOfferWorker($input),
        ];

        foreach ($workers as [, $socket]) {
            fwrite($socket, "start\n");
            fflush($socket);
        }

        $results = [];

        foreach ($workers as [$pid, $socket]) {
            pcntl_waitpid($pid, $status);
            $results[] = [
                'exit_code' => pcntl_wexitstatus($status),
                'result' => trim((string) stream_get_contents($socket)),
            ];
            fclose($socket);
        }

        $this->assertSame([0, 0], array_column($results, 'exit_code'));
        $this->assertEqualsCanonicalizing(['created', 'unavailable'], array_column($results, 'result'));
        $this->assertDatabaseCount('payment_offers', 1);
        $this->assertDatabaseCount('availability_blocks', 1);

        DB::table('availability_blocks')->delete();
        DB::table('payment_offers')->delete();
        Setting::where('key', 'stripe_enabled')->delete();
        PricingRule::query()->delete();
    }

    public function test_concurrent_checkout_creation_claims_have_only_one_winner(): void
    {
        $offer = PaymentOffer::create([
            'flow' => PaymentOffer::FLOW_DIRECT,
            'state' => PaymentOffer::STATE_OPEN,
            'public_token_hash' => hash('sha256', Str::random(64)),
            'idempotency_key' => (string) Str::uuid(),
            'checkin' => '2032-06-10',
            'checkout' => '2032-06-13',
            'amount_cents' => 10000,
            'currency' => 'EUR',
            'policy_snapshot' => [],
            'hold_expires_at' => now()->addMinutes(30),
        ]);
        $attempt = PaymentAttempt::create([
            'payment_offer_id' => $offer->id,
            'provider' => 'stripe',
            'state' => PaymentAttempt::STATE_CREATED,
            'provider_idempotency_key' => (string) Str::uuid(),
            'livemode' => false,
            'amount_cents' => 10000,
            'currency' => 'EUR',
        ]);
        DB::purge();

        $workers = [$this->startClaimWorker($attempt->id), $this->startClaimWorker($attempt->id)];
        foreach ($workers as [, $socket]) {
            fwrite($socket, "start\n");
            fflush($socket);
        }

        $results = [];
        foreach ($workers as [$pid, $socket]) {
            pcntl_waitpid($pid, $status);
            $results[] = trim((string) stream_get_contents($socket));
            fclose($socket);
            $this->assertSame(0, pcntl_wexitstatus($status), end($results));
        }

        $this->assertEqualsCanonicalizing(['claimed', 'waiting'], $results);
    }

    /** @return array{0: int, 1: resource} */
    private function startClaimWorker(int $attemptId): array
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($sockets === false) {
            $this->fail('Unable to create checkout worker communication sockets.');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($sockets[0]);
            fclose($sockets[1]);
            $this->fail('Unable to fork a checkout worker.');
        }
        if ($pid === 0) {
            fclose($sockets[0]);
            DB::purge();
            try {
                if (trim((string) fgets($sockets[1])) !== 'start') {
                    throw new LogicException('The checkout worker did not receive its start signal.');
                }
                $claimed = app(PaymentOfferService::class)->claimCheckoutCreation($attemptId);
                fwrite($sockets[1], $claimed ? "claimed\n" : "waiting\n");
                fclose($sockets[1]);
                exit(0);
            } catch (Throwable $exception) {
                fwrite($sockets[1], 'error: '.$exception->getMessage()."\n");
                fclose($sockets[1]);
                exit(1);
            }
        }
        fclose($sockets[1]);

        return [$pid, $sockets[0]];
    }

    /**
     * @return array{0: int, 1: resource}
     */
    private function startAvailabilityAttempt(bool $announceLock): array
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

        if ($sockets === false) {
            $this->fail('Unable to create worker communication sockets.');
        }

        $pid = pcntl_fork();

        if ($pid === -1) {
            fclose($sockets[0]);
            fclose($sockets[1]);
            $this->fail('Unable to fork a MySQL availability worker.');
        }

        if ($pid === 0) {
            fclose($sockets[0]);
            DB::purge();

            try {
                $result = app(AvailabilityLockService::class)->synchronize(function () use ($announceLock, $sockets): string {
                    $available = app(AvailabilityService::class)->isAvailable('2030-12-10', '2030-12-13');

                    if ($announceLock) {
                        fwrite($sockets[1], "locked\n");
                        fflush($sockets[1]);
                        usleep(800_000);
                    }

                    if ($available) {
                        AvailabilityBlock::create([
                            'start_date' => '2030-12-10',
                            'end_date' => '2030-12-13',
                            'reason' => 'pending_payment',
                        ]);
                    }

                    return $available ? 'created' : 'unavailable';
                });

                fwrite($sockets[1], $result."\n");
                fclose($sockets[1]);
                exit(0);
            } catch (Throwable $exception) {
                fwrite($sockets[1], 'error: '.$exception->getMessage()."\n");
                fclose($sockets[1]);
                exit(1);
            }
        }

        fclose($sockets[1]);

        return [$pid, $sockets[0]];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: int, 1: resource}
     */
    private function startDirectOfferWorker(array $input): array
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

        if ($sockets === false) {
            $this->fail('Unable to create offer worker communication sockets.');
        }

        $pid = pcntl_fork();

        if ($pid === -1) {
            fclose($sockets[0]);
            fclose($sockets[1]);
            $this->fail('Unable to fork a direct-offer worker.');
        }

        if ($pid === 0) {
            fclose($sockets[0]);
            DB::purge();

            try {
                if (trim((string) fgets($sockets[1])) !== 'start') {
                    throw new LogicException('The direct-offer worker did not receive its start signal.');
                }

                app(PaymentOfferService::class)->createDirectOffer($input, '203.0.113.12', 'Concurrency test');
                fwrite($sockets[1], "created\n");
                fclose($sockets[1]);
                exit(0);
            } catch (ValidationException) {
                fwrite($sockets[1], "unavailable\n");
                fclose($sockets[1]);
                exit(0);
            } catch (Throwable $exception) {
                fwrite($sockets[1], 'error: '.$exception->getMessage()."\n");
                fclose($sockets[1]);
                exit(1);
            }
        }

        fclose($sockets[1]);

        return [$pid, $sockets[0]];
    }
}
