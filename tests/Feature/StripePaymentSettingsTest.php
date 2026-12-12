<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Payments\PaymentPolicySettings;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StripePaymentSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            RoleSeeder::class,
        ]);

        $role = Role::where('name', 'super_admin')->firstOrFail();
        $this->superAdmin = User::factory()->create(['role_id' => $role->id]);
    }

    public function test_payment_policy_defaults_to_disabled_and_snapshots_current_values(): void
    {
        $policy = app(PaymentPolicySettings::class);
        $snapshot = $policy->snapshot();

        $this->assertFalse($policy->current()['enabled']);
        $this->assertSame([
            'approved_payment_period_hours' => 48,
            'direct_hold_minutes' => 30,
            'processing_alert_minutes' => 60,
            'free_cancellation_days' => 14,
        ], $snapshot);

        $policy->update(false, 12, 45, 30, 7);

        $this->assertSame(48, $snapshot['approved_payment_period_hours']);
        $this->assertSame(12, $policy->snapshot()['approved_payment_period_hours']);
    }

    public function test_authorized_admin_can_save_bounded_payment_policy(): void
    {
        $this->actingAs($this->superAdmin)
            ->put('/admin/impostazioni/pagamenti', [
                'stripe_enabled' => '0',
                'stripe_approved_payment_period_hours' => 72,
                'stripe_direct_hold_minutes' => 60,
                'stripe_processing_alert_minutes' => 90,
                'stripe_free_cancellation_days' => 21,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('settings', [
            'key' => 'stripe_approved_payment_period_hours',
            'value' => '72',
        ]);
        $this->assertDatabaseHas('settings', [
            'key' => 'stripe_direct_hold_minutes',
            'value' => '60',
        ]);
        $this->assertDatabaseHas('settings', [
            'key' => 'stripe_enabled',
            'value' => '0',
        ]);
    }

    public function test_invalid_hold_duration_is_rejected_without_saving_policy(): void
    {
        $this->actingAs($this->superAdmin)
            ->from('/admin/impostazioni')
            ->put('/admin/impostazioni/pagamenti', [
                'stripe_enabled' => '0',
                'stripe_approved_payment_period_hours' => 48,
                'stripe_direct_hold_minutes' => 29,
                'stripe_processing_alert_minutes' => 60,
                'stripe_free_cancellation_days' => 14,
            ])
            ->assertRedirect('/admin/impostazioni')
            ->assertSessionHasErrors('stripe_direct_hold_minutes');

        $this->assertDatabaseMissing('settings', [
            'key' => 'stripe_direct_hold_minutes',
        ]);
    }

    public function test_activation_is_rejected_without_ready_environment_configuration(): void
    {
        config([
            'app.url' => 'http://localhost',
            'services.stripe.mode' => 'test',
            'services.stripe.key' => '',
            'services.stripe.secret' => '',
            'services.stripe.webhook_secret' => '',
        ]);

        $this->actingAs($this->superAdmin)
            ->from('/admin/impostazioni')
            ->put('/admin/impostazioni/pagamenti', [
                'stripe_enabled' => '1',
                'stripe_approved_payment_period_hours' => 48,
                'stripe_direct_hold_minutes' => 30,
                'stripe_processing_alert_minutes' => 60,
                'stripe_free_cancellation_days' => 14,
            ])
            ->assertRedirect('/admin/impostazioni')
            ->assertSessionHasErrors('stripe_enabled');

        $this->assertDatabaseMissing('settings', [
            'key' => 'stripe_enabled',
        ]);
    }

    public function test_user_without_settings_permission_cannot_change_payment_policy(): void
    {
        $role = Role::where('name', 'host_keeper')->firstOrFail();
        $hostKeeper = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($hostKeeper)
            ->put('/admin/impostazioni/pagamenti', [
                'stripe_enabled' => '0',
                'stripe_approved_payment_period_hours' => 48,
                'stripe_direct_hold_minutes' => 30,
                'stripe_processing_alert_minutes' => 60,
                'stripe_free_cancellation_days' => 14,
            ])
            ->assertRedirect('/admin/');

        $this->assertDatabaseMissing('settings', [
            'key' => 'stripe_enabled',
        ]);
    }

    public function test_admin_settings_page_does_not_render_stripe_secret(): void
    {
        $secret = 'sk_test_not_for_rendering';
        config(['services.stripe.secret' => $secret]);

        $this->actingAs($this->superAdmin)
            ->get('/admin/impostazioni')
            ->assertOk()
            ->assertDontSee($secret);
    }
}
