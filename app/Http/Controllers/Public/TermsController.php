<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentPolicySettings;
use Illuminate\View\View;

class TermsController extends Controller
{
    public function index(PaymentPolicySettings $paymentPolicySettings): View
    {
        return view('public.terms', [
            'freeCancellationDays' => $paymentPolicySettings->current()['free_cancellation_days'],
        ]);
    }
}
