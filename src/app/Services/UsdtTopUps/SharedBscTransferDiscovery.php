<?php

namespace App\Services\UsdtTopUps;

use App\Services\Bsc\BscChainFacts;
use App\Services\Bsc\BscRpcException;
use App\Services\Bsc\BscTokenAmount;
use App\Services\Bsc\BscTokenTransferReader;
use App\Services\Bsc\BscTransferLogRpcClientInterface;
use App\Services\Bsc\BscVerificationRpcClientInterface;

/** Finds lookup hints only. Receipt inspection and Owner approval remain separate. */
final class SharedBscTransferDiscovery
{
    public function __construct(
        private readonly BscVerificationRpcClientInterface $rpc,
        private readonly BscTokenTransferReader $reader,
        private readonly BscTokenAmount $amounts,
    ) {}

    public function find(array $snapshot, int $payableMicro): array
    {
        $stopAt = hrtime(true) + 15_000_000_000;
        if (! $this->rpc instanceof BscTransferLogRpcClientInterface) {
            throw new BscRpcException('BSC transfer discovery is unavailable.');
        }
        $head = BscChainFacts::block($this->rpc->blockByNumber('finalized'));
        if ($head === null) {
            throw new BscRpcException('BSC finalized block is unavailable.');
        }
        $starts = $snapshot['starts_at_epoch'];
        $expires = $snapshot['expires_at_epoch'];
        if ($head['timestamp'] < $starts) {
            return [];
        }
        $first = max(0, $head['number'] - 20_000);
        if ($first > 0 && $this->timestamp($first, $stopAt) >= $starts) {
            throw new BscRpcException('BSC transfer discovery window exceeds its scan bound.');
        }
        $from = $this->firstBlockAt($first, $head['number'], $starts, $stopAt);
        $to = $head['timestamp'] <= $expires
            ? $head['number']
            : $this->firstBlockAt($from, $head['number'], $expires + 1, $stopAt) - 1;
        $contract = $snapshot['token_contract'];
        $receiver = $snapshot['receiver_address'];
        $units = $this->amounts->expectedTokenUnits($payableMicro, $snapshot['token_decimals']);
        $chunkSize = max(1, min(1_000, (int) config('services.bsc.log_scan_chunk_blocks', 1_000)));
        $matches = [];
        for ($block = $from; $block <= $to; $block += $chunkSize) {
            $this->checkTime($stopAt);
            $last = min($block + $chunkSize - 1, $to);
            $logs = $this->rpc->transferLogs($contract, $receiver, $block, $last);
            foreach ($this->reader->inspectTransferLogs($logs, $contract, $receiver, $units)->exactTransfers as $transfer) {
                if ($transfer->blockNumber >= $block && $transfer->blockNumber <= $last) {
                    $matches[$transfer->txHash] = true;
                }
            }
            if (count($matches) > 1) {
                break;
            }
        }

        return array_keys($matches);
    }

    private function firstBlockAt(int $low, int $high, int $timestamp, int $stopAt): int
    {
        while ($low < $high) {
            $mid = $low + intdiv($high - $low, 2);
            if ($this->timestamp($mid, $stopAt) < $timestamp) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }

    private function timestamp(int $number, int $stopAt): int
    {
        $this->checkTime($stopAt);
        $block = BscChainFacts::block($this->rpc->blockByNumber($number));
        if ($block === null || $block['number'] !== $number) {
            throw new BscRpcException('BSC scan block is unavailable.');
        }

        return $block['timestamp'];
    }

    private function checkTime(int $stopAt): void
    {
        if (hrtime(true) >= $stopAt) {
            throw new BscRpcException('BSC transfer discovery exceeded its time budget.');
        }
    }
}
