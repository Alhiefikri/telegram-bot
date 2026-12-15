<?php

namespace App\Models;

use App\Services\UsdtBalance\UsdtMicroAmount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class AgentBalanceProposal extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    public function credential(): BelongsTo
    {
        return $this->belongsTo(AgentBalanceCredential::class);
    }

    public function preview(): BelongsTo
    {
        return $this->belongsTo(BalanceAdjustmentRequest::class, 'preview_id');
    }

    public function decimalAmount(): string
    {
        return $this->currency === 'USDT' ? UsdtMicroAmount::formatUnits($this->amount) : (string) $this->amount;
    }

    protected static function booted(): void
    {
        self::updating(function (self $proposal): void {
            if ($proposal->getRawOriginal('preview_id') !== null || $proposal->preview_id === null
                || array_diff(array_keys($proposal->getDirty()), ['preview_id']) !== []) {
                throw new LogicException('Agent balance proposals may only be linked to one preview.');
            }
        });
        self::deleting(fn () => throw new LogicException('Agent balance proposal history is immutable.'));
    }
}
