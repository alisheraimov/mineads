<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class AdvertiserPaymentService
{
    public function amountMicros(string $amount): int
    {
        if (! preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/', $amount, $parts)) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive USD amount with up to two decimal places.']);
        }

        $cents = ((int) $parts[1] * 100) + (int) str_pad($parts[2] ?? '', 2, '0');
        if ($cents < 1 || $cents > 100000000) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount between $0.01 and $1,000,000.']);
        }

        return $cents * 10000;
    }

    public function bankInstructions(): array
    {
        $details = config('billing.bank_transfer');
        $available = filled($details['beneficiary']) && filled($details['bank_name'])
            && filled($details['account']) && filled($details['swift']);

        return ['available' => $available, 'details' => $available ? $details : null];
    }

    public function paymentData(\App\Models\AdvertiserPayment $payment): array
    {
        return [
            'id' => $payment->id,
            'bank_reference' => $payment->bank_reference,
            'submitted_amount_micros' => $payment->submitted_amount_micros,
            'received_amount_micros' => $payment->received_amount_micros,
            'status' => $payment->status,
            'review_note' => $payment->review_note,
            'reviewer_name' => $payment->reviewer_name,
            'reviewed_at' => $payment->reviewed_at?->toISOString(),
            'created_at' => $payment->created_at->toISOString(),
        ];
    }
}
