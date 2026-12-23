<?php

namespace App\Services;

use App\Models\Payout;
use App\Models\PublisherAccount;
use App\Models\PublisherPayoutMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PublisherPayoutMethodService
{
    public const METHODS = ['wise', 'visa_direct', 'western_union', 'bank_transfer'];

    public function options(): array
    {
        return ['countries' => config('payout_methods.countries'), 'methods' => self::METHODS,
            'visa_collection_url' => config('payout_methods.visa_secure_collection_url'), 'visa_countries' => config('payout_methods.visa_countries')];
    }

    public function validate(Request $request): array
    {
        $input = $request->validate([
            'method' => ['required', Rule::in(self::METHODS)],
            'beneficiary_name' => ['required', 'string', 'max:255'],
            'country_code' => ['required', Rule::in(config('payout_methods.countries'))],
            'details' => ['required', 'array'],
        ]);
        $method = $input['method'];
        if ($method === 'visa_direct' && ! config('payout_methods.visa_secure_collection_url')) {
            throw ValidationException::withMessages(['method' => 'Secure Visa Direct collection is unavailable.']);
        }
        if ($method === 'visa_direct' && ! in_array($input['country_code'], config('payout_methods.visa_countries'), true)) {
            throw ValidationException::withMessages(['country_code' => 'Visa Direct is unavailable for this country.']);
        }
        $rules = match ($method) {
            'wise' => ($input['details']['type'] ?? null) === 'email'
                ? ['type' => ['required', Rule::in(['email'])], 'email' => ['required', 'email', 'max:254']]
                : $this->bankRules($input['country_code'], true),
            'bank_transfer' => $this->bankRules($input['country_code'], false),
            'visa_direct' => ['phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
                'last_four' => ['required', 'digits:4'], 'collection_reference' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z][A-Za-z0-9_-]{5,99}$/']],
            'western_union' => ['phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/']],
        };
        $validator = validator($input['details'], $rules);
        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->errors()->messages() as $field => $messages) {
                $errors['details.'.$field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }
        $details = $validator->validated();
        if (isset($details['routing_number']) && ! $this->validRoutingNumber($details['routing_number'])) {
            throw ValidationException::withMessages(['details.routing_number' => 'Enter a valid US routing number.']);
        }
        if (isset($details['account_number']) && $input['country_code'] !== 'US') {
            $details['account_number'] = strtoupper(str_replace(' ', '', $details['account_number']));
            if (! $this->validIban($details['account_number'])) {
                throw ValidationException::withMessages(['details.account_number' => 'Enter a valid IBAN.']);
            }
        }
        if ($method === 'wise' && ! isset($details['type'])) {
            $details['type'] = 'bank';
        }
        if (isset($details['collection_reference']) && preg_match('/\d{13,}/', $details['collection_reference'])) {
            throw ValidationException::withMessages(['details.collection_reference' => 'Use the secure collection reference only.']);
        }
        $details = array_map(fn ($value) => trim((string) $value), $details);

        return ['method' => $method, 'beneficiary_name' => trim($input['beneficiary_name']),
            'country_code' => $input['country_code'], 'details_encrypted' => $details,
            'display_hint' => $this->hint($method, $details)];
    }

    private function bankRules(string $country, bool $wise): array
    {
        $rules = ['bank_name' => ['required', 'string', 'max:255'], 'account_number' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9 ]+$/'],
            'address' => ['required', 'string', 'max:500']];
        if ($country === 'US') {
            $rules['routing_number'] = ['required', 'digits:9'];
            $rules['account_type'] = ['required', Rule::in(['checking', 'savings'])];
        } else {
            $rules['swift_bic'] = [$wise ? 'nullable' : 'required', 'string', 'regex:/^[A-Za-z]{6}[A-Za-z0-9]{2}([A-Za-z0-9]{3})?$/'];
            $rules['account_number'][] = 'min:8';
        }

        return $rules;
    }

    private function validRoutingNumber(string $number): bool
    {
        if (strlen($number) !== 9 || ! ctype_digit($number) || $number === '000000000') {
            return false;
        }
        $sum = 0;
        foreach (str_split($number) as $index => $digit) {
            $sum += (int) $digit * [3, 7, 1][$index % 3];
        }

        return $sum % 10 === 0;
    }

    private function validIban(string $iban): bool
    {
        if (! preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }
        $rearranged = substr($iban, 4).substr($iban, 0, 4);
        $remainder = 0;
        foreach (str_split($rearranged) as $character) {
            $digits = ctype_alpha($character) ? (string) (ord($character) - 55) : $character;
            foreach (str_split($digits) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder === 1;
    }

    private function hint(string $method, array $details): string
    {
        return match ($method) {
            'visa_direct' => 'Visa •••• '.$details['last_four'],
            'western_union' => 'Cash pickup',
            default => isset($details['email']) ? 'Wise email' : 'Account •••• '.substr(str_replace(' ', '', $details['account_number']), -4),
        };
    }

    public function publicData(?PublisherPayoutMethod $method): ?array
    {
        return $method ? ['id' => $method->id, 'method' => $method->method, 'beneficiary_name' => $method->beneficiary_name,
            'country_code' => $method->country_code, 'display_hint' => $method->display_hint, 'status' => $method->status,
            'version' => $method->version, 'review_note' => $method->review_note, 'verified_at' => $method->verified_at?->toISOString()] : null;
    }

    public function event(PublisherPayoutMethod $method, ?int $actor, string $action, ?string $note = null): void
    {
        DB::table('publisher_payout_method_events')->insert(['publisher_payout_method_id' => $method->id,
            'actor_id' => $actor, 'version' => $method->version, 'action' => $action, 'note' => $note,
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** Caller holds the publisher lock. Never overwrite an existing destination. */
    public function attachIfMissing(Payout $payout, PublisherAccount $publisher): void
    {
        if ($payout->payout_method_id) {
            return;
        }
        $this->attachCurrent($payout, $publisher);
    }

    /** Caller holds the publisher and payout locks when replacing a destination. */
    public function attachCurrent(Payout $payout, PublisherAccount $publisher): void
    {
        $method = $publisher->payoutMethod()->first();
        if ($method && $method->status === 'active') {
            $payout->update(['payout_method_id' => $method->id,
                'destination_encrypted' => ['method' => $method->method, 'beneficiary_name' => $method->beneficiary_name,
                    'country_code' => $method->country_code, 'details' => $method->details_encrypted]]);
        }
    }

    public function isCurrent(Payout $payout): bool
    {
        if (! $payout->payout_method_id || ! $payout->destination_encrypted) {
            return false;
        }
        $method = PublisherPayoutMethod::query()->whereKey($payout->payout_method_id)
            ->where('publisher_account_id', $payout->publisher_account_id)->where('status', 'active')->first();
        $destination = $payout->destination_encrypted;

        return $method && isset($destination['method'], $destination['beneficiary_name'], $destination['country_code'], $destination['details'])
            && $destination['method'] === $method->method
            && $destination['beneficiary_name'] === $method->beneficiary_name
            && $destination['country_code'] === $method->country_code
            && $destination['details'] == $method->details_encrypted;
    }
}
