<?php

declare(strict_types=1);

namespace Brainbits\FunctionalTestHelpers\Tests\Schema\Strategy;

use Brainbits\FunctionalTestHelpers\Schema\Strategy\SchemaStatements;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_fill_keys;

#[CoversClass(SchemaStatements::class)]
final class SchemaStatementsTest extends TestCase
{
    private const string ITEM = 'CREATE TABLE item (id INT NOT NULL, name VARCHAR(255) NOT NULL, owner INT NOT NULL)';
    private const string OWNER = 'CREATE TABLE owner (id INT NOT NULL, PRIMARY KEY (id))';
    private const string INDEX = 'CREATE UNIQUE INDEX uniq_name ON item (name)';
    private const string FOREIGN_KEY = 'ALTER TABLE item ADD CONSTRAINT fk FOREIGN KEY (owner) REFERENCES owner (id)';

    /** @return iterable<string, array{list<string>, list<string>, bool}> */
    public static function provideStatements(): iterable
    {
        yield 'nothing executed' => [[], [self::ITEM, self::INDEX], false];
        yield 'same statements' => [[self::ITEM, self::INDEX], [self::ITEM, self::INDEX], false];
        yield 'same statements in another order' => [
            [self::OWNER, self::ITEM, self::FOREIGN_KEY, self::INDEX],
            [self::ITEM, self::INDEX, self::OWNER, self::FOREIGN_KEY],
            false,
        ];

        yield 'new table' => [[self::OWNER], [self::OWNER, self::ITEM, self::INDEX, self::FOREIGN_KEY], false];
        yield 'table of another test class' => [[self::OWNER, self::ITEM, self::INDEX], [self::OWNER], false];
        yield 'changed columns' => [[self::ITEM], ['CREATE TABLE item (id INT NOT NULL)'], true];
        yield 'index removed' => [[self::ITEM, self::INDEX], [self::ITEM], true];
        yield 'index added' => [[self::ITEM], [self::ITEM, self::INDEX], false];
        yield 'index changed' => [
            [self::ITEM, self::INDEX],
            [self::ITEM, 'CREATE UNIQUE INDEX uniq_name ON item (name, owner)'],
            true,
        ];

        yield 'regular index removed' => [[self::ITEM, 'CREATE INDEX idx_name ON item (name)'], [self::ITEM], true];
        yield 'foreign key removed' => [[self::OWNER, self::ITEM, self::FOREIGN_KEY], [self::OWNER, self::ITEM], true];
        yield 'foreign key added' => [[self::OWNER, self::ITEM], [self::OWNER, self::ITEM, self::FOREIGN_KEY], false];
        yield 'quoted names with spaces' => [
            ['CREATE TABLE `my table` (id INT NOT NULL)', 'CREATE INDEX `my idx` ON `my table` (id)'],
            ['CREATE TABLE `my other` (id INT NOT NULL)'],
            false,
        ];

        yield 'index removed from a table with a quoted name' => [
            ['CREATE TABLE "my table" (id INT NOT NULL)', 'CREATE INDEX "my idx" ON "my table" (id)'],
            ['CREATE TABLE "my table" (id INT NOT NULL)'],
            true,
        ];

        yield 'foreign key removed from a qualified table' => [
            [
                'CREATE TABLE `db`.`item` (id INT NOT NULL)',
                'ALTER TABLE `db`.`item` ADD CONSTRAINT fk FOREIGN KEY (id) REFERENCES owner (id)',
            ],
            ['CREATE TABLE `db`.`item` (id INT NOT NULL)'],
            true,
        ];

        yield 'index of another table' => [
            [self::OWNER, self::ITEM, self::INDEX],
            [self::OWNER, 'CREATE TABLE other (id INT NOT NULL)', 'CREATE INDEX idx_id ON other (id)'],
            false,
        ];
    }

    /**
     * @param list<string> $executedStatements
     * @param list<string> $newStatements
     */
    #[DataProvider('provideStatements')]
    public function testHasConflictingTables(array $executedStatements, array $newStatements, bool $expected): void
    {
        $executedStatements = array_fill_keys($executedStatements, 0);

        $this->assertSame($expected, SchemaStatements::hasConflictingTables($executedStatements, $newStatements));
    }
}
