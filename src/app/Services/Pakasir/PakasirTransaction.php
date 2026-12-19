<?php

namespace App\Services\Pakasir;

use App\Services\MoneyReceipts\ProviderPaymentTimestamp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

class PakasirTransaction
{
    public function __construct(private readonly array $payload) {}

    public static function fromCallbackPayload(array $payload): self
    {
        return new self($payload);
    }

    public static function fromPayload(array $payload): ?self
    {
        $transaction = Arr::get($payload, 'transaction', Arr::get($payload, 'data', $payload));

        if (is_array($transaction) && isset($transaction['transaction']) && is_array($transaction['transaction'])) {
            $transaction = $transaction['transaction'];
        }

        return is_array($transaction) ? new self($transaction) : null;
    }

    public function project(): mixed
    {
        return Arr::get($this->payload, 'project');
    }

    public function amount(): ?int
    {
        return PakasirInteger::parsePositive(Arr::get($this->payload, 'amount'));
    }

    public function orderId(): mixed
    {
        return Arr::get($this->payload, 'order_id');
    }

    public function status(): mixed
    {
        return Arr::get($this->payload, 'status');
    }

    public function paymentMethod(): ?string
    {
        $value = Arr::get($this->payload, 'payment_method');

        return is_string($value) && trim($value) !== '' ? strtolower($value) : null;
    }

    public function expiresAt(): ?CarbonImmutable
    {
        return ProviderPaymentTimestamp::parse(Arr::get($this->payload, 'expired_at'));
    }

    public function completedAt(): ?CarbonImmutable
    {
        return ProviderPaymentTimestamp::parse(Arr::get($this->payload, 'completed_at'));
    }

    public function isCompleted(): bool
    {
        return strcasecmp((string) $this->status(), 'completed') === 0;
    }
}
