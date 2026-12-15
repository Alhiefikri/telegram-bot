<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\BalanceAdjustmentRejected;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\BalanceAdjustmentDashboardReadiness;
use App\Services\StoreBalance\BalanceAdjustmentService;
use App\Services\StoreBalance\OwnerPasskeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

final class AdminOwnerPasskeyController extends Controller
{
    public function __construct(private readonly OwnerPasskeys $passkeys) {}

    public function index(Request $request): View
    {
        return view('admin.store-balance.owner-passkeys', [
            'credentials' => $this->passkeys->credentials($this->owner($request)),
            'available' => $this->passkeys->available(),
        ]);
    }

    public function enrollmentOptions(Request $request): JsonResponse
    {
        $validator = Validator::make($request->only('label', 'password'), [
            'label' => ['required', 'string', 'max:80', 'regex:/\A[^\p{C}]+\z/u'],
            'password' => ['required', 'string', 'max:1024'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Masukkan nama passkey dan password Owner.'], 422);
        }
        $input = $validator->validated();
        try {
            return response()->json($this->passkeys->enrollmentOptions($this->owner($request), $input['label'], $input['password']));
        } catch (BalanceAdjustmentRejected $exception) {
            return $this->rejected($exception);
        }
    }

    public function enroll(Request $request): JsonResponse
    {
        try {
            $this->passkeys->enroll($this->owner($request), $request->only('id', 'clientDataJSON', 'attestationObject'));
        } catch (BalanceAdjustmentRejected $exception) {
            return $this->rejected($exception);
        }

        $request->session()->flash('status', 'Passkey berhasil didaftarkan.');

        return response()->json(['redirect' => route('admin.owner-passkeys.index', absolute: false)], 201);
    }

    public function destroy(Request $request, int $credential): RedirectResponse
    {
        $back = redirect()->route('admin.owner-passkeys.index');
        $validator = Validator::make($request->only('password'), ['password' => ['required', 'string', 'max:1024']]);
        if ($validator->fails()) {
            return $back->withErrors(['passkey' => 'Masukkan password Owner untuk mencabut passkey.']);
        }
        try {
            $this->passkeys->revoke($this->owner($request), $credential, $validator->validated()['password']);
        } catch (BalanceAdjustmentRejected $exception) {
            abort_if($exception->reason === 'owner_required', 403);

            return $back->withErrors(['passkey' => $this->message($exception->reason)]);
        }

        return $back->with('status', 'Passkey dicabut. Passkey ini tidak dapat digunakan lagi untuk konfirmasi saldo.');
    }

    public function adjustmentOptions(Request $request, string $adjustment, BalanceAdjustmentService $adjustments, BalanceAdjustmentDashboardReadiness $readiness): JsonResponse
    {
        abort_unless($readiness->isReady(), 404);
        $validator = Validator::make($request->only('fingerprint', 'version'), [
            'fingerprint' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Preview tidak valid. Buka kembali preview sebelum konfirmasi.'], 422);
        }
        $input = $validator->validated();
        try {
            $owner = $this->owner($request);
            $preview = $adjustments->passkeyPreview($owner, $adjustment, $input['fingerprint'], (int) $input['version']);

            return response()->json($this->passkeys->adjustmentOptions($owner, $preview));
        } catch (BalanceAdjustmentRejected $exception) {
            return $this->rejected($exception);
        }
    }

    private function owner(Request $request): User
    {
        $owner = $request->attributes->get('adminUser');
        abort_unless($owner instanceof User && $owner->role?->canCompensateStoreBalance() === true, 403);

        return $owner;
    }

    private function rejected(BalanceAdjustmentRejected $exception): JsonResponse
    {
        abort_if($exception->reason === 'owner_required', 403);

        return response()->json(['message' => $this->message($exception->reason)], 422);
    }

    private function message(string $reason): string
    {
        return match ($reason) {
            'invalid_password' => 'Password Owner tidak cocok.',
            'credentials_changed' => 'Password Owner berubah. Ulangi dari awal.',
            'passkey_site_unavailable' => 'Passkey hanya tersedia di alamat resmi dashboard yang aman.',
            'passkey_invalid_attestation' => 'Passkey tidak dapat diverifikasi. Ulangi pemindaian atau pilih perangkat lain.',
            'passkey_duplicate' => 'Passkey ini sudah pernah didaftarkan. Buat passkey baru di pengelola passkey Anda.',
            'passkey_duplicate_label' => 'Gunakan nama lain untuk membedakan kedua passkey.',
            'passkey_slots_full' => 'Dua passkey sudah aktif. Cabut salah satu sebelum menambahkan passkey baru.',
            'passkey_challenge_invalid', 'passkey_challenge_expired' => 'Permintaan passkey tidak valid, sudah dipakai, atau kedaluwarsa. Ulangi dari awal.',
            'passkeys_not_enrolled' => 'Belum ada passkey aktif. Daftarkan passkey di Kelola passkey Owner.',
            default => 'Passkey tidak dapat digunakan untuk permintaan ini. Periksa kembali preview lalu coba lagi.',
        };
    }
}
