<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PublisherAccount;
use App\Models\PublisherTrustTier;
use App\Models\RawImpressionEvent;
use App\Models\User;
use App\Services\PublisherAbuseService;
use App\Services\PublisherAllowanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PublisherTrustController extends Controller
{
    public function show(Request $request, int $id, PublisherAllowanceService $allowances): JsonResponse
    {
        abort_unless($request->user()->adminCan('admin.servers.manage'), 403);
        $p = PublisherAccount::where('user_id', $id)->firstOrFail();
        $data = [...$allowances->summary($p), 'evidence' => $p->pause_evidence, 'publisher_status' => $p->status];
        if (! $request->user()->adminCan('admin.finance.view')) {
            unset($data['financial']);
        }

        return response()->json(['data' => $data]);
    }

    public function update(Request $request, int $id, PublisherAllowanceService $allowances, PublisherAbuseService $abuse): JsonResponse
    {
        abort_unless($request->user()->adminCan('admin.servers.manage'), 403);
        $input = $request->validate(['action' => ['required', Rule::in(['tier', 'pause', 'resume', 'suspend', 'reactivate', 'reject_held'])], 'reason' => ['required', 'string', 'max:2000'], 'version' => ['required', 'integer'], 'tier_id' => ['required_if:action,tier', 'integer', 'exists:publisher_trust_tiers,id'], 'automatic_promotion' => ['required_if:action,tier', 'boolean']]);
        DB::transaction(function () use ($id, $request, $input, $abuse): void {
            $actor = User::lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($actor->status === 'active' && $actor->email_verified_at && $actor->adminCan('admin.servers.manage'), 403, 'Your permissions changed.');
            User::withTrashed()->lockForUpdate()->findOrFail($id);
            $p = PublisherAccount::where('user_id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($p->user && ! $p->user->trashed(), 409, 'Deleted publishers are read-only.');
            abort_unless($p->trust_version === $input['version'], 409, 'Publisher changed. Refresh before deciding.');
            $action = $input['action'];
            if ($action === 'tier') {
                $tier = PublisherTrustTier::findOrFail($input['tier_id']);
                abort_unless($tier->is_active, 422, 'Choose an active tier.');
                $p->fill(['publisher_trust_tier_id' => $tier->id, 'tier_entered_at' => now(), 'automatic_promotion' => $input['automatic_promotion']]);
            } elseif ($action === 'pause') {
                abort_unless($p->status === 'active' && ! $p->paused_at, 409, 'Only active, unpaused publishers can be paused.');
                $abuse->pause($p, 'admin_pause', ['reason' => $input['reason']]);
            } elseif ($action === 'resume') {
                abort_unless($p->status === 'active', 409, 'Reactivate the publisher account before resuming delivery.');
                abort_unless($p->paused_at, 409, 'Publisher is already active.');
                $reports = RawImpressionEvent::where('publisher_account_id', $p->id);
                if ($p->pause_evidence['reject_held'] ?? false) {
                    abort_if((clone $reports)->whereIn('validation_status', ['pending', 'review'])->exists(), 409, 'Wait for report rejection to finish before resuming.');
                }
                $p->paused_at = null;
                $p->pause_reason = null;
                $p->pause_evidence = null;
                $reports->where('publisher_held', true)->where('validation_status', 'review')->update(['publisher_held' => false, 'validation_status' => 'pending', 'invalid_reason' => null, 'validated_at' => null]);
            } elseif ($action === 'reactivate') {
                $p->status = 'active';
            } elseif ($action === 'suspend') {
                $abuse->pause($p, 'admin_suspension', ['reason' => $input['reason']]);
                $p->status = 'suspended';
            } else {
                abort_unless($p->paused_at !== null, 409, 'Only reviewed traffic can be rejected.');
                // Rejection runs in bounded batches through the maintenance command.
                $evidence = $p->pause_evidence ?? [];
                $evidence['reject_held'] = true;
                $p->pause_evidence = $evidence;
            }
            $p->trust_version = $input['version'] + 1;
            $p->save();
            $abuse->record($p, 'publisher_trust_'.$action, ['reason' => $input['reason'], 'tier_id' => $p->publisher_trust_tier_id, 'automatic_promotion' => $p->automatic_promotion], $request->user());
        }, 3);

        return $this->show($request, $id, $allowances);
    }
}
