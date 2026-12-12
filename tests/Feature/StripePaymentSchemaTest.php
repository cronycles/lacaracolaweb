<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StripePaymentSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_history_and_availability_tables_exist_on_a_fresh_database(): void
    {
        foreach ([
            'payment_offers',
            'payment_attempts',
            'payment_event_inbox',
            'payment_notification_outbox',
            'payment_refunds',
            'payment_disputes',
            'payment_conflicts',
            'property_availability_locks',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Expected {$table} to exist.");
        }

        $this->assertDatabaseHas('property_availability_locks', [
            'property_key' => 'primary',
        ]);
    }
}
