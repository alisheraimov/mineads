<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdvertiserAccount;
use App\Models\AdvertiserLedgerEntry;
use App\Models\AdvertiserPayment;
use App\Models\User;
use App\Services\AdvertiserPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdvertiserPaymentController extends Controller
{
    public function __construct(private readonly AdvertiserPaymentService $payments) {}

    private function authorize(Request $request, bool $manage = false): void
    {
        abort_unless($request->user()->adminCan('admin.finance.view') && (! $manage || $request->user()->adminCan('admin.finance.manage')), 403, 'Your role cannot access this financial action.');
    }

    public function pendingCount(Request $request): JsonResponse
    {
        $this->authorize($request);

        return response()->json(['count' => AdvertiserPayment::where('status', 'pending')->count()]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize($request);
        $input = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);
        $totals = array_fill_keys(['pending', 'approved', 'rejected'], ['count' => 0, 'amount_micros' => 0]);
        foreach (AdvertiserPayment::query()->selectRaw('status, COUNT(*) as count, SUM(submitted_amount_micros) as amount_micros')->groupBy('status')->get() as $row) {
            $totals[$row->status] = ['count' => (int) $row->count, 'amount_micros' => (int) $row->amount_micros];
        }
        $page = AdvertiserPayment::with(['advertiserAccount.user' => fn ($query) => $query->withTrashed()])
            ->when($input['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('id')->paginate(20, ['*'], 'page', $input['page'] ?? 1);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($payment) => $this->data($payment)),
            'can_manage' => $request->user()->adminCan('admin.finance.manage'),
            'totals' => $totals,
            'pagination' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    private function data(AdvertiserPayment $payment): array
    {
        $user = $payment->advertiserAccount?->user;

        return $this->payments->paymentData($payment) + ['advertiser' => ['id' => $user?->id, 'name' => $user?->name ?? 'Deleted user']];
    }

    public function receipt(Request $request, int $id): StreamedResponse
    {
        $this->authorize($request);
        $payment = AdvertiserPayment::findOrFail($id);
        abort_unless(Storage::disk('local')->exists($payment->receipt_path), 404);
        $extension = match ($payment->receipt_mime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            default => 'jpg',
        };

        return Storage::disk('local')->download($payment->receipt_path, "payment-{$id}.{$extension}", [
            'Content-Type' => $payment->receipt_mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $this->authorize($request, true);
        $input = $request->validate([
            'action' => ['required', Rule::in(['approved', 'rejected'])],
            'received_amount' => ['required_if:action,approved', 'nullable', 'string', 'max:10'],
            'note' => ['required_if:action,rejected', 'nullable', 'string', 'max:2000'],
        ]);
        $amount = $input['action'] === 'approved' ? $this->payments->amountMicros(trim($input['received_amount'])) : null;
        $payment = DB::transaction(function () use ($request, $id, $input, $amount) {
            $actor = User::lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($actor->status === 'active' && $actor->email_verified_at && $actor->adminCan('admin.finance.view') && $actor->adminCan('admin.finance.manage'), 403);
            $payment = AdvertiserPayment::lockForUpdate()->findOrFail($id);
            abort_unless($payment->status === 'pending', 409, 'This payment has already been reviewed.');
            if ($input['action'] === 'approved') {
                AdvertiserAccount::lockForUpdate()->findOrFail($payment->advertiser_account_id);
                AdvertiserLedgerEntry::create([
                    'advertiser_account_id' => $payment->advertiser_account_id,
                    'type' => 'deposit',
                    'amount_micros' => $amount,
                    'reference_type' => 'advertiser_payment',
                    'reference_id' => $payment->id,
                ]);
            }
            $payment->update([
                'status' => $input['action'],
                'received_amount_micros' => $amount,
                'reviewer_id' => $actor->id,
                'reviewer_name' => $actor->name,
                'review_note' => isset($input['note']) ? trim($input['note']) : null,
                'reviewed_at' => now('UTC'),
            ]);

            return $payment;
        }, 3);
        Cache::forget("advertiser_billing:v1:{$payment->advertiser_account_id}");

        return response()->json(['message' => $payment->status === 'approved' ? 'Payment approved and balance credited.' : 'Payment rejected.']);
    }
}
