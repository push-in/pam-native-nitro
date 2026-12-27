<?php

declare(strict_types=1);

namespace Pam\Nitro\Tests;

use Pam\Native\Disposable;
use Pam\Native\Modules\NativeModules;
use Pam\Nitro\Batch;
use Pam\Nitro\Internal\InvalidationTracker;
use Pam\Nitro\Model;
use Pam\Nitro\Nitro;
use Pam\Nitro\Schema\SchemaReconciler;
use Pam\Nitro\Sync\DeltaApplier;
use Pam\Nitro\Tests\Fixtures\Message;
use Pam\Nitro\Tests\Fixtures\MessageType;
use Pam\Nitro\Tests\Fixtures\Post;
use Pam\Nitro\Tests\Support\SqliteTransport;
use Pam\Nitro\Watch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LiveQueryTest extends TestCase
{
    private SqliteTransport $native;

    /** @var list<Watch> */
    private array $watches = [];

    protected function setUp(): void
    {
        Nitro::boot('nitro-test.db');
        SchemaReconciler::forget();
        $this->native = new SqliteTransport();
        NativeModules::useTransport($this->native);
        DeltaApplier::prepare([Message::class, Post::class], static function (): void {
        });
        $this->native->forgetCalls();
    }

    protected function tearDown(): void
    {
        foreach ($this->watches as $watch) {
            $watch->dispose();
        }
        self::assertSame(0, InvalidationTracker::observers());
        NativeModules::useTransport(null);
        Nitro::onFailure(null);
        SchemaReconciler::forget();
    }

    public function testDeliversTheRowsNowAndAfterASaveToTheSameTableOnly(): void
    {
        $deliveries = [];
        $watch = $this->watch(Message::query()->where('chat_id', 'c1')->orderBy('id'), $deliveries);

        self::assertInstanceOf(Disposable::class, $watch);
        self::assertSame([[]], $deliveries);
        self::assertSame(1, $this->runs());

        self::message('m1')->save();
        self::assertSame([[], ['m1']], $deliveries);
        self::assertSame(2, $this->runs());

        $post = new Post();
        $post->id = 'p1';
        $post->body = 'other table';
        $post->save();
        Nitro::connection()->execute('UPDATE "posts" SET "body" = ?', ['again']);
        self::assertSame(2, $this->runs(), 'writes to another table must not run the query');

        self::message('m1')->delete();
        self::assertSame([[], ['m1'], []], $deliveries);
    }

    public function testAHundredSavesInOneBatchRunTheQueryOnceAndARollbackNever(): void
    {
        $deliveries = [];
        $this->watch(Message::query()->limit(1_000), $deliveries);
        $this->native->forgetCalls();

        Nitro::batch(static function (Batch $batch): void {
            for ($index = 0; $index < 100; ++$index) {
                $batch->save(self::message(sprintf('m%03d', $index)));
            }
        });
        self::assertSame(1, $this->runs());
        self::assertCount(100, $deliveries[1] ?? []);

        $this->native->forgetCalls();
        $this->native->fault = static fn (string $method): ?string => $method === 'transaction' ? 'disk I/O error' : null;
        $failures = [];
        Nitro::batch(
            static function (Batch $batch): void {
                for ($index = 0; $index < 100; ++$index) {
                    $batch->save(self::message(sprintf('n%03d', $index)));
                }
            },
            failure: static function (string $message) use (&$failures): void {
                $failures[] = $message;
            },
        );
        self::assertSame(['disk I/O error'], $failures);
        self::assertSame(0, $this->runs(), 'a rolled back transaction must not run the query');
        self::assertCount(2, $deliveries);
    }

    public function testAStagedTransactionLargerThanOnePayloadRunsTheQueryOnceAfterTheCommit(): void
    {
        $deliveries = [];
        $this->watch(Message::query()->where('chat_id', 'big')->limit(1), $deliveries);
        $this->native->forgetCalls();

        $models = [];
        for ($index = 0; $index < 3_000; ++$index) {
            $message = self::message(sprintf('b%04d', $index), 'big');
            $message->body = str_repeat('x', 400);
            $models[] = $message;
        }
        Nitro::replaceMany(Message::class, $models, ['chat_id' => 'big']);

        self::assertGreaterThan(1, count(array_filter(
            $this->native->methods(),
            static fn (string $method): bool => $method === 'transaction',
        )), 'the write must be staged across several native calls');
        self::assertSame(1, $this->runs());
        self::assertSame([[], ['b0000']], $deliveries);
    }

    public function testUnrecognizedRawSqlRefreshesEveryLiveQueryOfTheConnection(): void
    {
        $messages = [];
        $posts = [];
        $this->watch(Message::query(), $messages);
        $this->watch(Post::query(), $posts);
        $this->native->forgetCalls();

        Nitro::connection()->execute('PRAGMA user_version = 7');
        self::assertSame(2, $this->runs());

        $this->native->forgetCalls();
        Nitro::connection()->execute(
            'WITH "fresh" ("id") AS (SELECT ?) INSERT INTO "messages" ("id", "chat_id", "body", "type", "created_at", "pending", "preview") '
            .'SELECT "id", ?, ?, 1, 1, 0, ? FROM "fresh"',
            ['m9', 'c1', 'body', 'p'],
        );
        self::assertSame(2, $this->runs());
        self::assertSame([[], ['m9']], $messages);
        self::assertSame([[]], $posts, 'an identical result is not delivered again');
    }

    public function testRawSqlOnTheConnectionRefreshesTheTableItWrites(): void
    {
        $deliveries = [];
        $this->watch(Message::query()->orderBy('id'), $deliveries);

        Nitro::connection()->executeMany(
            'insert or replace into Messages ("id", "chat_id", "body", "type", "created_at", "pending", "preview") '
            .'values (?, ?, ?, 1, 1, 0, ?)',
            [['r1', 'c1', 'a', 'p'], ['r2', 'c1', 'b', 'p']],
        );
        Nitro::connection()->execute('UPDATE OR IGNORE main."messages" SET "body" = ? WHERE "id" = ?', ['z', 'r1']);

        self::assertSame([[], ['r1', 'r2'], ['r1', 'r2']], $deliveries, 'the body change is delivered');
        self::assertSame(3, $this->runs());
    }

    public function testSyncDeltasAndOutboxWritesReachLiveQueries(): void
    {
        $deliveries = [];
        $this->watch(Message::query()->orderBy('id'), $deliveries);

        DeltaApplier::apply('messages', Message::class, [self::message('d1'), self::message('d2')], [], 'cursor-1');
        DeltaApplier::apply('messages', Message::class, [], ['d1'], 'cursor-2');

        self::assertSame([[], ['d1', 'd2'], ['d2']], $deliveries);
    }

    public function testDisposeStopsRunsAndReleasesTheObserver(): void
    {
        $deliveries = [];
        $watch = $this->watch(Message::query(), $deliveries);
        self::assertSame(1, InvalidationTracker::observers('nitro-test.db'));

        $watch->dispose();
        $watch->dispose();
        self::assertTrue($watch->disposed());
        self::assertSame(0, InvalidationTracker::observers());
        $this->native->forgetCalls();

        self::message('m1')->save();
        self::assertSame(0, $this->runs());
        self::assertSame([[]], $deliveries);
    }

    public function testDisposeDuringARunDropsItsResult(): void
    {
        $this->native->deferred = true;
        $deliveries = [];
        $watch = $this->watch(Message::query(), $deliveries);
        $watch->dispose();

        self::assertSame(1, $this->native->release());
        self::assertSame([], $deliveries);
        self::assertSame(0, InvalidationTracker::observers());
    }

    public function testAWatchMayDisposeItselfOrAnotherFromItsCallback(): void
    {
        $first = [];
        $this->watches[] = Message::query()->watch(function (array $models) use (&$first): void {
            $first[] = count($models);
            if ($models !== []) {
                foreach ($this->watches as $watch) {
                    $watch->dispose();
                }
            }
        });
        $second = [];
        $this->watch(Message::query(), $second);

        self::message('m1')->save();
        self::message('m2')->save();

        self::assertSame([0, 1], $first);
        self::assertSame([[]], $second);
        self::assertSame(0, InvalidationTracker::observers());
    }

    public function testIdenticalResultsDoNotCallBack(): void
    {
        $deliveries = [];
        $this->watch(Message::query()->where('chat_id', 'c1'), $deliveries);
        self::message('m1')->save();
        $this->native->forgetCalls();

        self::message('m1')->save();
        self::message('other', 'c2')->save();

        self::assertSame(2, $this->runs());
        self::assertSame([[], ['m1']], $deliveries);
    }

    public function testWritesCommittedDuringARunQueueExactlyOneMoreRun(): void
    {
        $this->native->deferred = true;
        $deliveries = [];
        $this->watch(Message::query()->orderBy('id')->limit(1_000), $deliveries);
        for ($index = 0; $index < 100; ++$index) {
            self::message(sprintf('m%03d', $index))->save();
        }
        $this->native->release();

        // The first run, then one for the first save; the 99 saves that
        // commit while it is in flight queue a single last run.
        self::assertSame(3, $this->runs());
        self::assertSame([0, 100], array_map(count(...), $deliveries));
    }

    public function testAFailedRunReachesTheFailureCallbackAndTheWatchKeepsWorking(): void
    {
        $failures = [];
        $deliveries = [];
        $queries = 0;
        $this->native->fault = static function (string $method) use (&$queries): ?string {
            return $method === 'query' && ++$queries === 1 ? 'database is locked' : null;
        };
        $watch = Message::query()->watch(
            static function (array $models) use (&$deliveries): void {
                $deliveries[] = self::ids($models);
            },
            static function (string $message) use (&$failures): void {
                $failures[] = $message;
            },
        );
        $this->watches[] = $watch;
        self::assertSame(['database is locked'], $failures);

        self::message('m1')->save();
        self::assertSame([['m1']], $deliveries);
    }

    public function testAFailureWithoutCallbackGoesToTheGlobalHandler(): void
    {
        $reported = [];
        Nitro::onFailure(static function (string $message) use (&$reported): void {
            $reported[] = $message;
        });
        $this->native->fault = static fn (string $method): ?string => $method === 'query' ? 'no such table' : null;

        $this->watches[] = Message::query()->watch(static function (): void {
            self::fail('a failed run must not deliver rows');
        });

        self::assertSame(['no such table'], $reported);
    }

    public function testChildrenRelationsWatchOnlyTheirChildren(): void
    {
        $post = new Post();
        $post->id = 'c1';
        $post->body = 'chat';
        $deliveries = [];
        $watch = $post->messages->watch(static function (array $models) use (&$deliveries): void {
            $deliveries[] = self::ids($models);
        });
        $this->watches[] = $watch;

        self::message('m1', 'c1')->save();
        self::message('m2', 'c2')->save();

        self::assertSame([[], ['m1']], $deliveries);
    }

    public function testAThousandWritesWithTenLiveQueriesCostTenRuns(): void
    {
        $deliveries = [];
        for ($index = 0; $index < 10; ++$index) {
            $this->watch(Message::query()->where('chat_id', 'c'.$index)->limit(1_000), $deliveries);
        }
        $this->native->forgetCalls();

        Nitro::batch(static function (Batch $batch): void {
            for ($index = 0; $index < 1_000; ++$index) {
                $batch->save(self::message(sprintf('m%04d', $index), 'c'.($index % 10)));
            }
        });

        self::assertSame(10, $this->runs());
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function statements(): iterable
    {
        yield 'nitro upsert' => ['INSERT OR REPLACE INTO "messages" ("id") VALUES (?)', 'messages'];
        yield 'replace' => ['REPLACE INTO messages (id) VALUES (?)', 'messages'];
        yield 'insert column list' => ["insert into chat_rooms(id) values (1)", 'chat_rooms'];
        yield 'update or' => ["UPDATE OR ROLLBACK `My``Table` SET a = 1", 'my`table'];
        yield 'delete' => ["\n  DELETE FROM [Messages] WHERE id = ?", 'messages'];
        yield 'schema qualified' => ['DELETE FROM main."a""b" WHERE 1', 'a"b'];
        yield 'create table' => ['CREATE TABLE IF NOT EXISTS "posts" ("id" TEXT)', 'posts'];
        yield 'alter table' => ['ALTER TABLE "posts" ADD COLUMN "x" TEXT', 'posts'];
        yield 'drop table' => ['DROP TABLE IF EXISTS posts', 'posts'];
        yield 'create index' => ['CREATE UNIQUE INDEX IF NOT EXISTS "idx" ON "posts" ("id")', 'posts'];
        yield 'trailing semicolon' => ['DELETE FROM posts;  ', 'posts'];
        yield 'two statements' => ['DELETE FROM posts; DELETE FROM messages', null];
        yield 'cte' => ['WITH x AS (SELECT 1) DELETE FROM posts', null];
        yield 'leading comment' => ['-- cleanup' . "\n" . 'DELETE FROM posts', null];
        yield 'pragma' => ['PRAGMA user_version = 2', null];
        yield 'trigger' => ['CREATE TRIGGER t AFTER INSERT ON posts BEGIN DELETE FROM messages; END', null];
        yield 'drop index' => ['DROP INDEX idx', null];
    }

    #[DataProvider('statements')]
    public function testReadsTheWrittenTableFromTheSql(string $sql, ?string $table): void
    {
        self::assertSame($table, InvalidationTracker::table($sql));
    }

    private function runs(): int
    {
        return count(array_filter(
            $this->native->calls,
            static fn (array $call): bool => $call['method'] === 'query',
        ));
    }

    /** @param list<list<string>> $deliveries */
    private function watch(\Pam\Nitro\Query $query, array &$deliveries): Watch
    {
        $watch = $query->watch(static function (array $models) use (&$deliveries): void {
            $deliveries[] = self::ids($models);
        });

        return $this->watches[] = $watch;
    }

    /**
     * @param list<Model> $models
     * @return list<string>
     */
    private static function ids(array $models): array
    {
        return array_map(static fn (Model $model): string => (string) $model->attributes()['id'], $models);
    }

    private static function message(string $id, string $chat = 'c1'): Message
    {
        $message = new Message();
        $message->id = $id;
        $message->chatId = $chat;
        $message->body = 'hello';
        $message->type = MessageType::Text;
        $message->createdAt = 1;
        $message->pending = false;

        return $message;
    }
}
