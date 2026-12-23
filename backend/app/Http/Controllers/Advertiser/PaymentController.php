<?php

namespace App\Http\Controllers\Advertiser;

use App\Http\Controllers\Controller;
use App\Models\AdvertiserPayment;
use App\Services\AdvertiserPaymentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaymentController extends Controller
{
    public function __construct(private readonly AdvertiserPaymentService $payments) {}

    public function index(Request $request): JsonResponse
    {
        $account = $request->user()->advertiserAccount()->first();
        abort_unless($account, 409, 'Advertiser account is not set up.');
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);
        $page = AdvertiserPayment::where('advertiser_account_id', $account->id)->latest('id')->paginate(20, ['*'], 'page', $input['page'] ?? 1);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($payment) => $this->payments->paymentData($payment)),
            'bank' => $this->payments->bankInstructions(),
            'payment_reference' => 'VA-'.$account->id,
            'pagination' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $request->user()->advertiserAccount()->first();
        abort_unless($account, 409, 'Advertiser account is not set up.');
        abort_unless($this->payments->bankInstructions()['available'], 409, 'Bank transfer instructions are not configured yet.');
        abort_unless($account->status === 'active', 409, 'This advertiser account is suspended.');
        $input = $request->validate([
            'resubmit_id' => ['nullable', 'integer', 'min:1'],
            'amount' => ['required', 'string', 'max:10'],
            'bank_reference' => ['required', 'string', 'max:150', 'regex:/^[\pL\pN ._\/-]+$/u'],
            'receipt' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:5120'],
        ]);
        $amount = $this->payments->amountMicros(trim($input['amount']));
        $reference = mb_strtoupper(trim($input['bank_reference']));
        $existing = isset($input['resubmit_id']) ? AdvertiserPayment::where('advertiser_account_id', $account->id)->findOrFail($input['resubmit_id']) : null;
        abort_if($existing && $existing->status !== 'rejected', 409, 'Only rejected payments can be resubmitted.');
        if ($reference === '' || AdvertiserPayment::where('bank_reference', $reference)->when($existing, fn ($query) => $query->whereKeyNot($existing->id))->exists()) {
            throw ValidationException::withMessages(['bank_reference' => 'This bank reference has already been submitted.']);
        }
        $receipt = $request->file('receipt');
        $path = $receipt->store('advertiser-receipts', 'local');
        abort_unless($path, 500, 'Unable to store the receipt.');
        try {
            $values = [
                'bank_reference' => $reference,
                'submitted_amount_micros' => $amount,
                'receipt_path' => $path,
                'receipt_mime' => $receipt->getMimeType(),
                'status' => 'pending',
            ];
            $payment = DB::transaction(function () use ($existing, $account, $values) {
                if (! $existing) {
                    return AdvertiserPayment::create($values + ['advertiser_account_id' => $account->id]);
                }
                $payment = AdvertiserPayment::where('advertiser_account_id', $account->id)->lockForUpdate()->findOrFail($existing->id);
                abort_unless($payment->status === 'rejected', 409, 'This payment has already been resubmitted.');
                $history = $payment->review_history ?? [];
                $history[] = [
                    'bank_reference' => $payment->bank_reference,
                    'submitted_amount_micros' => $payment->submitted_amount_micros,
                    'receipt_path' => $payment->receipt_path,
                    'receipt_mime' => $payment->receipt_mime,
                    'reviewer_id' => $payment->reviewer_id,
                    'reviewer_name' => $payment->reviewer_name,
                    'review_note' => $payment->review_note,
                    'reviewed_at' => $payment->reviewed_at?->toISOString(),
                ];
                $payment->update($values + ['review_history' => $history, 'reviewer_id' => null, 'reviewer_name' => null, 'review_note' => null, 'reviewed_at' => null]);

                return $payment;
            }, 3);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            if ($exception instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['bank_reference' => 'This bank reference has already been submitted.']);
            }
            throw $exception;
        }

        return response()->json(['data' => $this->payments->paymentData($payment), 'message' => 'Payment submitted for review.'], 201);
    }
}
