<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StripeConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_stripe_secret_is_not_rendered_on_public_pages(): void
    {
        $secret = 'sk_test_not_for_rendering';
        config(['services.stripe.secret' => $secret]);

        $this->get('/it')
            ->assertOk()
            ->assertDontSee($secret);
    }
}
