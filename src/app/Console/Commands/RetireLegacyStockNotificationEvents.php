<?php

namespace App\Console\Commands;

use App\Enums\TelegramOutboundEffectType;
use App\Models\StockNotificationRecipient;
use App\Services\Telegram\TelegramOutboundEffectContractReport;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use JsonException;

final class RetireLegacyStockNotificationEvents extends Command
{
    private const FROM = '2026-08-01 00:00:00';

    // Leave a margin before the first stock ledger writer in this historical rollout.
    private const BEFORE = '2026-08-17 00:00:00';

    private const MAX_BYTES = 65536;

    protected $signature = 'telegram:retire-legacy-stock-events
        {manifest : Local copy of the independently reviewed legacy evidence manifest}
        {--sha256= : Independently verified SHA-256 of the manifest file}
        {--apply : Permanently mark the reviewed events against replay; deletes nothing}';

    protected $description = 'Preview or seal legacy stock events listed in a reviewed evidence manifest';

    public function handle(): int
    {
        $path = $this->argument('manifest');
        $digest = $this->option('sha256');
        if (! is_string($digest) || ! preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
            $this->error('Supply the independently verified manifest SHA-256.');

            return self::INVALID;
        }
        $contents = is_file($path) ? @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1) : false;
        if ($contents === false || strlen($contents) > self::MAX_BYTES) {
            $this->error('Manifest must be a readable local file of at most 64 KiB.');

            return self::INVALID;
        }
        if (! hash_equals($digest, hash('sha256', $contents))) {
            $this->error('Manifest checksum mismatch.');

            return self::INVALID;
        }
        try {
            $manifest = json_decode($contents, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $manifest = null;
        }
        $entries = is_array($manifest) ? $this->entries($manifest) : [];
        if ($entries === []) {
            $this->error('Invalid legacy stock evidence manifest.');

            return self::INVALID;
        }

        try {
            $results = DB::transaction(fn () => $this->review($entries, $digest, (bool) $this->option('apply')));
        } catch (QueryException $exception) {
            if (! in_array((string) $exception->getCode(), ['55P03', '57014'], true)) {
                throw $exception;
            }
            $this->warn('Legacy stock review timed out; no events were marked.');

            return self::FAILURE;
        }

        foreach ($results as $id => $status) {
            $this->line("event={$id} status={$status}");
        }
        if (in_array('protected', $results, true)) {
            $this->warn('Manifest evidence changed or does not qualify; no events were marked.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function entries(array $manifest): array
    {
        $date = ['required', 'date_format:Y-m-d H:i:s'];
        $data = Validator::make($manifest, [
            'schema' => 'required|in:stock-legacy-retirement-evidence-preview/v1',
            'mode' => 'required|in:preview_only',
            'scope.legacy_before_exclusive' => $date,
            'scope.event_ids' => 'required|array|list|min:1|max:13',
            'scope.event_ids.*' => 'required|integer|min:1|distinct',
            'events' => 'required|array|list|min:1|max:13',
            'events.*.event_id' => 'required|integer|min:1|distinct',
            'events.*.movement_id' => 'required|integer|min:1|distinct',
            'events.*.created_at' => $date,
            'events.*.snapshot_at' => $date,
            'events.*.preview_status' => 'required|in:candidate_for_legacy_review',
            'events.*.recipients' => 'required|array|list|size:2',
            'events.*.recipients.*.recipient_row_id' => 'required|integer|min:1|distinct',
            'events.*.recipients.*.created_at' => $date,
            'events.*.recipients.*.updated_at' => $date,
            'events.*.recipients.*.sent_at' => $date,
        ]);
        if ($data->fails() || ($manifest['authorizes_apply'] ?? null) !== false
            || $manifest['scope']['legacy_before_exclusive'] !== self::BEFORE
            || $manifest['scope']['event_ids'] !== array_column($manifest['events'], 'event_id')) {
            return [];
        }

        return $data->validated()['events'];
    }

    private function review(array $entries, string $digest, bool $apply): array
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '250ms'");
            DB::statement("SET LOCAL statement_timeout = '2s'");
        }
        $ids = array_column($entries, 'event_id');
        $events = DB::table('stock_notification_events')->whereIn('id', $ids)->orderBy('id');
        $events = ($apply ? $events->lockForUpdate() : $events)->get(['id', 'inventory_movement_id', 'created_at', 'recipients_snapshotted_at', 'retired_at', 'retirement_manifest_sha256'])->keyBy('id');
        $legacyClaims = array_intersect(
            TelegramOutboundEffectContractReport::LEGACY_CLAIM_COLUMNS['stock_notification_recipients'],
            Schema::getColumnListing('stock_notification_recipients'),
        );
        $results = [];
        foreach ($entries as $entry) {
            $id = $entry['event_id'];
            $event = $events->get($id);
            $results[$id] = match (true) {
                $event === null => 'protected',
                $event->retired_at !== null => $event->retirement_manifest_sha256 === $digest ? 'already_retired' : 'protected',
                $this->matchesEvidence($event, $entry, $legacyClaims, $apply) => 'eligible',
                default => 'protected',
            };
        }
        $eligible = array_keys($results, 'eligible', true);
        if ($apply && $eligible !== [] && ! in_array('protected', $results, true)) {
            $now = now();
            DB::table('stock_notification_events')->whereIn('id', $eligible)->update([
                'retired_at' => $now,
                'retirement_manifest_sha256' => $digest,
                'updated_at' => $now,
            ]);
            foreach ($eligible as $id) {
                $results[$id] = 'retired';
            }
        }

        return $results;
    }

    private function matchesEvidence(object $event, array $entry, array $legacyClaims, bool $apply): bool
    {
        if ((int) $event->inventory_movement_id !== (int) $entry['movement_id']
            || $event->created_at !== $entry['created_at'] || $event->created_at < self::FROM
            || $event->recipients_snapshotted_at !== $entry['snapshot_at']
            || $event->recipients_snapshotted_at < $event->created_at || $event->recipients_snapshotted_at >= self::BEFORE) {
            return false;
        }

        $query = DB::table('stock_notification_recipients')->where('stock_notification_event_id', $event->id)->orderBy('id')->limit(3);
        $rows = ($apply ? $query->lockForUpdate() : $query)->get(['id', 'created_at', 'updated_at', 'sent_at', 'terminal_failed_at', ...$legacyClaims]);
        if ($rows->count() !== count($entry['recipients'])) {
            return false;
        }
        foreach ($rows as $index => $row) {
            $expected = $entry['recipients'][$index];
            if ((int) $row->id !== (int) $expected['recipient_row_id']
                || Arr::only((array) $row, ['created_at', 'sent_at', 'updated_at']) != Arr::only($expected, ['created_at', 'sent_at', 'updated_at'])
                || $row->created_at < $event->created_at || $row->sent_at < $row->created_at
                || $row->updated_at < $row->sent_at || $row->updated_at >= self::BEFORE
                || $row->terminal_failed_at !== null) {
                return false;
            }
            foreach ($legacyClaims as $column) {
                if ($row->{$column} !== null) {
                    return false;
                }
            }
        }

        return DB::table('telegram_outbound_effects')
            ->where('source_type', StockNotificationRecipient::class)
            ->where('effect_type', TelegramOutboundEffectType::StockNotificationRecipient->value)
            ->whereIn('source_id', $rows->pluck('id')->map(static fn ($id) => (string) $id))
            ->doesntExist();
    }
}
