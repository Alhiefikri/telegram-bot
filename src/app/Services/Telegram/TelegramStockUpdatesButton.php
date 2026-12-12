<?php

namespace App\Services\Telegram;

use App\Models\Customer;
use App\Models\StoreChannelSetting;

final class TelegramStockUpdatesButton
{
    public function __construct(private TelegramLocale $locale, private TelegramUiIcons $uiIcons) {}

    /** @return array{text: string, icon_custom_emoji_id?: string, _icon_fallback?: string, url: string, style: string}|null */
    public function make(Customer $customer, ?StoreChannelSetting $setting = null): ?array
    {
        $setting ??= StoreChannelSetting::current();
        if ($setting->log_group_activated_at === null || $setting->log_group_link === null) {
            return null;
        }

        return [
            ...$this->uiIcons->apply('menu.stock_updates', $this->locale->translate($customer, 'menu.stock_updates'), preserveFallbackOnRejection: true),
            'url' => $setting->log_group_link,
            'style' => 'primary',
        ];
    }
}
