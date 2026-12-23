<?php

namespace App\Http\Controllers\Publisher;

use App\Http\Controllers\Controller;
use App\Models\PublisherAccount;
use App\Models\PublisherPayoutMethod;
use App\Models\Payout;
use App\Services\PublisherPayoutMethodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayoutMethodController extends Controller
{
    public function __construct(private readonly PublisherPayoutMethodService $methods) {}

    public function show(Request $request): JsonResponse
    {
        $publisher = $request->user()->publisherAccount()->firstOrFail();

        return response()->json(['data' => $this->methods->publicData($publisher->payoutMethod()->first()), 'options' => $this->methods->options()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function details(Request $request): JsonResponse
    {
        $method = $request->user()->publisherAccount()->firstOrFail()->payoutMethod()->firstOrFail();

        return response()->json(['details' => $method->details_encrypted])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): JsonResponse
    {
        $values = $this->methods->validate($request);
        $input = $request->validate(['version' => ['required', 'integer', 'min:0']]);
        $publisherId = $request->user()->publisherAccount()->firstOrFail()->id;
        $method = DB::transaction(function () use ($request, $values, $input, $publisherId) {
            $publisher = PublisherAccount::lockForUpdate()->findOrFail($publisherId);
            abort_if($publisher->paused_at, 409, 'Publisher activity is paused.');
            $method = $publisher->payoutMethod()->lockForUpdate()->first();
            abort_unless((int) ($method?->version ?? 0) === (int) $input['version'], 409, 'Payout settings changed. Refresh and try again.');
            if ($method) {
                if ($method->status === 'invalid' && $method->method === $values['method']
                    && $method->beneficiary_name === $values['beneficiary_name'] && $method->country_code === $values['country_code']
                    && $method->details_encrypted == $values['details_encrypted']) {
                    throw ValidationException::withMessages(['method' => 'Update the invalid payout details before saving.']);
                }
                $method->update($values + ['status' => 'active', 'version' => $method->version + 1,
                    'verified_by' => null, 'verified_at' => null, 'review_note' => null]);
            } else {
                $method = PublisherPayoutMethod::create($values + ['publisher_account_id' => $publisher->id, 'status' => 'active', 'version' => 1]);
            }
            $this->methods->event($method, $request->user()->id, 'submitted');
            foreach (Payout::where('publisher_account_id', $publisher->id)->where('status', 'pending')->whereNull('payout_method_id')->lockForUpdate()->get() as $payout) {
                $this->methods->attachIfMissing($payout, $publisher);
            }

            return $method;
        }, 3);

        return response()->json(['data' => $this->methods->publicData($method), 'message' => 'Payout method saved and active.']);
    }
}
