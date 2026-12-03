<?php

namespace App\Services\Telegram;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class TelegramOutboundRecoveryPage
{
    private const CURSOR_TTL_SECONDS = 86_400;

    /**
     * Load one bounded keyset page. A volatile cursor is only a fairness hint;
     * losing it after a Redis restart cannot lose or authorize an effect.
     *
     * @param  Builder<Model>  $query
     * @return Collection<int, Model>
     */
    public function load(string $facet, Builder $query, int $limit): Collection
    {
        $keyColumn = $query->getModel()->getQualifiedKeyName();

        return $this->loadPage(
            $facet,
            fn (mixed $cursor): Collection => $this->afterCursor(
                (clone $query)->reorder($keyColumn), $keyColumn, $cursor, $limit,
            ),
            $limit,
        );
    }

    /**
     * Process a bounded page before acknowledging its cursor. The consumer
     * owns its transaction; an enclosing transaction must commit as well.
     *
     * @param  Builder<Model>  $query
     * @param  callable(Collection<int, Model>): void  $consume
     */
    public function process(string $facet, Builder $query, int $limit, callable $consume): void
    {
        $keyColumn = $query->getModel()->getQualifiedKeyName();
        $this->loadPage(
            $facet,
            fn (mixed $cursor): Collection => $this->afterCursor(
                (clone $query)->reorder($keyColumn), $keyColumn, $cursor, $limit,
            ),
            $limit,
            $consume,
        );
    }

    /**
     * Limit each disjoint family before merging so a page does not sort the
     * entire ready backlog. The cursor must apply inside every family limit.
     *
     * @param  non-empty-list<Builder<Model>>  $queries
     * @return Collection<int, Model>
     */
    public function loadUnion(string $facet, array $queries, int $limit): Collection
    {
        if ($queries === []) {
            throw new InvalidArgumentException('Recovery union requires at least one family.');
        }

        return $this->loadPage($facet, function (mixed $cursor) use ($queries, $limit): Collection {
            $union = null;
            foreach ($queries as $query) {
                $keyColumn = $query->getModel()->getQualifiedKeyName();
                $branch = (clone $query)->reorder($keyColumn)
                    ->when($cursor !== null, fn (Builder $query): Builder => $query->where($keyColumn, '>', $cursor))
                    ->limit($limit);
                if ($union === null) {
                    $union = $branch;
                } else {
                    $union->unionAll($branch);
                }
            }

            return $queries[0]->getModel()->newQuery()
                ->fromSub($union, $queries[0]->getModel()->getTable())
                ->orderBy($queries[0]->getModel()->getQualifiedKeyName())
                ->limit($limit)
                ->get();
        }, $limit);
    }

    /**
     * @param  callable(mixed): Collection<int, Model>  $load
     * @param  callable(Collection<int, Model>): void|null  $consume
     * @return Collection<int, Model>
     */
    private function loadPage(string $facet, callable $load, int $limit, ?callable $consume = null): Collection
    {
        if ($limit < 1 || preg_match('/\A[a-z0-9_-]+\z/', $facet) !== 1) {
            throw new InvalidArgumentException('Recovery page requires a safe facet name and positive limit.');
        }

        $cursorKey = 'telegram:recover-outbound:cursor:'.$facet;
        $cursor = Cache::get($cursorKey);

        $page = $load($cursor);
        if ($page->isEmpty() && $cursor !== null) {
            $page = $load(null);
        }

        if ($consume !== null) {
            $consume($page);
        }
        $acknowledge = function () use ($cursorKey, $page, $limit): void {
            if ($page->count() < $limit) {
                Cache::forget($cursorKey);
            } elseif ($page->isNotEmpty()) {
                Cache::put($cursorKey, (string) $page->last()->getKey(), self::CURSOR_TTL_SECONDS);
            }
        };
        if ($consume === null) {
            $acknowledge();
        } else {
            DB::afterCommit($acknowledge);
        }

        return $page;
    }

    /**
     * @param  Builder<Model>  $query
     * @return Collection<int, Model>
     */
    private function afterCursor(Builder $query, string $keyColumn, mixed $cursor, int $limit): Collection
    {
        return $query
            ->when($cursor !== null, fn (Builder $query): Builder => $query->where($keyColumn, '>', $cursor))
            ->limit($limit)
            ->get();
    }
}
