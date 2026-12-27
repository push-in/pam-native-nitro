<?php

declare(strict_types=1);

namespace Pam\Nitro\Relations;

use Closure;
use Pam\Nitro\Model;
use Pam\Nitro\Query;
use Pam\Nitro\Schema\ModelSchema;
use Pam\Nitro\Watch;

final readonly class ChildrenRelation
{
    /** @param class-string<Model> $related */
    public function __construct(
        private Model $parent,
        private string $related,
        private string $foreignKey,
    ) {
    }

    /** @param Closure(list<Model>): void $callback */
    public function get(Closure $callback): int
    {
        return $this->query()->get($callback);
    }

    /**
     * Live list of the children, see {@see Query::watch()}.
     *
     * @param Closure(list<Model>): void $callback
     * @param Closure(string): void|null $failure
     */
    public function watch(Closure $callback, ?Closure $failure = null): Watch
    {
        return $this->query()->watch($callback, $failure);
    }

    private function query(): Query
    {
        $primary = ModelSchema::for($this->parent::class)->primary->property;

        return $this->related::query()->where($this->foreignKey, $this->parent->{$primary});
    }
}
