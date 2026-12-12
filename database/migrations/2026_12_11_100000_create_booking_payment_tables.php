<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_offers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('booking_request_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('availability_block_id')->nullable()->constrained()->nullOnDelete();
            $table->string('flow', 32);
            $table->string('state', 32)->default('draft');
            $table->char('public_token_hash', 64)->unique();
            $table->string('idempotency_key', 100)->unique();
            $table->date('checkin');
            $table->date('checkout');
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3)->default('EUR');
            $table->string('locale', 5)->nullable();
            $table->json('guest_snapshot')->nullable();
            $table->json('price_snapshot')->nullable();
            $table->json('policy_snapshot');
            $table->json('terms_snapshot')->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->string('consent_ip_address', 45)->nullable();
            $table->string('consent_user_agent', 500)->nullable();
            $table->timestamp('indicative_deadline_at')->nullable();
            $table->timestamp('hold_expires_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['state', 'hold_expires_at']);
            $table->index(['booking_id', 'state']);
            $table->index(['booking_request_id', 'state']);
            $table->index(['checkin', 'checkout']);
        });

        Schema::create('payment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_offer_id')->constrained()->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('state', 32)->default('created');
            $table->string('provider_account_id')->nullable();
            $table->string('provider_checkout_session_id')->nullable();
            $table->string('provider_payment_id')->nullable();
            $table->string('provider_idempotency_key', 100)->unique();
            $table->boolean('livemode')->default(false);
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3)->default('EUR');
            $table->timestamp('checkout_expires_at')->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->unsignedInteger('fee_cents')->nullable();
            $table->unsignedInteger('net_cents')->nullable();
            $table->string('failure_code', 100)->nullable();
            $table->text('failure_message')->nullable();
            $table->json('provider_snapshot')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_checkout_session_id']);
            $table->unique(['provider', 'provider_payment_id']);
            $table->index(['state', 'updated_at']);
            $table->index(['provider', 'livemode', 'state']);
        });

        Schema::create('payment_event_inbox', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_attempt_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 32);
            $table->string('provider_event_id');
            $table->string('event_type', 100);
            $table->string('provider_account_id')->nullable();
            $table->boolean('livemode')->default(false);
            $table->string('state', 32)->default('received');
            $table->json('normalized_payload');
            $table->timestamp('provider_created_at')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->unsignedSmallInteger('processing_attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_event_id']);
            $table->index(['state', 'received_at']);
            $table->index(['payment_attempt_id', 'state']);
        });

        Schema::create('payment_notification_outbox', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_offer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_attempt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notification_type', 64);
            $table->string('channel', 16);
            $table->string('recipient')->nullable();
            $table->string('idempotency_key', 150)->unique();
            $table->string('state', 24)->default('pending');
            $table->json('payload');
            $table->unsignedSmallInteger('delivery_attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['state', 'available_at']);
            $table->index(['payment_offer_id', 'notification_type'], 'payment_outbox_offer_type_idx');
            $table->index(['payment_attempt_id', 'notification_type'], 'payment_outbox_attempt_type_idx');
        });

        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_attempt_id')->constrained()->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('provider_refund_id');
            $table->string('state', 32);
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3)->default('EUR');
            $table->string('reason', 100)->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->json('provider_snapshot')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_refund_id']);
            $table->index(['payment_attempt_id', 'state']);
        });

        Schema::create('payment_disputes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_attempt_id')->constrained()->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('provider_dispute_id');
            $table->string('state', 32);
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3)->default('EUR');
            $table->string('reason', 100)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->json('provider_snapshot')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_dispute_id']);
            $table->index(['payment_attempt_id', 'state']);
        });

        Schema::create('payment_conflicts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_offer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_attempt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('external_calendar_provider_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('external_calendar_event_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('conflict_key', 64)->unique();
            $table->string('state', 24)->default('open');
            $table->string('external_event_uid')->nullable();
            $table->date('external_start_date');
            $table->date('external_end_date');
            $table->text('resolution_note')->nullable();
            $table->timestamp('detected_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['state', 'detected_at']);
            $table->index(['payment_offer_id', 'state']);
            $table->index(['booking_id', 'state']);
        });

        Schema::create('property_availability_locks', function (Blueprint $table): void {
            $table->string('property_key', 32)->primary();
            $table->timestamps();
        });

        DB::table('property_availability_locks')->insert([
            'property_key' => 'primary',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_conflicts');
        Schema::dropIfExists('payment_disputes');
        Schema::dropIfExists('payment_refunds');
        Schema::dropIfExists('payment_notification_outbox');
        Schema::dropIfExists('payment_event_inbox');
        Schema::dropIfExists('payment_attempts');
        Schema::dropIfExists('payment_offers');
        Schema::dropIfExists('property_availability_locks');
    }
};
