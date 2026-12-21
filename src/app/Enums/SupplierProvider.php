<?php

namespace App\Enums;

enum SupplierProvider: string
{
    case ProdSeller = 'prodseller';
    case Akunding = 'akunding';
    case CSxStore = 'csxstore';
    case Arrs = 'arrs';
    case Warzone = 'warzone';
    case AiVault = 'aivault';
    case NyStore = 'nystore';
    case ToolOrax = 'toolorax';
    case Canboso = 'canboso';
    case Nastele = 'nastele';
    case MiraiApi = 'miraiapi';
    case MwApi = 'mwapi';

    public function baseUrl(): string
    {
        return match ($this) {
            self::Akunding => 'https://akunding.shop/api',
            self::ProdSeller => 'https://prodseller.com/v1',
            self::CSxStore => 'https://api.cssx.store/api/v1',
            self::Arrs => 'https://arrsnetworkzone.in/api/v1',
            self::Warzone => 'https://api.warzoneshop.in/api/v1',
            self::AiVault => 'https://reseller.aivaulthub.store/api/v1',
            self::NyStore => 'https://nystoreofficial.shop/api/v1',
            self::ToolOrax => 'https://toolorax.shop/shop-api/v1',
            self::Canboso => 'https://canboso.com/api/v2/telegram-buyer',
            self::Nastele => 'https://nastele.online/api/partner',
            self::MiraiApi => 'https://api.miraiapi.com/api/reseller/v1',
            self::MwApi => 'https://telebot.mwapi.dev/api/reseller',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Akunding => 'Akunding',
            self::ProdSeller => 'ProdSeller',
            self::CSxStore => 'CSxStore',
            self::Arrs => 'ARRS',
            self::Warzone => 'Warzone',
            self::AiVault => 'AI Vault Hub',
            self::NyStore => 'NyStore Official',
            self::ToolOrax => 'ToolOraX (ShopBot)',
            self::Canboso => 'Canboso',
            self::Nastele => 'Nastele',
            self::MiraiApi => 'MiraiAPI',
            self::MwApi => 'MWAPI Reseller',
        };
    }

    public function supportsIdempotency(): bool
    {
        return in_array($this, [self::ProdSeller, self::AiVault, self::NyStore, self::Canboso, self::MiraiApi, self::Akunding], true);
    }

    public function maxOrderQuantity(): int
    {
        return match ($this) {
            self::Akunding => 1_000,
            self::MwApi => 50,
            default => 10_000,
        };
    }

    public function defaultCurrency(): string
    {
        return match ($this) {
            self::ProdSeller, self::Akunding, self::MwApi => 'USDT',
            self::Nastele, self::MiraiApi => 'VND',
            default => 'USD',
        };
    }

    public function requiresCurrencyConfirmation(): bool
    {
        return in_array($this, [self::Arrs, self::Warzone], true);
    }
}
