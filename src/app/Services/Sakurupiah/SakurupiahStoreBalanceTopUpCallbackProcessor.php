<?php

namespace App\Services\Sakurupiah;

use App\Models\StoreBalanceTopUp;
use App\Services\StoreBalance\StoreBalanceTopUpService;
use App\Support\PaymentProvider;

final class SakurupiahStoreBalanceTopUpCallbackProcessor
{
    public function __construct(private readonly StoreBalanceTopUpService $topUps) {}

    public function processCallback(SakurupiahCallback $callback): bool
    {
        $topUp = StoreBalanceTopUp::query()
            ->where('merchant_ref', $callback->merchantRef)
            ->whereRaw('LOWER(TRIM(provider)) = ?', [PaymentProvider::SAKURUPIAH])
            ->first();
        if ($topUp === null) {
            return false;
        }

        if ($callback->isSuccessful() && $topUp->provider_reference === $callback->trxId) {
            $this->topUps->reconcile($topUp);
        }

        return true;
    }
}
