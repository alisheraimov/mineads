<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PublisherPayoutMethod;
use App\Services\PublisherPayoutMethodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PublisherPayoutMethodController extends Controller
{
    public function __construct(private readonly PublisherPayoutMethodService $methods) {}

    private function authorize(Request $request, bool $manage = false): void
    {
        abort_unless($request->user()->adminCan('admin.finance.view') && (! $manage || $request->user()->adminCan('admin.finance.manage')), 403);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize($request);
        $input = $request->validate(['status' => ['nullable', Rule::in(['active', 'invalid'])], 'page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);
        $page = PublisherPayoutMethod::with('publisherAccount.user')->when($input['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->latest('updated_at')->latest('id')->paginate(20, ['*'], 'page', $input['page'] ?? 1);

        return response()->json(['data' => $page->getCollection()->map(fn ($method) => $this->methods->publicData($method) + ['publisher_name' => $method->publisherAccount?->user?->name ?? 'Deleted user']),
            'can_manage' => $request->user()->adminCan('admin.finance.manage'),
            'pagination' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function details(Request $request, int $id): JsonResponse
    {
        $this->authorize($request, true);
        $method = PublisherPayoutMethod::findOrFail($id);

        return response()->json(['data' => $this->methods->publicData($method), 'details' => $method->details_encrypted])
            ->header('Cache-Control', 'private, no-store');
    }

}
