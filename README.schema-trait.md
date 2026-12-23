# brainbits Functional Test Helpers

## Schema Trait

To use the schema helper, provide a SchemaBuilder and a DataBuilder implementation, which will handle schema and data creation, and use it in a custom FunctionalTestCase.

The schema trait needs `doctrine/dbal` 4.5 or newer.

```php
// MySchemaBuilder.php

use Brainbits\FunctionalTestHelpers\Schema\SchemaBuilder;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;

final class MySchemaBuilder implements SchemaBuilder
{
    private Schema $schema;

    private function __construct()
    {
        $this->schema = new Schema();
    }

    public static function create(): self
    {
        return new self();
    }

    public function user(): self
    {
        if ($this->schema->hasTable('user')) {
            return $this;
        }

        $this->schema = $this->schema->edit()
            ->addTable(
                Table::editor()
                    ->setUnquotedName('user')
                    ->setColumns(
                        Column::editor()->setUnquotedName('id')->setTypeName('integer')->create(),
                        Column::editor()->setUnquotedName('username')->setTypeName('string')->setLength(255)->create(),
                        Column::editor()->setUnquotedName('email')->setTypeName('string')->setLength(255)->create(),
                        Column::editor()->setUnquotedName('roles')->setTypeName('string')->setLength(255)->create(),
                    )
                    ->addPrimaryKeyConstraint(
                        PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create(),
                    )
                    ->create(),
            )
            ->create();

        return $this;
    }

    public function getSchema(): Schema
    {
        return $this->schema;
    }
}
```

```php
// MyDataBuilder.php

use Brainbits\FunctionalTestHelpers\Schema\DataBuilder;
use Brainbits\FunctionalTestHelpers\Schema\SchemaBuilder;

final class MyDataBuilder implements DataBuilder
{
    private MySchemaBuilder $schemaBuilder;
    /** @var mixed[] */
    private array $data;

    private function __construct(MySchemaBuilder $schemaBuilder)
    {
        $this->schemaBuilder = $schemaBuilder;
        $this->data = [];
    }

    public static function create(SchemaBuilder $schemaBuilder): self
    {
        return new self($schemaBuilder);
    }

    /**
     * @param mixed[] $roles
     */
    public function user(int $id, string $username, string $email, array $roles = []): self
    {
        $this->schemaBuilder->user();

        $this->data['user'][] = [
            'id' => $id,
            'username' => $username,
            'email' => $email,
            'roles' => $roles ? serialize($roles) : '',
        ];

        return $this;
    }

    /**
     * @return mixed[]
     */
    public function getData(): array
    {
        return $this->data;
    }
}
```

```php
// FunctionalTestCase.php

use Brainbits\FunctionalTestHelpers\Schema\SchemaTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

abstract class FunctionalTestCase extends WebTestCase
{
    use SchemaTrait;

    final protected function setUp(): void
    {
        parent::setUp();

        $schemaBuilder = MySchemaBuilder::create();
        $dataBuilder = MyDataBuilder::create($schemaBuilder);

        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        assert($connection instanceof Connection);

        $this->fixtureFromConnection(
            $connection,
            $schemaBuilder,
            $dataBuilder,
            function (MyDataBuilder $data): void {
                $this->buildData($data);
            },
        );
    }

    abstract protected function buildData(MyDataBuilder $data): void;
}
```

In your test, implement the `buildData()` method. The database and test data will be created before each test.
`fixtureFromNewConnection()` creates an SQLite in-memory connection instead and returns it.


```php
// MyTest.php

final class MyTest extends FunctionalTestCase
{
    public function testGet(): void
    {
        $response = $this->request(
            $this->build('GET', '/my/endpoint')
        );
        
        self::assertSame(200, $response->getStatusCode());
    }
    
    protected function buildData(MyDataBuilder $data): void
    {
        $data->user(1, 'foo', 'foo@baz.com', ['ROLE_USER']);
        $data->user(2, 'bar', 'bar@baz.com', ['ROLE_SUPER_ADMIN']);
    }
}    
```

## Schema strategies

The strategy is detected from the connection: SQLite in memory, or SQLite file or MySQL. The latter two
each come with and without the DAMA doctrine-test-bundle. If the detection doesn't fit your setup, force a strategy with
the `SCHEMA_STRATEGY` environment variable: `sqlite-memory`, `sqlite-file`, `sqlite-file-dama`,
`mysql` or `mysql-dama`.

The tables are created once and reused by the following tests. If a test class defines a table differently than
the one before (other columns, or without one of its indexes or foreign keys), the schema is built again. On
SQLite this also replaces a table that was changed outside of the SchemaBuilder, e.g. by an index a test has added.
A changed table is kept if SQLite can't drop it, e.g. in a transaction while rows of other tables reference it.

With MySQL and DAMA, set up the fixture before the test writes anything: MySQL commits on schema changes, so the
fixture rolls back the transaction of DAMA first, and with it everything the test wrote until then. The same happens
to the rows of a first fixture, if a test sets up a second one. On MySQL 8.0.16 or newer this triggers a PHP warning,
if the database user may read `performance_schema.data_locks`. The warning is triggered in this library, which is not
part of your `<source>`, so PHPUnit only shows it with `restrictWarnings="false"`. If `failOnWarning="true"` is set as
well, it fails the test run.

## Assertions

```php
$this->assertTableRowCount(2, 'user');
$this->assertTableContains('user', ['username' => 'foo', 'deleted_at' => null]);
```

Both use the connection of the last `fixtureFromConnection()` / `fixtureFromNewConnection()` call.
