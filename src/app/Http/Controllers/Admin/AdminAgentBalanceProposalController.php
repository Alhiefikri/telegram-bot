<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\BalanceAdjustmentRejected;
use App\Http\Controllers\Controller;
use App\Models\AgentBalanceCredential;
use App\Models\AgentBalanceProposal;
use App\Models\BalanceAdjustmentRequest;
use App\Models\User;
use App\Services\Admin\BalanceAdjustmentDashboardReadiness;
use App\Services\AuditLogger;
use App\Services\StoreBalance\BalanceAdjustmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class AdminAgentBalanceProposalController extends Controller
{
    private const INDEX = 'admin.store-balance.agent-proposals.index';

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        return view('admin.store-balance.agent-proposals', [
            'proposals' => AgentBalanceProposal::query()
                ->with(['credential:id,label,revoked_at', 'preview:id,state,expires_at'])
                ->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate(20, cursorName: 'proposals'),
            'credentials' => AgentBalanceCredential::query()->select(['id', 'label', 'expires_at', 'revoked_at'])
                ->orderByDesc('id')->cursorPaginate(10, cursorName: 'credentials'),
        ]);
    }

    public function issue(Request $request): Response
    {
        $input = $request->validate([
            'label' => ['required', 'string', 'max:80', 'not_regex:/[\x00-\x1F\x7F]/u'],
            'lifetime_hours' => ['required', 'integer', 'in:1,24,168,720'],
        ]);
        $token = 'abp_'.bin2hex(random_bytes(32));
        $digest = hash('sha256', $token);
        $credential = DB::transaction(function () use ($request, $input, $digest): AgentBalanceCredential {
            $owner = $this->freshOwner($request);
            $issuedAt = now()->toImmutable();
            $credential = new AgentBalanceCredential;
            $credential->forceFill([
                'label' => $input['label'], 'token_digest' => $digest, 'issued_by_user_id' => $owner->id,
                'created_at' => $issuedAt, 'expires_at' => $issuedAt->addHours((int) $input['lifetime_hours']),
            ])->save();
            $this->audit->logWithResolvedContext('balance.agent_credential.issued', $credential,
                new: ['label' => $credential->label, 'expires_at' => $credential->expires_at->toIso8601String()], user: $owner, ip: $request->ip());

            return $credential;
        }, 5);

        return response()->view('admin.store-balance.agent-credential-issued', compact('token', 'credential'))
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function revoke(Request $request, string $credential): RedirectResponse
    {
        DB::transaction(function () use ($request, $credential): void {
            $owner = $this->freshOwner($request);
            $record = AgentBalanceCredential::query()->lockForUpdate()->findOrFail($credential);
            if ($record->revoked_at === null) {
                $record->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $owner->id])->save();
                $this->audit->logWithResolvedContext('balance.agent_credential.revoked', $record, user: $owner, ip: $request->ip());
            }
        }, 5);

        return redirect()->route(self::INDEX)->with('status', 'Token agen dicabut. Agen tidak dapat mengirim usulan baru, dan usulan yang belum memiliki preview tidak dapat dibuka.');
    }

    public function preview(Request $request, string $proposal, BalanceAdjustmentDashboardReadiness $readiness, BalanceAdjustmentService $adjustments): RedirectResponse
    {
        abort_unless($readiness->isReady(), 404);
        try {
            $preview = DB::transaction(function () use ($request, $proposal, $adjustments): BalanceAdjustmentRequest {
                $owner = $this->freshOwner($request);
                $record = AgentBalanceProposal::query()->lockForUpdate()->findOrFail($proposal);
                if ($record->preview_id !== null) {
                    $preview = $record->preview;
                    if ($preview->state !== 'pending' || now()->gte($preview->expires_at)
                        || (int) $preview->owner_user_id !== (int) $owner->id
                        || $preview->session_binding !== hash('sha256', $request->session()->getId())
                        || $preview->credential_binding !== hash('sha256', $owner->password)) {
                        throw new BalanceAdjustmentRejected('proposal_preview_unavailable');
                    }

                    return $preview;
                }
                $credential = $record->credential()->sharedLock()->firstOrFail();
                if ($credential->revoked_at !== null) {
                    throw new BalanceAdjustmentRejected('proposal_credential_revoked');
                }

                $preview = $record->operation === 'reversal'
                    ? $adjustments->requestReversal($owner, $record->telegram_id, $record->source_id, $record->reason)
                    : $adjustments->request($owner, $record->telegram_id, $record->decimalAmount(), $record->reason, currency: $record->currency);
                if ($preview->currency !== $record->currency) {
                    throw new BalanceAdjustmentRejected('proposal_currency_mismatch');
                }
                $record->forceFill(['preview_id' => $preview->id])->save();
                $this->audit->logWithResolvedContext('balance.agent_proposal.previewed', $record, new: [
                    'credential_id' => $record->credential_id, 'preview_id' => $preview->id,
                    'version' => $preview->version, 'fingerprint' => $preview->fingerprint,
                ], user: $owner, ip: $request->ip());

                return $preview;
            }, 5);
        } catch (BalanceAdjustmentRejected $error) {
            return redirect()->route(self::INDEX)->withErrors(['proposal' => match ($error->reason) {
                'proposal_preview_unavailable' => 'Preview usulan ini sudah ditutup, kedaluwarsa, atau terikat pada sesi Owner lain. Jika saldo belum berubah, minta agen mengirim usulan baru.',
                'proposal_credential_revoked' => 'Token pengirim sudah dicabut. Gunakan usulan baru dari token yang masih aktif.',
                'proposal_currency_mismatch' => 'Mata uang usulan tidak cocok dengan adjustment asal.',
                'customer_not_registered' => 'Telegram ID pada usulan tidak cocok dengan Customer yang terdaftar.',
                'invalid_original_adjustment' => 'Adjustment asal tidak memenuhi syarat untuk reversal penuh.',
                'original_already_reversed' => 'Adjustment asal sudah pernah dibalik.',
                'reversal_already_open' => 'Sudah ada preview reversal aktif untuk adjustment asal ini.',
                default => 'Preview tidak dapat dibuka. Periksa usulan dan sesi Owner.',
            }]);
        }

        return redirect()->route('admin.store-balance.adjustments.index', [
            'telegram_id' => $preview->telegram_id, 'preview' => $preview->id,
        ]);
    }

    private function freshOwner(Request $request): User
    {
        $owner = User::query()->sharedLock()->findOrFail($request->user()->id);
        abort_unless($owner->role?->canCompensateStoreBalance() === true && $owner->canAccessAdmin(), 403);

        return $owner;
    }
}
