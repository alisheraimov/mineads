<?php

namespace App\Http\Controllers;

use App\Jobs\ValidateRawImpressionEvent;
use App\Models\AdCreative;
use App\Models\AdDelivery;
use App\Models\Campaign;
use App\Models\CountryRate;
use App\Models\PlayerSession;
use App\Models\PublisherAccount;
use App\Models\RawImpressionEvent;
use App\Models\Server;
use App\Models\ServerApiToken;
use App\Models\ServerHeartbeat;
use App\Models\User;
use App\Services\CampaignBudgetService;
use App\Services\PublisherAbuseService;
use App\Services\PublisherAllowanceService;
use App\Services\ServerReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PluginApiController extends Controller
{
    public function __construct(
        private readonly CampaignBudgetService $campaignBudget
    ) {}

    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'setup_token' => ['required', 'string'],
        ]);

        $server = Server::query()
            ->where('status', 'pending')
            ->whereNotNull('setup_token_hash')
            ->where(function ($query) {
                $query->whereNull('setup_token_expires_at')
                    ->orWhere('setup_token_expires_at', '>', now());
            })
            ->get()
            ->first(fn (Server $server) => Hash::check($data['setup_token'], $server->setup_token_hash));

        if (! $server) {
            return response()->json([
                'message' => 'Invalid or expired setup token.',
            ], 422);
        }

        $plainToken = 'ma_srv_'.Str::random(48);

        DB::transaction(function () use ($server, $plainToken, $data): void {
            $server = Server::query()->lockForUpdate()->find($server->id);
            abort_unless($server && $server->status === 'pending' && $server->setup_token_hash
                && (! $server->setup_token_expires_at || $server->setup_token_expires_at->isFuture())
                && Hash::check($data['setup_token'], $server->setup_token_hash), 422, 'Invalid or expired setup token.');
            $server->update([
                'status' => 'active',
                'setup_token_hash' => null,
                'setup_token_expires_at' => null,
                'activated_at' => now(),
                'last_seen_at' => now(),
            ]);
            $review = app(ServerReviewService::class);
            if ($server->review_status === 'awaiting_activation') {
                $review->submit($server, null, 'submitted');
            } else {
                $review->record($server, null, 'activated');
            }

            ServerApiToken::query()->create([
                'server_id' => $server->id,
                'name' => 'Primary plugin token',
                'token_hash' => hash('sha256', $plainToken),
                'last_used_at' => now(),
            ]);
        });

        $server->refresh();

        return response()->json([
            'server_id' => $server->id,
            'api_token' => $plainToken,
            'config' => $this->pluginConfig($server),
        ], 201);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $server = $this->authenticateServer($request);

        if (! $server) {
            return $this->unauthorized();
        }

        $data = $request->validate([
            'plugin_version' => ['nullable', 'string', 'max:64'],
            'minecraft_version' => ['nullable', 'string', 'max:64'],
            'platform' => ['nullable', 'string', 'max:64'],
            'online_players' => ['nullable', 'integer', 'min:0'],
            'max_players' => ['nullable', 'integer', 'min:0'],
            'tps' => ['nullable', 'numeric', 'min:0', 'max:20'],
        ]);

        ServerHeartbeat::query()->create([
            'server_id' => $server->id,
            'plugin_version' => $data['plugin_version'] ?? null,
            'minecraft_version' => $data['minecraft_version'] ?? null,
            'platform' => $data['platform'] ?? null,
            'online_players' => $data['online_players'] ?? 0,
            'max_players' => $data['max_players'] ?? null,
            'tps' => $data['tps'] ?? null,
            'received_at' => now(),
        ]);

        $server->update(['last_seen_at' => now()]);

        return response()->json([
            'ok' => true,
            'server_status' => $server->status,
            'config' => $this->pluginConfig($server),
        ]);
    }

    public function requestAds(Request $request): JsonResponse
    {
        $server = $this->authenticateServer($request);

        if (! $server) {
            return $this->unauthorized();
        }

        $data = $request->validate([
            'placement' => ['required', 'string', 'in:chat'],
            'request_id' => ['nullable', 'string', 'max:128'],
            'audiences' => ['required', 'array', 'min:1', 'max:20'],
            'audiences.*.audience_id' => ['required', 'string', 'max:128'],
            'audiences.*.country' => ['nullable', 'string', 'size:2'],
            'audiences.*.language' => ['required', 'string', 'max:16'],
            'audiences.*.eligible_player_count' => ['required', 'integer', 'min:0', 'max:100000'],
            'audiences.*.players' => ['nullable', 'array', 'max:250'],
            'audiences.*.players.*.player_session_id' => ['required_with:audiences.*.players', 'string', 'max:128'],
            'audiences.*.players.*.player_hash' => ['required_with:audiences.*.players', 'string', 'max:128'],
        ]);

        $decisions = DB::transaction(function () use ($server, $data) {
            User::withTrashed()->lockForUpdate()->find($server->publisherAccount->user_id);
            $publisher = PublisherAccount::lockForUpdate()->findOrFail($server->publisher_account_id);
            $server = Server::query()->lockForUpdate()->findOrFail($server->id);
            $server->setRelation('publisherAccount', $publisher);

            return collect($data['audiences'])->map(function (array $audience) use ($server, $data) {
                $country = isset($audience['country']) ? strtoupper($audience['country']) : null;
                $language = strtolower($audience['language']);
                $eligiblePlayerCount = (int) $audience['eligible_player_count'];

                $this->upsertPlayerSessions($server, $audience['players'] ?? [], $country, $language);

                if ($eligiblePlayerCount < 1 || ! $this->adServingEnabled($server)) {
                    return $this->recordNoFill($server, $data['placement'], $audience, $country, $language);
                }

                $countryRate = CountryRate::forCountry($country);
                $campaign = $countryRate ? $this->findCampaign($server, $country, $language, $countryRate, $eligiblePlayerCount) : null;
                $creative = $campaign ? $this->findCreative($campaign, $language) : null;

                if (! $campaign || ! $creative || ! $countryRate) {
                    return $this->recordNoFill($server, $data['placement'], $audience, $country, $language);
                }

                $plainImpressionToken = 'imp_'.Str::random(48);
                $clickToken = $creative->click_url ? Str::random(48) : null;

                $delivery = AdDelivery::query()->create([
                    'server_id' => $server->id,
                    'campaign_id' => $campaign->id,
                    'creative_id' => $creative->id,
                    'country_rate_id' => $countryRate->id,
                    'cpm_micros' => $countryRate->cpm_micros,
                    'placement' => $data['placement'],
                    'audience_country' => $country,
                    'audience_language' => $language,
                    'requested_player_count' => $eligiblePlayerCount,
                    'decision' => 'served',
                    'impression_token_hash' => hash('sha256', $plainImpressionToken),
                    'click_token_hash' => $clickToken ? hash('sha256', $clickToken) : null,
                    'click_destination' => $creative->click_url,
                    'click_expires_at' => $clickToken ? now()->addDays(30) : null,
                    'expires_at' => now()->addMinutes(5),
                    'requested_at' => now(),
                ]);

                if (! app(PublisherAllowanceService::class)->reserve($server->publisherAccount, $delivery)) {
                    $delivery->delete();

                    return $this->recordNoFill($server, $data['placement'], $audience, $country, $language, 'publisher_allowance_exhausted');
                }

                return [
                    'audience_id' => $audience['audience_id'],
                    'decision' => 'serve',
                    'ad_delivery_id' => $delivery->id,
                    'campaign_id' => $campaign->id,
                    'creative_id' => $creative->id,
                    'placement' => $data['placement'],
                    'message' => [
                        'plain' => $creative->message_text,
                        'click_url' => $clickToken ? route('clicks.redirect', ['token' => $clickToken]) : null,
                    ],
                    'tracking' => [
                        'impression_token' => $plainImpressionToken,
                        'expires_at' => $delivery->expires_at?->toISOString(),
                        'click_expires_at' => $delivery->click_expires_at?->toISOString(),
                    ],
                ];
            })->values();
        }, 3);

        $server->update(['last_seen_at' => now()]);

        return response()->json(['decisions' => $decisions]);
    }

    public function impressions(Request $request): JsonResponse
    {
        $server = $this->authenticateServer($request);

        if (! $server) {
            return $this->unauthorized();
        }

        $request->validate([
            'deliveries' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'deliveries.*' => ['required', 'array'],
            'deliveries.*.report_id' => ['required', 'string', 'max:128', 'distinct:strict'],
        ]);

        $reports = collect($request->input('deliveries'));
        $playerCount = $reports->sum(fn (array $report): int => is_array($report['players'] ?? null) ? count($report['players']) : 0);
        if ($playerCount > 500) {
            throw ValidationException::withMessages(['deliveries' => 'A batch may contain at most 500 player records.']);
        }

        $results = $reports->map(fn (array $report): array => [
            'report_id' => $report['report_id'],
        ] + $this->processImpressionReport($server, $report));

        if ($results->contains(fn (array $result): bool => isset($result['accepted']))) {
            $server->update(['last_seen_at' => now()]);
        }

        return response()->json(['results' => $results]);
    }

    private function processImpressionReport(Server $server, array $report): array
    {
        $validator = Validator::make($report, [
            'ad_delivery_id' => ['required', 'integer', 'min:1'],
            'impression_token' => ['required', 'string', 'max:128'],
            'displayed_at' => ['required', 'date'],
            'players' => ['required', 'array', 'list', 'min:1'],
            'players.*' => ['required', 'array'],
            'players.*.player_session_id' => ['nullable', 'string', 'max:128'],
            'players.*.player_hash' => ['required', 'string', 'max:128'],
        ]);
        if ($validator->fails()) {
            return ['status' => 'rejected', 'code' => 'invalid_report', 'errors' => $validator->errors()->toArray()];
        }

        $data = $validator->validated();
        $tokenHash = hash('sha256', $data['impression_token']);
        $payloadHash = hash('sha256', serialize([
            (int) $data['ad_delivery_id'],
            $tokenHash,
            $data['displayed_at'],
            array_map(fn (array $player): array => [$player['player_hash'], $player['player_session_id'] ?? null], $data['players']),
        ]));

        return DB::transaction(function () use ($data, $report, $server, $tokenHash, $payloadHash): array {
            $user = User::withTrashed()->lockForUpdate()->find($server->publisherAccount->user_id);
            $publisher = PublisherAccount::lockForUpdate()->findOrFail($server->publisher_account_id);

            $receipt = DB::table('impression_report_receipts')->where('server_id', $server->id)->where('report_id', $report['report_id'])->first();
            if ($receipt) {
                return hash_equals($receipt->payload_hash, $payloadHash)
                    ? ['status' => 'queued', 'accepted' => (int) $receipt->accepted, 'duplicates' => (int) $receipt->duplicates]
                    : ['status' => 'rejected', 'code' => 'report_id_conflict'];
            }

            $delivery = AdDelivery::where('server_id', $server->id)->find($data['ad_delivery_id']);
            if (! $delivery || $delivery->decision !== 'served') {
                return ['status' => 'rejected', 'code' => 'unknown_delivery'];
            }
            if (! $delivery->impression_token_hash || ! hash_equals($delivery->impression_token_hash, $tokenHash)) {
                return ['status' => 'rejected', 'code' => 'invalid_token'];
            }
            if ($delivery->expires_at && now()->gte($delivery->expires_at)) {
                return ['status' => 'rejected', 'code' => 'token_expired'];
            }
            if (! $user || $user->trashed() || $user->status !== 'active' || $publisher->status !== 'active' || $publisher->serving_paused_at || $publisher->review_hold_at) {
                return ['status' => 'rejected', 'code' => 'publisher_ineligible'];
            }

            app(PublisherAllowanceService::class)->expire($publisher);
            $reservation = DB::table('publisher_delivery_reservations')->where('ad_delivery_id', $delivery->id)->lockForUpdate()->first();
            if (! $reservation || $reservation->expired_at || now()->gte($reservation->expires_at)) {
                return ['status' => 'rejected', 'code' => 'reservation_expired'];
            }
            $players = collect($data['players'])->unique('player_hash');
            $existing = RawImpressionEvent::where('ad_delivery_id', $delivery->id)->whereIn('player_hash', $players->pluck('player_hash'))->pluck('player_hash')->all();
            $existing = array_fill_keys($existing, true);
            $new = $players->reject(fn (array $p): bool => isset($existing[$p['player_hash']]));
            if ($new->count() > $reservation->authorized_count - $reservation->reported_count) {
                app(PublisherAbuseService::class)->overreport($publisher, $reservation);

                return ['status' => 'rejected', 'code' => 'reservation_exceeded'];
            }
            $sessionTokens = $new->pluck('player_session_id')->filter()->uniqueStrict();
            $sessionIds = $sessionTokens->isEmpty() ? collect() : PlayerSession::where('server_id', $server->id)
                ->whereIn('session_token', $sessionTokens)
                ->pluck('id', 'session_token');

            foreach ($new as $player) {
                $raw = RawImpressionEvent::create([
                    'ad_delivery_id' => $delivery->id,
                    'server_id' => $server->id,
                    'player_session_id' => $sessionIds->get($player['player_session_id'] ?? ''),
                    'player_hash' => $player['player_hash'],
                    'displayed_at' => $data['displayed_at'],
                    'received_at' => now(),
                    'publisher_account_id' => $publisher->id,
                    'publisher_reservation_id' => $reservation->id,
                    'validation_status' => 'pending',
                ]);
                ValidateRawImpressionEvent::dispatch($raw->id)->afterCommit();
            }
            app(PublisherAllowanceService::class)->consume($reservation, $new->count());

            $counts = ['accepted' => $new->count(), 'duplicates' => count($data['players']) - $new->count()];
            DB::table('impression_report_receipts')->insert($counts + [
                'server_id' => $server->id,
                'report_id' => $report['report_id'],
                'payload_hash' => $payloadHash,
            ]);

            return ['status' => 'queued'] + $counts;
        }, 3);
    }

    private function authenticateServer(Request $request): ?Server
    {
        $plainToken = $request->bearerToken();

        if (! $plainToken) {
            return null;
        }

        $token = ServerApiToken::query()
            ->with('server.publisherAccount.user')
            ->where('token_hash', hash('sha256', $plainToken))
            ->whereNull('revoked_at')
            ->first();

        if (! $token) {
            return null;
        }

        $token->update(['last_used_at' => now()]);

        return $token->server;
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json(['message' => 'Unauthenticated.'], 401);
    }

    private function pluginConfig(Server $server): array
    {
        $enabled = $this->adServingEnabled($server);

        return [
            'enabled' => $enabled,
            'placements' => [
                'chat' => [
                    'enabled' => $enabled,
                    'min_seconds_between_ads' => 300,
                    'max_ads_per_player_per_hour' => 4,
                    'min_online_players' => 1,
                ],
            ],
            'reporting' => [
                'batch_size' => 100,
                'flush_seconds' => 30,
            ],
        ];
    }

    private function adServingEnabled(Server $server): bool
    {
        $publisher = $server->publisherAccount;

        return $server->status === 'active'
            && $server->review_status === 'approved'
            && $server->activated_at !== null
            && $publisher?->status === 'active'
            && ! $publisher->serving_paused_at
            && $publisher->user?->status === 'active';
    }

    private function upsertPlayerSessions(Server $server, array $players, ?string $country, string $language): void
    {
        foreach ($players as $player) {
            PlayerSession::query()->updateOrCreate(
                [
                    'server_id' => $server->id,
                    'session_token' => $player['player_session_id'],
                ],
                [
                    'player_hash' => $player['player_hash'],
                    'country_code' => $country,
                    'language' => $language,
                    'joined_at' => now(),
                    'last_seen_at' => now(),
                ],
            );
        }
    }

    private function findCampaign(Server $server, ?string $country, string $language, CountryRate $countryRate, int $expectedImpressions): ?Campaign
    {
        return Campaign::query()
            ->whereHas('advertiserAccount', fn ($query) => $query->where('status', 'active')
                ->whereHas('user', fn ($query) => $query->where('status', 'active')))
            ->where('status', 'active')
            ->where(function ($query) {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query) {
                $query->whereNull('ends_at')->orWhere('ends_at', '>=', now());
            })
            ->whereHas('creatives', function ($query) use ($language) {
                $query->where('status', 'approved')->where('is_paused', false)->where('language', $language);
            })
            ->whereHas('targets', function ($query) use ($server, $country) {
                $query->where(function ($query) use ($country) {
                    $query->whereNull('country_code');

                    if ($country) {
                        $query->orWhere('country_code', $country);
                    }
                })->where(function ($query) use ($server) {
                    $query->whereNull('server_category');

                    if ($server->category) {
                        $query->orWhere('server_category', $server->category);
                    }
                });
            })
            ->inRandomOrder()
            ->get()
            ->first(fn (Campaign $campaign) => $this->campaignBudget->canServe($campaign, $countryRate->cpm_micros, $expectedImpressions));
    }

    private function findCreative(Campaign $campaign, string $language): ?AdCreative
    {
        return $campaign->creatives()
            ->where('status', 'approved')
            ->where('is_paused', false)
            ->where('language', $language)
            ->first();
    }

    private function recordNoFill(Server $server, string $placement, array $audience, ?string $country, string $language, string $reason = 'no_eligible_campaign'): array
    {
        AdDelivery::query()->create([
            'server_id' => $server->id,
            'placement' => $placement,
            'audience_country' => $country,
            'audience_language' => $language,
            'requested_player_count' => (int) $audience['eligible_player_count'],
            'decision' => 'no_fill',
            'requested_at' => now(),
        ]);

        return [
            'audience_id' => $audience['audience_id'],
            'decision' => 'no_fill',
            'reason' => $reason,
        ];
    }
}
