<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ExternalCalendarProvider;
use App\Providers\AppServiceProvider;
use App\Services\ExternalCalendarSyncService;
use App\Services\GoogleCalendarPushService;
use App\Services\GuestReporting\GuestReportingManager;
use App\Services\StagingEnvironmentGuard;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use LogicException;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Tests\TestCase;

class StagingSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_safe_staging_configuration_passes_the_environment_guard(): void
    {
        $this->configureStaging();

        $this->assertTrue($this->stagingConfigurationIsSafe());
    }

    public function test_environment_guard_rejects_production_database_and_live_stripe(): void
    {
        $this->configureStaging();
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'lacaraco_lacaracolaweb',
            'staging.database.name' => 'lacaraco_lacaracolaweb',
        ]);

        try {
            app(StagingEnvironmentGuard::class)->assertSafe();
            $this->fail('A production database must not pass the staging guard.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('DB_DATABASE', $exception->getMessage());
        } finally {
            config(['database.default' => 'sqlite']);
        }

        config([
            'database.connections.mysql.database' => 'lacaraco_bookingstage',
            'staging.database.name' => 'lacaraco_bookingstage',
            'services.stripe.mode' => 'live',
            'services.stripe.key' => 'pk_live_not-a-real-key',
            'services.stripe.secret' => 'sk_live_not-a-real-key',
        ]);

        config(['database.default' => 'mysql']);
        try {
            app(StagingEnvironmentGuard::class)->assertSafe();
            $this->fail('Live Stripe configuration must not pass the staging guard.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Stripe must use test API keys', $exception->getMessage());
        } finally {
            config(['database.default' => 'sqlite']);
        }

        config([
            'database.default' => 'mysql',
            'services.stripe.mode' => 'test',
            'services.stripe.key' => 'pk_test_example',
            'services.stripe.secret' => 'sk_test_example',
            'mail.mailers.smtp.host' => 'mail.lacaracolaandora.com',
            'staging.mail.host' => 'mail.lacaracolaandora.com',
        ]);
        try {
            app(StagingEnvironmentGuard::class)->assertSafe();
            $this->fail('Production SMTP must not pass the staging guard.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('production mail', $exception->getMessage());
        } finally {
            config(['database.default' => 'sqlite']);
        }

        config([
            'database.default' => 'mysql',
            'mail.mailers.smtp.host' => 'smtp.test-inbox.example',
            'staging.mail.host' => 'smtp.test-inbox.example',
            'mail.mailers.smtp.url' => '',
        ]);
        try {
            app(StagingEnvironmentGuard::class)->assertSafe();
            $this->fail('A blank MAIL_URL override must not pass the staging guard.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('MAIL_MAILER must use authenticated SMTP', $exception->getMessage());
        } finally {
            config(['database.default' => 'sqlite']);
        }
    }

    public function test_staging_requires_https_and_basic_auth_except_for_the_signed_webhook_path(): void
    {
        $this->configureStaging();

        $this->get('/it')->assertBadRequest();

        $secureUrl = 'https://stage.lacaracolaandora.com';
        $this->withServerVariables([
            'HTTPS' => 'on',
            'HTTP_HOST' => 'stage.lacaracolaandora.com',
        ]);

        $this->get($secureUrl.'/it')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Basic realm="La Caracola staging"');
        $this->get($secureUrl.'/api/stripe/webhook')->assertUnauthorized();

        $this->post($secureUrl.'/api/stripe/webhook')->assertStatus(400);

        $this->withBasicAuth('staging-user', str_repeat('p', 24))
            ->get($secureUrl.'/it')
            ->assertOk();
    }

    public function test_all_staging_mail_recipients_are_replaced_with_the_sink(): void
    {
        $this->configureStaging();
        $guard = app(StagingEnvironmentGuard::class);
        $defaultDatabase = config('database.default');
        config(['database.default' => 'mysql']);
        try {
            $guard->assertSafe();
            (new AppServiceProvider($this->app))->boot($guard);
        } finally {
            config(['database.default' => $defaultDatabase]);
        }

        $recipients = [];
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$recipients): bool {
            $recipients = [
                'to' => array_map(static fn (Address $address): string => $address->getAddress(), $event->message->getTo()),
                'cc' => array_map(static fn (Address $address): string => $address->getAddress(), $event->message->getCc()),
                'bcc' => array_map(static fn (Address $address): string => $address->getAddress(), $event->message->getBcc()),
            ];

            return false;
        });

        Mail::raw('Staging test message', function ($message): void {
            $message->to('guest@real.example')
                ->cc('owner@real.example')
                ->bcc('admin@real.example');
        });

        $this->assertSame(['inbox@staging.example.test'], $recipients['to']);
        $this->assertSame([], $recipients['cc']);
        $this->assertSame([], $recipients['bcc']);
    }

    public function test_external_calendar_and_telegram_sends_are_disabled_in_staging(): void
    {
        $this->configureStaging();
        Http::fake();

        $provider = ExternalCalendarProvider::factory()->create([
            'enabled' => true,
            'url' => 'https://calendar.example.test/feed.ics',
        ]);

        $result = app(ExternalCalendarSyncService::class)->syncProvider($provider);

        $this->assertSame('skipped', $result['status']);
        $this->assertSame(false, app(TelegramService::class)->sendMessage('123', 'test'));
        Http::assertNothingSent();
    }

    public function test_google_calendar_push_is_disabled_in_staging(): void
    {
        $this->configureStaging();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Google Calendar push is disabled in staging.');

        app(GoogleCalendarPushService::class)->sync();
    }

    public function test_guest_reporting_is_disabled_in_staging(): void
    {
        $this->configureStaging();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Guest reporting is disabled in staging.');

        app(GuestReportingManager::class)->checkConnection();
    }

    private function stagingConfigurationIsSafe(): bool
    {
        $defaultDatabase = config('database.default');
        config(['database.default' => 'mysql']);

        try {
            app(StagingEnvironmentGuard::class)->assertSafe();
        } finally {
            config(['database.default' => $defaultDatabase]);
        }

        return true;
    }

    private function configureStaging(): void
    {
        config([
            'app.env' => 'staging',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'app.url' => 'https://stage.lacaracolaandora.com',
            'staging.enabled' => true,
            'staging.auth.username' => 'staging-user',
            'staging.auth.password' => str_repeat('p', 24),
            'staging.database.host' => 'localhost',
            'staging.database.name' => 'lacaraco_bookingstage',
            'staging.database.username' => 'lacaraco_lacaraco_stageapp',
            'staging.mail.host' => 'smtp.test-inbox.example',
            'staging.mail.sink' => 'inbox@staging.example.test',
            'staging.integrations.external_calendars' => false,
            'staging.integrations.google_calendar' => false,
            'staging.integrations.telegram' => false,
            'staging.integrations.guest_reporting' => false,
            'staging.integrations.newsletter' => false,
            'database.connections.mysql.host' => 'localhost',
            'database.connections.mysql.database' => 'lacaraco_bookingstage',
            'database.connections.mysql.username' => 'lacaraco_lacaraco_stageapp',
            'database.connections.mysql.password' => 'staging-db-password',
            'database.connections.mysql.url' => null,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.test-inbox.example',
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.username' => 'staging-smtp-user',
            'mail.mailers.smtp.password' => 'staging-smtp-password',
            'filesystems.default' => 'local',
            'filesystems.disks.public.driver' => 'local',
            'queue.default' => 'database',
            'queue.connections.database.connection' => null,
            'cache.default' => 'database',
            'cache.stores.database.connection' => null,
            'session.driver' => 'database',
            'session.connection' => null,
            'session.domain' => null,
            'session.secure' => true,
            'services.stripe.mode' => 'test',
            'services.stripe.key' => 'pk_test_example',
            'services.stripe.secret' => 'sk_test_example',
            'services.stripe.webhook_secret' => 'whsec_example',
            'services.telegram.token' => '',
            'apartment.google_calendar_push.enabled' => false,
            'apartment.calendar.export_token' => '',
            'guest-reporting.drivers.polizia_stato.utente' => null,
            'guest-reporting.drivers.polizia_stato.password' => null,
            'guest-reporting.drivers.polizia_stato.ws_key' => null,
            'guest-reporting.drivers.polizia_stato.id_appartamento' => null,
        ]);
    }
}
