<?php

declare(strict_types=1);

namespace Pam\Nitro\Internal;

use Closure;

/**
 * Tracks which tables each committed Nitro write changed, per database, and
 * notifies the live queries that read them (Room's InvalidationTracker and
 * Drift's stream queries work the same way).
 *
 * Only writes that go through Nitro are seen: {@see \Pam\Nitro\Connection}
 * reports every statement after its native call succeeds, so a rolled back
 * transaction notifies nobody and a committed one notifies each observer
 * once. A statement whose target table cannot be read from its SQL
 * invalidates every observer of the database: a live query may run once too
 * often, never show stale rows.
 *
 * @internal
 */
final class InvalidationTracker
{
    /** Quoted ("", ``, []) or bare SQLite identifier, optionally schema-qualified. */
    private const string NAME = '(?:(?:"(?:[^"]|"")+"|`(?:[^`]|``)+`|\[[^\]]+\]|[A-Za-z_][A-Za-z0-9_$]*)\s*\.\s*)?'
        .'("(?:[^"]|"")+"|`(?:[^`]|``)+`|\[[^\]]+\]|[A-Za-z_][A-Za-z0-9_$]*)';

    private const string CONFLICT = '(?:\s+OR\s+(?:ROLLBACK|ABORT|REPLACE|FAIL|IGNORE))?';

    /** @var array<string, array<int, array{tables: list<string>, notify: Closure(): void}>> */
    private static array $observers = [];

    private static int $next = 0;

    private function __construct()
    {
    }

    /**
     * Calls $notify after every committed write to one of $tables.
     *
     * @param list<string> $tables
     * @param Closure(): void $notify
     */
    public static function observe(string $database, array $tables, Closure $notify): int
    {
        $id = ++self::$next;
        self::$observers[$database][$id] = [
            'tables' => array_values(array_unique(array_map(strtolower(...), $tables))),
            'notify' => $notify,
        ];

        return $id;
    }

    public static function forget(string $database, int $id): void
    {
        unset(self::$observers[$database][$id]);
        if ((self::$observers[$database] ?? null) === []) {
            unset(self::$observers[$database]);
        }
    }

    /** Live observers of $database, or of every database when null. */
    public static function observers(?string $database = null): int
    {
        if ($database !== null) {
            return count(self::$observers[$database] ?? []);
        }

        return array_sum(array_map(count(...), self::$observers));
    }

    /**
     * Notifies the observers of the tables written by committed statements.
     *
     * @param list<string> $statements SQL of every statement that committed
     */
    public static function committed(string $database, array $statements): void
    {
        if (!isset(self::$observers[$database])) {
            return;
        }
        $written = [];
        foreach ($statements as $sql) {
            $table = self::table($sql);
            if ($table === null) {
                $written = null;
                break;
            }
            $written[$table] = true;
        }
        $matching = [];
        foreach (self::$observers[$database] as $id => $observer) {
            if ($written === null || array_intersect_key($written, array_flip($observer['tables'])) !== []) {
                $matching[] = $id;
            }
        }
        // A notified live query may dispose itself or others: look each one
        // up again right before notifying it.
        foreach ($matching as $id) {
            self::notifier($database, $id)?->__invoke();
        }
    }

    /** @return (Closure(): void)|null */
    private static function notifier(string $database, int $id): ?Closure
    {
        return self::$observers[$database][$id]['notify'] ?? null;
    }

    /**
     * Lower-case name of the table a write statement changes, or null when the
     * statement is not a recognized INSERT, REPLACE, UPDATE, DELETE or table
     * DDL (CTEs, triggers, PRAGMA, leading comments, several statements, ...).
     */
    public static function table(string $sql): ?string
    {
        if (preg_match('/;\s*\S/', $sql) === 1) {
            return null;
        }
        $patterns = [
            '/^\s*(?:INSERT'.self::CONFLICT.'|REPLACE)\s+INTO\s+'.self::NAME.'/i',
            '/^\s*UPDATE'.self::CONFLICT.'\s+'.self::NAME.'/i',
            '/^\s*DELETE\s+FROM\s+'.self::NAME.'/i',
            '/^\s*(?:CREATE\s+(?:TEMP\s+|TEMPORARY\s+)?TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE|DROP\s+TABLE(?:\s+IF\s+EXISTS)?)\s+'.self::NAME.'/i',
            '/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?'.self::NAME.'\s+ON\s+'.self::NAME.'/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $sql, $match) === 1) {
                return self::unquote($match[count($match) - 1]);
            }
        }

        return null;
    }

    private static function unquote(string $name): string
    {
        $name = match ($name[0]) {
            '"' => str_replace('""', '"', substr($name, 1, -1)),
            '`' => str_replace('``', '`', substr($name, 1, -1)),
            '[' => substr($name, 1, -1),
            default => $name,
        };

        // SQLite matches identifiers case-insensitively for ASCII letters only.
        return strtolower($name);
    }
}
