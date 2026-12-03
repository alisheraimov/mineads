<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUserEvent;
use App\Models\PublisherAccount;
use App\Models\PublisherTrustTier;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PublisherTrustTierController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->adminCan('admin.rate-tiers.manage') || $request->user()->adminCan('admin.servers.manage'), 403);

        return response()->json(['data' => PublisherTrustTier::orderBy('position')->get(), 'can_manage' => $request->user()->adminCan('admin.rate-tiers.manage')]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->save($request, $id);
    }

    private function save(Request $request, ?int $id): JsonResponse
    {
        abort_unless($request->user()->adminCan('admin.rate-tiers.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('publisher_trust_tiers')->ignore($id)],
            'position' => ['required', 'integer', 'min:0', 'max:1000000', Rule::unique('publisher_trust_tiers')->ignore($id)],
            'is_default' => ['required', 'boolean'], 'is_active' => ['required', 'boolean'],
            'hourly_impressions' => ['required', 'integer', 'min:1', 'max:100000000'],
            'daily_impressions' => ['required', 'integer', 'gte:hourly_impressions', 'max:1000000000'],
            'daily_charge_micros' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'minimum_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'minimum_valid_impressions' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'maximum_invalid_percent' => ['required', 'numeric', 'min:0.01', 'max:100'],
            'version' => [$id ? 'required' : 'nullable', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:2000'],
        ]);
        $tier = DB::transaction(function () use ($request, $data, $id) {
            $actor = User::lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($actor->status === 'active' && $actor->email_verified_at && $actor->adminCan('admin.rate-tiers.manage'), 403, 'Your permissions changed.');
            $tiers = PublisherTrustTier::orderBy('id')->lockForUpdate()->get();
            $tier = $id ? $tiers->firstWhere('id', $id) : new PublisherTrustTier;
            abort_unless($tier, 404);
            if ($id) {
                abort_unless((int) $tier->version === (int) $data['version'], 409, 'Tier changed. Refresh before saving.');
            }
            abort_if($data['is_default'] && ! $data['is_active'], 422, 'The default tier must be active.');
            abort_if($id && $tier->is_default && ! $data['is_default'], 422, 'Choose a different default tier first.');
            abort_if(! $data['is_active'] && $id && PublisherAccount::where('publisher_trust_tier_id', $id)->exists(), 422, 'Assigned tiers cannot be retired. Reassign their publishers first.');
            if ($data['is_default']) {
                PublisherTrustTier::where('is_default', true)->whereKeyNot($id ?? 0)->update(['is_default' => false, 'version' => DB::raw('version + 1')]);
            }
            $values = collect($data)->except(['reason', 'version'])->all();
            $tier->fill($values);
            $tier->version = ($id ? $tier->version : 0) + 1;
            $tier->save();
            AdminUserEvent::create(['user_id' => $request->user()->id, 'actor_id' => $request->user()->id, 'action' => 'publisher_tier_saved', 'details' => ['tier_id' => $tier->id, 'values' => $values, 'reason' => $data['reason']]]);

            return $tier;
        }, 3);

        return response()->json(['data' => $tier], $id ? 200 : 201);
    }
}
