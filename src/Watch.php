<?php

declare(strict_types=1);

namespace Pam\Nitro;

use Closure;
use Pam\Native\Disposable;
use Pam\Nitro\Internal\InvalidationTracker;
use Pam\Nitro\Schema\ModelSchema;
use Throwable;

/**
 * A live query: runs once, then again after every committed Nitro write to
 * the model's table, and calls back only when the rows changed.
 *
 * At most one run is in flight; writes that commit during a run queue exactly
 * one more run after it. Writes to other tables, rolled back transactions and
 * results identical to the previous one (same rows, same order) never call
 * back. Created by {@see Query::watch()}; stop it with dispose(), or hand it
 * to Component::own() so it stops on unmount.
 */
final class Watch implements Disposable
{
    private readonly string $sql;
    /** @var list<string|int|float|bool|null> */
    private readonly array $arguments;
    /** @var class-string<Model> */
    private readonly string $model;
    private ?int $observer;
    private bool $running = false;
    private bool $stale = false;
    /** @var list<array<string, string|int|float|bool|null>>|null */
    private ?array $rows = null;

    /**
     * @internal Use Query::watch().
     *
     * @param Closure(list<Model>): void $callback
     * @param Closure(string): void $failure
     */
    public function __construct(
        private readonly Connection $connection,
        Query $query,
        private readonly Closure $callback,
        private readonly Closure $failure,
    ) {
        [$this->sql, $this->arguments] = $query->toSql();
        $this->model = $query->model();
        $this->observer = InvalidationTracker::observe(
            $connection->database,
            [ModelSchema::for($this->model)->table],
            $this->refresh(...),
        );
        $this->refresh();
    }

    public function dispose(): void
    {
        if ($this->observer === null) {
            return;
        }
        InvalidationTracker::forget($this->connection->database, $this->observer);
        $this->observer = null;
        $this->rows = null;
    }

    public function disposed(): bool
    {
        return $this->observer === null;
    }

    private function refresh(): void
    {
        if ($this->observer === null) {
            return;
        }
        if ($this->running) {
            $this->stale = true;

            return;
        }
        $this->running = true;
        $this->stale = false;
        $this->connection->query(
            $this->sql,
            $this->arguments,
            $this->received(...),
            $this->failed(...),
        );
    }

    /** @param list<array<string, string|int|float|bool|null>> $rows */
    private function received(array $rows): void
    {
        $this->running = false;
        if ($this->observer === null) {
            return;
        }
        if ($rows !== $this->rows) {
            $model = $this->model;
            try {
                $models = array_map($model::hydrate(...), $rows);
            } catch (Throwable $error) {
                $this->failed('Nitro could not hydrate '.$model.': '.$error->getMessage());

                return;
            }
            $this->rows = $rows;
            ($this->callback)($models);
        }
        $this->again();
    }

    private function failed(string $message): void
    {
        $this->running = false;
        if ($this->observer === null) {
            return;
        }
        ($this->failure)($message);
        $this->again();
    }

    /** Runs once more when a write committed while the last run was in flight. */
    private function again(): void
    {
        if ($this->stale) {
            $this->refresh();
        }
    }
}
