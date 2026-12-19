<?php

namespace App\Services\Telegram;

final class TelegramTopUpSupport
{
    public function __construct(
        private readonly TelegramSupportContact $contact,
        private readonly TelegramLocale $locale,
        private readonly TelegramUiIcons $icons,
    ) {}

    /** @return array<string, string>|null */
    public function button(string $locale, string $reference, int $amount): ?array
    {
        $url = $this->contact->resolve()['url'];
        if ($url === '') {
            return null;
        }

        if (preg_match('~\Ahttps://(?:t\.me/(?:[a-z][a-z0-9_]*|\+[0-9]+)|wa\.me/[0-9]+)/?\z~iD', $url) === 1) {
            $draft = $this->locale->translateLocale($locale, 'balance.topup.support_draft', [
                'reference' => $reference,
                'amount' => $this->locale->idr($amount),
            ]);
            $url .= '?text='.rawurlencode($draft);
        }

        return [
            ...$this->icons->apply('menu.support', $this->locale->translateLocale($locale, 'balance.topup.support_button'), preserveFallbackOnRejection: true),
            'url' => $url,
            'style' => 'primary',
        ];
    }
}
