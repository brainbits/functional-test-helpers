<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Schema\Strategy;

use function array_diff;
use function array_keys;
use function count;
use function Safe\preg_match;

/**
 * Helps the strategies that cache executed schema statements across tests.
 *
 * @internal
 */
final class SchemaStatements
{
    // a name, with quoted parts that may contain spaces: foo, `foo bar`, "foo"."bar"
    private const string NAME = '((?:`[^`]*`|"[^"]*"|[^\s(`"])+)';

    private const array TABLE_PATTERNS = [
        '/^CREATE TABLE (?:IF NOT EXISTS )?' . self::NAME . '/i',
        '/^CREATE (?:\w+ )?INDEX (?:IF NOT EXISTS )?' . self::NAME . ' ON ' . self::NAME . '/i',
        '/^ALTER TABLE ' . self::NAME . '/i',
    ];

    /**
     * True if a table of the new statements was already created with a different definition,
     * e.g. because another test class defines the same table with more columns, or without one of its
     * indexes or foreign keys. Statements that only add to the table are no conflict, they are executed later.
     *
     * @param array<string, mixed> $executedStatements executed SQL statements as keys
     * @param list<string>         $newStatements
     */
    public static function hasConflictingTables(array $executedStatements, array $newStatements): bool
    {
        $executedByTable = self::groupByTable(array_keys($executedStatements));

        foreach (self::groupByTable($newStatements) as $table => $statements) {
            if (array_diff($executedByTable[$table] ?? [], $statements) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $statements
     *
     * @return array<string, list<string>> the statements that create a table, its indexes and its foreign keys
     */
    private static function groupByTable(array $statements): array
    {
        $grouped = [];
        foreach ($statements as $statement) {
            $table = self::table($statement);
            if ($table === null) {
                continue;
            }

            $grouped[$table][] = $statement;
        }

        return $grouped;
    }

    private static function table(string $statement): string|null
    {
        foreach (self::TABLE_PATTERNS as $pattern) {
            $matches = [];
            if (preg_match($pattern, $statement, $matches)) {
                // the table is the last name of the pattern
                return $matches[count($matches) - 1];
            }
        }

        return null;
    }
}
