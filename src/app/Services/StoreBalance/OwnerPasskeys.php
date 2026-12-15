<?php

namespace App\Services\StoreBalance;

use App\Enums\UserRole;
use App\Exceptions\BalanceAdjustmentRejected;
use App\Models\BalanceAdjustmentRequest;
use App\Models\User;
use App\Services\AuditLogger;
use ErrorException;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;
use SodiumException;
use stdClass;
use TypeError;
use ValueError;

final class OwnerPasskeys
{
    private const TTL_SECONDS = 120;

    private const MAX_ACTIVE = 2;

    public function __construct(private readonly AuditLogger $audit) {}

    public function available(): bool
    {
        return $this->canonicalSite() !== null;
    }

    public function credentials(User $actor): Paginator
    {
        $owner = $this->owner($actor);

        return DB::table('owner_passkey_credentials')->where('user_id', $owner->id)
            ->orderByRaw('CASE WHEN revoked_at IS NULL THEN 0 ELSE 1 END')->orderByDesc('id')
            ->simplePaginate(15, ['id', 'label', 'created_at', 'last_used_at', 'revoked_at']);
    }

    public function enrollmentOptions(User $actor, string $label, #[\SensitiveParameter] string $password): stdClass
    {
        [$origin, $rpId] = $this->site();
        $owner = $this->withPassword($actor, $password);
        $credentials = $this->active($owner, $rpId)->get(['label', 'credential_id']);
        $this->ensureEnrollmentSlot($credentials->pluck('label')->all(), $label);
        $webauthn = $this->webauthn($rpId);
        $options = $webauthn->getCreateArgs(
            $this->userHandle($owner, $rpId), 'Owner', 'Owner',
            timeout: self::TTL_SECONDS, requireResidentKey: true, requireUserVerification: true,
            excludeCredentialIds: $credentials->map(fn (stdClass $credential): string => $this->storedCredentialId($credential))->all(),
        );
        unset($options->publicKey->extensions);
        $binding = $this->binding($owner, $origin, 'enrollment');
        $this->issue($owner, $binding, $webauthn, ['label' => $label]);

        return $options;
    }

    public function enroll(User $actor, #[\SensitiveParameter] array $attestation): void
    {
        [$origin, $rpId] = $this->site();
        $owner = $this->owner($actor);
        $client = $this->clientData($attestation);
        $binding = $this->binding($owner, $origin, 'enrollment');
        $context = $this->consume($owner, $binding, $client);
        $label = $context['label'];
        $credentialId = $this->decode($attestation['id'] ?? null, 1364);
        $object = $this->decode($attestation['attestationObject'] ?? null, 16384);
        if ($credentialId === null || $object === null || ! $this->matchesOrigin($client['data'], $origin)) {
            throw new BalanceAdjustmentRejected('passkey_invalid_attestation');
        }
        $webauthn = $this->webauthn($rpId);
        try {
            $credential = $webauthn->processCreate($client['raw'], $object, $client['challenge'], true, true);
        } catch (WebAuthnException|ErrorException|TypeError|ValueError) {
            throw new BalanceAdjustmentRejected('passkey_invalid_attestation');
        }
        if (! hash_equals($credential->credentialId, $credentialId)) {
            throw new BalanceAdjustmentRejected('passkey_invalid_attestation');
        }

        DB::transaction(function () use ($owner, $rpId, $label, $credential, $credentialId): void {
            $this->ownerWithUnchangedPassword($owner);
            $active = $this->active($owner, $rpId);
            $this->ensureEnrollmentSlot($active->pluck('label')->all(), $label);
            if ($active->where('public_key', $credential->credentialPublicKey)->exists()) {
                throw new BalanceAdjustmentRejected('passkey_duplicate');
            }
            $digest = hash('sha256', $credentialId);
            $created = DB::table('owner_passkey_credentials')->insertOrIgnore([
                'user_id' => $owner->id,
                'rp_id' => $rpId,
                'label' => $label,
                'credential_digest' => $digest,
                'credential_id' => $this->encode($credentialId),
                'public_key' => $credential->credentialPublicKey,
                'signature_counter' => $credential->signatureCounter ?? 0,
                'created_at' => now(),
            ]);
            if ($created !== 1) {
                throw new BalanceAdjustmentRejected('passkey_duplicate');
            }
            $id = DB::table('owner_passkey_credentials')->where('credential_digest', $digest)->value('id');
            $this->audit->logWithResolvedContext('balance.adjustment.passkey.enrolled', new: ['credential_record_id' => $id], user: $owner);
        }, 5);
    }

    public function revoke(User $actor, int $credential, #[\SensitiveParameter] string $password): void
    {
        $this->site();
        $owner = $this->withPassword($actor, $password);
        DB::transaction(function () use ($owner, $credential): void {
            $this->ownerWithUnchangedPassword($owner);
            $revoked = DB::table('owner_passkey_credentials')->where('id', $credential)->where('user_id', $owner->id)
                ->whereNull('revoked_at')->update(['revoked_at' => now(), 'credential_id' => null, 'public_key' => null, 'signature_counter' => 0]);
            if ($revoked !== 1) {
                throw new BalanceAdjustmentRejected('passkey_not_found');
            }
            $this->audit->logWithResolvedContext('balance.adjustment.passkey.revoked', new: ['credential_record_id' => $credential], user: $owner);
        }, 5);
    }

    public function adjustmentOptions(User $actor, BalanceAdjustmentRequest $preview): stdClass
    {
        [$origin, $rpId] = $this->site();
        $owner = $this->owner($actor);
        $binding = $this->binding($owner, $origin, 'adjustment', $preview);
        $credentials = $this->active($owner, $rpId)->get(['id', 'credential_id']);
        if ($credentials->isEmpty()) {
            throw new BalanceAdjustmentRejected('passkeys_not_enrolled');
        }
        $webauthn = $this->webauthn($rpId);
        $options = $webauthn->getGetArgs(
            $credentials->map(fn (stdClass $credential): string => $this->storedCredentialId($credential))->all(),
            timeout: self::TTL_SECONDS, allowHybrid: true, requireUserVerification: true,
        );
        $this->issue($owner, $binding, $webauthn, ['credentials' => $credentials->pluck('id')->all()], $preview);

        return $options;
    }

    public function verifyForAdjustment(User $actor, BalanceAdjustmentRequest $preview, #[\SensitiveParameter] array $assertion): bool
    {
        [$origin, $rpId] = $this->site();
        $owner = $this->owner($actor);
        if (RateLimiter::hit('owner-passkey-assertion:'.$owner->id, 60) > 12) {
            throw new BalanceAdjustmentRejected('passkey_rate_limited');
        }
        $binding = $this->binding($owner, $origin, 'adjustment', $preview);
        $client = $this->clientData($assertion);
        $context = $this->consume($owner, $binding, $client);
        if (! $this->matchesOrigin($client['data'], $origin)) {
            throw new BalanceAdjustmentRejected('passkey_challenge_invalid');
        }
        $credentialId = $this->decode($assertion['id'] ?? null, 1364);
        $authenticator = $this->decode($assertion['authenticatorData'] ?? null, 8192);
        $signature = $this->decode($assertion['signature'] ?? null, 2048);
        $handle = $assertion['userHandle'] ?? null;
        if ($credentialId === null || $authenticator === null || $signature === null
            || ($handle !== null && ! hash_equals($this->userHandle($owner, $rpId), $this->decode($handle, 86) ?? ''))) {
            return false;
        }
        $webauthn = $this->webauthn($rpId);

        // The credential lock serializes counter checks with other assertions and revocation.
        return DB::transaction(function () use ($owner, $rpId, $context, $credentialId, $client, $authenticator, $signature, $webauthn): bool {
            $credential = $this->active($owner, $rpId)->whereIn('id', $context['credentials'])
                ->where('credential_digest', hash('sha256', $credentialId))->lockForUpdate()->first();
            if ($credential === null) {
                return false;
            }
            try {
                $webauthn->processGet($client['raw'], $authenticator, $signature, $credential->public_key, $client['challenge'],
                    (int) $credential->signature_counter, true, true);
            } catch (WebAuthnException|SodiumException|ErrorException|TypeError|ValueError) {
                return false;
            }
            DB::table('owner_passkey_credentials')->where('id', $credential->id)->update([
                'signature_counter' => $webauthn->getSignatureCounter() ?? 0,
                'last_used_at' => now(),
            ]);

            return true;
        });
    }

    private function issue(User $owner, string $binding, WebAuthn $webauthn, array $context, ?BalanceAdjustmentRequest $preview = null): void
    {
        $now = now();
        DB::table('owner_passkey_challenges')->where('user_id', $owner->id)->where('expires_at', '<=', $now)->delete();
        $deadline = $now->addSeconds(self::TTL_SECONDS);
        DB::table('owner_passkey_challenges')->insert([
            'digest' => hash('sha256', $webauthn->getChallenge()->getBinaryString()),
            'user_id' => $owner->id,
            'binding' => $binding,
            'context' => json_encode($context, JSON_THROW_ON_ERROR),
            'expires_at' => $preview === null ? $deadline : min($deadline, $preview->expires_at),
        ]);
    }

    private function consume(User $owner, string $binding, #[\SensitiveParameter] array $client): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new BalanceAdjustmentRejected('authentication_requires_independent_transaction');
        }
        $query = DB::table('owner_passkey_challenges')->where('digest', hash('sha256', $client['challenge']))
            ->where('user_id', $owner->id)->where('binding', $binding);
        $context = $query->value('context');
        // A competing reader can see the same row; only one committed DELETE can claim it.
        if ($context === null || $query->where('expires_at', '>', now())->delete() !== 1) {
            throw new BalanceAdjustmentRejected('passkey_challenge_expired');
        }

        return json_decode($context, true, flags: JSON_THROW_ON_ERROR);
    }

    private function clientData(#[\SensitiveParameter] array $response): array
    {
        $raw = $this->decode($response['clientDataJSON'] ?? null, 8192);
        $data = $raw === null ? null : json_decode($raw, false, 8);
        $challenge = $data instanceof stdClass ? $this->decode($data->challenge ?? null, 43) : null;
        if ($challenge === null || strlen($challenge) !== 32) {
            throw new BalanceAdjustmentRejected('passkey_challenge_invalid');
        }

        return ['raw' => $raw, 'data' => $data, 'challenge' => $challenge];
    }

    private function matchesOrigin(stdClass $clientData, string $origin): bool
    {
        // The library accepts origin suffixes; finance only trusts this configured origin.
        return ($clientData->origin ?? null) === $origin
            && (! property_exists($clientData, 'crossOrigin') || $clientData->crossOrigin === false)
            && ! property_exists($clientData, 'topOrigin');
    }

    private function binding(User $owner, string $origin, string $purpose, ?BalanceAdjustmentRequest $preview = null): string
    {
        $session = $this->sessionBinding();
        $password = hash('sha256', $owner->password);
        if ($preview !== null && ((int) $preview->owner_user_id !== (int) $owner->id
            || $preview->session_binding !== $session || $preview->credential_binding !== $password)) {
            throw new BalanceAdjustmentRejected('preview_binding_mismatch');
        }

        return hash('sha256', json_encode([$purpose, $origin, $owner->id, $session, $password,
            $preview?->id, $preview?->fingerprint, $preview?->version], JSON_THROW_ON_ERROR));
    }

    private function sessionBinding(): string
    {
        if (! request()->hasSession() || ! request()->session()->isStarted()) {
            throw new BalanceAdjustmentRejected('authenticated_session_required');
        }

        return hash('sha256', request()->session()->getId());
    }

    private function owner(User $actor, bool $lock = false): User
    {
        $query = User::query()->whereKey($actor->id);
        $owner = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($owner === null || (int) Auth::guard('web')->id() !== (int) $owner->id
            || $owner->role !== UserRole::Owner || ! $owner->canAccessAdmin()) {
            throw new BalanceAdjustmentRejected('owner_required');
        }

        return $owner;
    }

    private function withPassword(User $actor, #[\SensitiveParameter] string $password): User
    {
        $owner = $this->owner($actor);
        if (strlen($password) > 1024 || ! Hash::check($password, $owner->password)) {
            throw new BalanceAdjustmentRejected('invalid_password');
        }

        return $owner;
    }

    private function ownerWithUnchangedPassword(User $owner): void
    {
        if (! hash_equals($owner->password, $this->owner($owner, lock: true)->password)) {
            throw new BalanceAdjustmentRejected('credentials_changed');
        }
    }

    private function active(User $owner, string $rpId): Builder
    {
        return DB::table('owner_passkey_credentials')->where('user_id', $owner->id)->where('rp_id', $rpId)->whereNull('revoked_at');
    }

    private function ensureEnrollmentSlot(array $labels, string $label): void
    {
        $normalized = mb_strtolower($label);
        foreach ($labels as $existing) {
            if ($normalized === mb_strtolower($existing)) {
                throw new BalanceAdjustmentRejected('passkey_duplicate_label');
            }
        }
        if (count($labels) >= self::MAX_ACTIVE) {
            throw new BalanceAdjustmentRejected('passkey_slots_full');
        }
    }

    private function site(): array
    {
        return $this->canonicalSite() ?? throw new BalanceAdjustmentRejected('passkey_site_unavailable');
    }

    private function canonicalSite(): ?array
    {
        $url = config('app.url');
        if (! is_string($url) || preg_match('/[\x00-\x20\\\\]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $rpId = strtolower($parts['host'] ?? '');
        $localhost = $rpId === 'localhost' && app()->environment(['local', 'testing']);
        if (($scheme !== 'https' && ! ($localhost && $scheme === 'http'))
            || (! $localhost && (! str_contains($rpId, '.') || str_ends_with($rpId, '.')
                || filter_var($rpId, FILTER_VALIDATE_IP) !== false
                || filter_var($rpId, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false))
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;
        if ($port === 0) {
            return null;
        }
        $origin = $scheme.'://'.$rpId.($port !== $defaultPort ? ':'.$port : '');

        return request()->getSchemeAndHttpHost() === $origin ? [$origin, $rpId] : null;
    }

    private function webauthn(string $rpId): WebAuthn
    {
        return new WebAuthn((string) config('app.name'), $rpId, ['none'], true);
    }

    private function userHandle(User $owner, string $rpId): string
    {
        return hash('sha256', 'lhie-store-owner-passkeys:'.$rpId.':'.$owner->id, true);
    }

    private function storedCredentialId(stdClass $credential): string
    {
        return $this->decode($credential->credential_id, 1364) ?? throw new BalanceAdjustmentRejected('passkey_credential_unavailable');
    }

    private function decode(mixed $encoded, int $maxLength): ?string
    {
        if (! is_string($encoded) || strlen($encoded) > $maxLength || preg_match('/\A[A-Za-z0-9_-]+\z/D', $encoded) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $raw !== false && $this->encode($raw) === $encoded ? $raw : null;
    }

    private function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}
