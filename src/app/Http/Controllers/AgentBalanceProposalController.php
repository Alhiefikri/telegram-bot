<?php

namespace App\Http\Controllers;

use App\Models\AgentBalanceCredential;
use App\Models\AgentBalanceProposal;
use App\Services\AuditLogger;
use App\Services\UsdtBalance\UsdtMicroAmount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class AgentBalanceProposalController extends Controller
{
    public function __invoke(Request $request, AuditLogger $audit): JsonResponse
    {
        $digest = $this->bearerDigest($request);
        if ($digest === null) {
            return $this->unauthenticated();
        }

        return DB::transaction(function () use ($request, $audit, $digest): JsonResponse {
            // Serialize submissions against revocation and against reuse of the same idempotency key.
            $credential = AgentBalanceCredential::query()->where('token_digest', $digest)->lockForUpdate()->first();
            if ($credential === null || ! $credential->isActive()) {
                return $this->unauthenticated();
            }
            if ($request->headers->has('Origin')) {
                return $this->reply(['error' => ['code' => 'backend_only']], 403);
            }
            if (! $request->isJson()) {
                return $this->reply(['error' => ['code' => 'json_required']], 415);
            }
            if (strlen($request->getContent()) > 8192) {
                return $this->reply(['error' => ['code' => 'payload_too_large']], 413);
            }

            $key = $request->header('Idempotency-Key');
            $payload = $this->payload($request->json()->all());
            if (! is_string($key) || ! Str::isUuid($key) || $payload === null) {
                return $this->reply(['error' => ['code' => 'invalid_proposal']], 422);
            }
            $key = strtolower($key);

            $existing = AgentBalanceProposal::query()->where('credential_id', $credential->id)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                return $existing->only(array_keys($payload)) === $payload
                    ? $this->reply(['proposal_id' => $existing->id], 200)
                    : $this->reply(['error' => ['code' => 'idempotency_conflict']], 409);
            }

            // Resolve the Customer and original adjustment only during Owner review.
            $proposal = new AgentBalanceProposal;
            $proposal->forceFill($payload + [
                'id' => (string) Str::uuid(), 'credential_id' => $credential->id,
                'idempotency_key' => $key, 'created_at' => now(),
            ])->save();
            $audit->logWithResolvedContext('balance.agent_proposal.submitted', $proposal,
                new: ['credential_id' => $credential->id, 'idempotency_key' => $key], ip: $request->ip());

            return $this->reply(['proposal_id' => $proposal->id], 201);
        }, 5);
    }

    private function bearerDigest(Request $request): ?string
    {
        $authorization = $request->header('Authorization');
        $request->headers->remove('Authorization');
        $request->server->remove('HTTP_AUTHORIZATION');
        $request->server->remove('REDIRECT_HTTP_AUTHORIZATION');

        return is_string($authorization) && preg_match('/\A(?i:Bearer) (abp_[a-f0-9]{64})\z/', $authorization, $parts) === 1
            ? hash('sha256', $parts[1])
            : null;
    }

    private function payload(array $input): ?array
    {
        $operation = $input['operation'] ?? null;
        $telegramId = $input['telegram_id'] ?? null;
        $currency = $input['currency'] ?? null;
        $reason = $input['reason'] ?? null;
        if (! in_array($operation, ['credit', 'reversal'], true)
            || array_diff(array_keys($input), ['operation', 'telegram_id', 'currency', 'reason', $operation === 'credit' ? 'amount' : 'source_id']) !== []
            || ! is_string($telegramId) || ! $this->isPositiveInteger($telegramId)
            || ! in_array($currency, ['IDR', 'USDT'], true)
            || ! is_string($reason) || $reason === '' || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/u', $reason) !== 0) {
            return null;
        }

        $amount = null;
        $sourceId = null;
        if ($operation === 'reversal') {
            $sourceId = $input['source_id'] ?? null;
            if (! is_string($sourceId) || ! Str::isUuid($sourceId)) {
                return null;
            }
            $sourceId = strtolower($sourceId);
        } else {
            $amount = $this->creditAmount($input['amount'] ?? null, $currency);
            if ($amount === null) {
                return null;
            }
        }

        return ['operation' => $operation, 'telegram_id' => $telegramId, 'currency' => $currency,
            'amount' => $amount, 'source_id' => $sourceId, 'reason' => $reason];
    }

    private function creditAmount(mixed $amount, string $currency): ?int
    {
        if (! is_string($amount)) {
            return null;
        }
        if ($currency === 'IDR') {
            return $this->isPositiveInteger($amount) ? (int) $amount : null;
        }
        if (preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?\z/', $amount) !== 1) {
            return null;
        }
        try {
            return UsdtMicroAmount::fromDecimalString($amount)->units() ?: null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function isPositiveInteger(string $value): bool
    {
        $max = (string) PHP_INT_MAX;

        return preg_match('/\A[1-9][0-9]{0,18}\z/', $value) === 1
            && (strlen($value) < strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) <= 0));
    }

    private function unauthenticated(): JsonResponse
    {
        return $this->reply(['error' => ['code' => 'unauthenticated']], 401)->header('WWW-Authenticate', 'Bearer');
    }

    private function reply(array $payload, int $status): JsonResponse
    {
        return response()->json($payload, $status, ['Cache-Control' => 'no-store, private']);
    }
}
