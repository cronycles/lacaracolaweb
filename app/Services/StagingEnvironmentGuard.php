<?php

declare(strict_types=1);

namespace App\Services;

use LogicException;

class StagingEnvironmentGuard
{
    private const PRODUCTION_DATABASE = 'lacaraco_lacaracolaweb';

    private const PRODUCTION_DATABASE_USER = 'lacaraco_cronycles';

    private const PRODUCTION_MAIL_HOST = 'mail.lacaracolaandora.com';

    public function assertSafe(): void
    {
        $errors = [];

        if (config('app.env') !== 'staging' || config('staging.enabled') !== true) {
            $errors[] = 'APP_ENV must be staging';
        }

        if (config('app.debug') !== false) {
            $errors[] = 'APP_DEBUG must be false';
        }

        if (! is_string(config('app.key')) || trim(config('app.key')) === '') {
            $errors[] = 'APP_KEY must be configured';
        }

        if (rtrim((string) config('app.url'), '/') !== 'https://stage.lacaracolaandora.com') {
            $errors[] = 'APP_URL must be https://stage.lacaracolaandora.com';
        }

        $username = config('staging.auth.username');
        $password = config('staging.auth.password');
        if (! is_string($username) || trim($username) === ''
            || ! is_string($password) || strlen($password) < 20) {
            $errors[] = 'STAGING_ACCESS_USERNAME and a 20-character STAGING_ACCESS_PASSWORD are required';
        }

        $database = (array) config('database.connections.mysql', []);
        $databaseHost = $database['host'] ?? null;
        $databaseName = $database['database'] ?? null;
        $databaseUser = $database['username'] ?? null;
        $allowedHost = config('staging.database.host');
        $allowedName = config('staging.database.name');
        $allowedUser = config('staging.database.username');

        if (config('database.default') !== 'mysql'
            || ($database['driver'] ?? null) !== 'mysql'
            || ! is_string($allowedHost) || $allowedHost === ''
            || $databaseHost !== $allowedHost) {
            $errors[] = 'DB_CONNECTION and STAGING_ALLOWED_DB_HOST must identify the staging database';
        }

        if (! is_string($allowedName) || $allowedName === ''
            || $databaseName !== $allowedName
            || $databaseName === self::PRODUCTION_DATABASE) {
            $errors[] = 'DB_DATABASE must match a non-production STAGING_ALLOWED_DB_NAME';
        }

        if (! is_string($allowedUser) || $allowedUser === ''
            || $databaseUser !== $allowedUser
            || $databaseUser === self::PRODUCTION_DATABASE_USER) {
            $errors[] = 'DB_USERNAME must match a non-production STAGING_ALLOWED_DB_USERNAME';
        }

        if (($database['url'] ?? null) !== null || ! is_string($database['password'] ?? null)
            || trim($database['password']) === '') {
            $errors[] = 'DB_URL must be empty and the staging DB password must be configured';
        }

        $smtp = (array) config('mail.mailers.smtp', []);
        $mailHost = $smtp['host'] ?? null;
        $allowedMailHost = config('staging.mail.host');
        $mailSink = config('staging.mail.sink');
        if (config('mail.default') !== 'smtp'
            || ($smtp['transport'] ?? null) !== 'smtp'
            || ! is_string($allowedMailHost) || $allowedMailHost === ''
            || $mailHost !== $allowedMailHost
            || strtolower((string) $mailHost) === self::PRODUCTION_MAIL_HOST
            || ($smtp['url'] ?? null) !== null
            || ! is_string($smtp['username'] ?? null) || trim($smtp['username']) === ''
            || ! is_string($smtp['password'] ?? null) || trim($smtp['password']) === '') {
            $errors[] = 'MAIL_MAILER must use authenticated SMTP at STAGING_MAIL_HOST, not production mail';
        }

        if (! is_string($mailSink) || filter_var($mailSink, FILTER_VALIDATE_EMAIL) === false
            || strcasecmp($mailSink, (string) config('apartment.email')) === 0) {
            $errors[] = 'STAGING_MAIL_SINK must be a valid inbox different from the property contact email';
        }

        if (config('filesystems.default') !== 'local'
            || config('filesystems.disks.public.driver') !== 'local') {
            $errors[] = 'Default and public filesystem disks must be local';
        }

        if (! in_array(config('queue.default'), ['database', 'sync'], true)
            || (config('queue.default') === 'database'
                && ! in_array(config('queue.connections.database.connection'), [null, '', 'mysql'], true))) {
            $errors[] = 'QUEUE_CONNECTION must use the staging database or sync driver';
        }

        if (! in_array(config('cache.default'), ['database', 'file'], true)
            || (config('cache.default') === 'database'
                && ! in_array(config('cache.stores.database.connection'), [null, '', 'mysql'], true))) {
            $errors[] = 'CACHE_STORE must use the staging database or local files';
        }

        if (! in_array(config('session.driver'), ['database', 'file'], true)
            || (config('session.driver') === 'database'
                && ! in_array(config('session.connection'), [null, '', 'mysql'], true))
            || config('session.secure') !== true
            || ! in_array(config('session.domain'), [null, '', 'stage.lacaracolaandora.com'], true)) {
            $errors[] = 'Sessions must use staging storage, secure cookies, and a staging-only cookie domain';
        }

        if (config('services.stripe.mode') !== 'test'
            || ! is_string(config('services.stripe.key'))
            || ! str_starts_with(config('services.stripe.key'), 'pk_test_')
            || ! is_string(config('services.stripe.secret'))
            || ! str_starts_with(config('services.stripe.secret'), 'sk_test_')
            || ! is_string(config('services.stripe.webhook_secret'))
            || ! str_starts_with(config('services.stripe.webhook_secret'), 'whsec_')) {
            $errors[] = 'Stripe must use test API keys and a configured test webhook secret';
        }

        foreach (['external_calendars', 'google_calendar', 'telegram', 'guest_reporting', 'newsletter'] as $integration) {
            if (config("staging.integrations.{$integration}") !== false) {
                $errors[] = "{$integration} must remain disabled in staging";
            }
        }

        if (config('apartment.google_calendar_push.enabled') !== false
            || trim((string) config('services.telegram.token', '')) !== ''
            || trim((string) config('apartment.calendar.export_token', '')) !== '') {
            $errors[] = 'Google Calendar, Telegram, and calendar export credentials must be disabled';
        }

        foreach (['utente', 'password', 'ws_key', 'id_appartamento'] as $credential) {
            $value = config("guest-reporting.drivers.polizia_stato.{$credential}");
            if ($value !== null && $value !== '') {
                $errors[] = 'Alloggiati Web credentials must be empty';
                break;
            }
        }

        if ($errors !== []) {
            throw new LogicException('Unsafe staging configuration: '.implode('; ', array_unique($errors)).'.');
        }
    }
}
