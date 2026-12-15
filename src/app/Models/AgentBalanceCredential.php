<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Hidden(['token_digest'])]
final class AgentBalanceCredential extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && now()->lt($this->expires_at);
    }

    protected static function booted(): void
    {
        self::updating(function (self $credential): void {
            if ($credential->getRawOriginal('revoked_at') !== null || $credential->revoked_at === null
                || $credential->revoked_by_user_id === null
                || array_diff(array_keys($credential->getDirty()), ['revoked_at', 'revoked_by_user_id']) !== []) {
                throw new LogicException('Agent balance credentials may only be revoked once.');
            }
        });
        self::deleting(fn () => throw new LogicException('Agent balance credential history is immutable.'));
    }
}
