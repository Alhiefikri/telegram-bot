<?php

namespace App\Console\Commands;

use App\Enums\CustomerUsdtFundingReservationOutcome;
use App\Exceptions\CustomerUsdtFundingReservationConflict;
use App\Models\Customer;
use App\Services\UsdtFunding\CustomerUsdtFundingRelease;
use App\Services\UsdtFunding\CustomerUsdtFundingReservationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Timed release of confirmed USDT funding targets that never settled.
 *
 * A submitted proof gets a bounded verification window, even when no worker
 * currently holds a lease. Release itself moves no money.
 */
final class ReleaseExpiredUsdtFunding extends Command
{
    protected $signature = 'usdt-funding:release-expired
        {--limit=25 : Maximum reservations to release (1-100).}
        {--grace-minutes=0 : Minutes after the payment deadline before a target may be released (0-1440).}
        {--json : Print the sanitized result as JSON.}';

    protected $description = 'Release expired unpaid USDT funding targets so the Customer can start a new top-up without moving money.';

    public function handle(CustomerUsdtFundingReservationService $reservations): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 100) {
            $this->error('Limit must be an integer between 1 and 100.');

            return self::FAILURE;
        }
        $grace = filter_var($this->option('grace-minutes'), FILTER_VALIDATE_INT);
        if ($grace === false || $grace < 0 || $grace > 1440) {
            $this->error('Grace minutes must be an integer between 0 and 1440.');

            return self::FAILURE;
        }

        $rows = DB::table('customer_usdt_funding_reservations as reservations')
            ->join('customer_usdt_top_ups as targets', 'targets.reservation_id', '=', 'reservations.id')
            ->leftJoin('customer_usdt_top_up_settlement_work as work', 'work.top_up_id', '=', 'targets.id')
            ->whereIn('reservations.state', ['reserved', 'expired_unresolved'])
            ->where('reservations.expires_at', '<=', now()->subMinutes($grace))
            ->where(fn ($query) => $query->whereNull('work.lease_until')->orWhere('work.lease_until', '<=', now()))
            ->where(fn ($query) => $query
                ->where('reservations.expires_at', '<=', now()->subMinutes(CustomerUsdtFundingReservationService::PENDING_LOOKUP_GRACE_MINUTES))
                ->orWhere(fn ($withoutLookup) => $withoutLookup
                    ->where(fn ($target) => $target->whereNull('targets.payment_snapshot->detect_unique_amount')
                        ->orWhere('targets.payment_snapshot->detect_unique_amount', false))
                    ->whereNotExists(fn ($inbox) => $inbox->selectRaw('1')
                        ->from('customer_usdt_top_up_inbox as inbox')
                        ->whereColumn('inbox.top_up_id', 'targets.id')
                        ->where('inbox.state', 'pending'))))
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('customer_usdt_top_up_resolutions as resolutions')
                ->whereColumn('resolutions.top_up_id', 'targets.id'))
            ->orderBy('reservations.expires_at')
            ->orderBy('reservations.id')
            ->limit($limit)
            ->get(['reservations.id as reservation_id', 'reservations.customer_id', 'targets.id as top_up_id']);

        $released = 0;
        $replayed = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $customer = Customer::query()->find($row->customer_id);
            if ($customer === null) {
                $skipped++;

                continue;
            }

            try {
                $result = $reservations->releaseExpiredUnpaid(
                    $customer,
                    (int) $row->reservation_id,
                    CustomerUsdtFundingRelease::expiredUnpaid(
                        'expiry-sweep:'.$row->top_up_id,
                        'usdt-funding:release-expired',
                    ),
                );
            } catch (CustomerUsdtFundingReservationConflict) {
                $skipped++;

                continue;
            } catch (Throwable $exception) {
                report($exception);
                $skipped++;

                continue;
            }

            match ($result->outcome) {
                CustomerUsdtFundingReservationOutcome::Released => $released++,
                CustomerUsdtFundingReservationOutcome::Replayed => $replayed++,
                default => $skipped++,
            };
        }

        $report = [
            'scanned' => $rows->count(),
            'released' => $released,
            'replayed' => $replayed,
            'skipped' => $skipped,
            'grace_minutes' => $grace,
        ];
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf(
                'Released %d expired unpaid target(s); %d skipped.',
                $released + $replayed,
                $skipped,
            ));
        }

        return self::SUCCESS;
    }
}
