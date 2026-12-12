<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateStoreChannelRequest;
use App\Models\StoreChannelSetting;
use App\Services\Admin\AdminDashboardRedirector;
use App\Services\Admin\ProductImageOptimizer;
use App\Services\AuditLogger;
use App\Services\StoreChannelSetupVerifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminStoreChannelController extends Controller
{
    public function __invoke(UpdateStoreChannelRequest $request, AuditLogger $auditLogger, AdminDashboardRedirector $redirector, StoreChannelSetupVerifier $verifier, ProductImageOptimizer $images): RedirectResponse
    {
        $user = $request->attributes->get('adminUser');

        $data = $request->validated();
        $current = StoreChannelSetting::current();
        $group = array_key_exists('log_group_chat_id', $data) ? $data['log_group_chat_id'] : $current->log_group_chat_id;
        if ($group !== null && $group !== $current->log_group_chat_id && ! $verifier->canPostToLogGroup($group)) {
            return $redirector->storeChannel()
                ->withErrors(['log_group_chat_id' => 'Bot tidak bisa mengirim ke grup ini. Periksa Chat ID dan izin kirim bot.'], 'storeChannel')
                ->withInput();
        }
        $verifiedGroup = null;
        if (($data['require_log_group_join'] ?? false) && $group !== null && $verifier->canCheckLogMembership($group)) {
            $verifiedGroup = $group;
        }
        $data['channel_username'] = trim((string) ($data['channel_username'] ?? '')) ?: null;
        $data['channel_link'] = trim((string) ($data['channel_link'] ?? '')) ?: null;
        if ($data['channel_link'] !== null) {
            $data['channel_username'] = null;
        }

        $upload = $request->file('wallet_log_banner');
        $banner = $upload === null ? null : $images->storeWalletLogBanner($upload);
        $changeBanner = $banner !== null || $request->boolean('remove_wallet_log_banner');
        $fields = ['channel_username', 'channel_link', 'sales_proof_enabled', 'log_group_chat_id', 'require_log_group_join', 'wallet_log_banner_path'];
        try {
            [$setting, $old] = DB::transaction(function () use ($data, $fields, $changeBanner, $banner, $verifiedGroup): array {
                $setting = StoreChannelSetting::query()
                    ->where('singleton_key', StoreChannelSetting::SINGLETON_KEY)
                    ->lockForUpdate()
                    ->first() ?? new StoreChannelSetting(['singleton_key' => StoreChannelSetting::SINGLETON_KEY]);
                $old = $setting->exists ? $setting->only($fields) : [];
                $changedChannel = $setting->channel_username !== $data['channel_username'] || $setting->channel_link !== $data['channel_link'];
                $setting->channel_username = $data['channel_username'];
                $setting->channel_link = $data['channel_link'];
                $setting->sales_proof_enabled = (bool) ($data['sales_proof_enabled'] ?? false);
                $groupChanged = array_key_exists('log_group_chat_id', $data) && $setting->log_group_chat_id !== $data['log_group_chat_id'];
                if ($groupChanged) {
                    $setting->log_group_chat_id = $data['log_group_chat_id'];
                    $setting->log_group_activated_at = $data['log_group_chat_id'] !== null ? now() : null;
                }
                if ($groupChanged || array_key_exists('log_group_link', $data)) {
                    $link = $data['log_group_link'] ?? null;
                    $setting->log_group_link = $setting->log_group_chat_id === null || ($groupChanged && $link === $setting->log_group_link)
                        ? null
                        : $link;
                }
                if (array_key_exists('require_log_group_join', $data)) {
                    $required = (bool) $data['require_log_group_join'];
                    if ($required && ($setting->log_group_activated_at === null || $setting->log_group_link === null
                        || $verifiedGroup === null || $verifiedGroup !== $setting->log_group_chat_id)) {
                        throw ValidationException::withMessages([
                            'require_log_group_join' => 'Aktifkan Grup Log, isi link untuk pembeli, dan jadikan bot admin grup sebelum mewajibkan pelanggan bergabung.',
                        ])->errorBag('storeChannel')->redirectTo(route('admin.dashboard', ['tab' => 'telegram-channel']));
                    }
                    $setting->require_log_group_join = $required;
                } elseif ($groupChanged || $setting->log_group_link === null) {
                    $setting->require_log_group_join = false;
                }
                if ($changeBanner) {
                    $setting->wallet_log_banner_path = $banner;
                }
                if ($changedChannel) {
                    $setting->telegram_chat_id = null;
                    $setting->last_tested_at = null;
                    $setting->last_test_success = null;
                    $setting->last_test_message_id = null;
                    $setting->last_test_error = null;
                }
                $setting->save();

                return [$setting, $old];
            }, 5);
        } catch (Throwable $exception) {
            $images->deleteManagedImage($banner);

            throw $exception;
        }

        if ($changeBanner) {
            $images->deleteManagedImage($old['wallet_log_banner_path'] ?? null);
        }
        $auditLogger->log('store_channel.updated', $setting, $old, $setting->only($fields), $user, $request->ip());

        return $redirector->storeChannel()->with('status', $setting->log_group_chat_id !== null
            ? 'Pengaturan disimpan. Grup Log aktif.'
            : 'Pengaturan Telegram Channel disimpan. Jalankan Test Channel untuk validasi akses bot.');
    }
}
