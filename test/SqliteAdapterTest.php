<?php

use ActiveRecord\Column;

// a model on the table that test_omitted_pk_that_is_not_the_rowid_alias_stays_null() creates
class SqliteRowidAliasProbe extends ActiveRecord\Model
{
    public static $table_name = 'rowid_alias_probe';
}

class SqliteAdapterTest extends AdapterTest
{
    public function set_up($connection_name = null)
    {
        parent::set_up('sqlite');
    }

    public function tearDown(): void
    {
        parent::tearDown();

        @unlink(self::InvalidDb);
    }

    public function testConnectToInvalidDatabaseShouldNotCreateDbFile()
    {
        try {
            ActiveRecord\Connection::instance("sqlite://" . self::InvalidDb);
            $this->assertFalse(true);
        } catch (ActiveRecord\DatabaseException $e) {
            $this->assertFalse(file_exists(__DIR__ . "/" . self::InvalidDb));
        }
    }

    public function test_limit_with_null_offset_does_not_contain_offset()
    {
        $ret = [];
        $sql = 'SELECT * FROM authors ORDER BY name ASC';
        $this->conn->query_and_fetch($this->conn->limit($sql, null, 1), function ($row) use (&$ret) {
            $ret[] = $row;
        });

        $this->assert_true(strpos($this->conn->last_query, 'LIMIT 1') !== false);
    }

    public function test_gh34_limit_zero_and_offset_without_limit_sql()
    {
        Author::all(['order' => 'author_id', 'limit' => 0]);
        $this->assert_equals('SELECT * FROM `authors` ORDER BY author_id LIMIT 0', Author::table()->last_sql);

        // SQLite needs a LIMIT before OFFSET; a negative LIMIT means "no upper bound"
        Author::all(['order' => 'author_id', 'offset' => 2]);
        $this->assert_equals('SELECT * FROM `authors` ORDER BY author_id LIMIT -1 OFFSET 2', Author::table()->last_sql);
    }

    public function test_gh183_sqliteadapter_autoincrement()
    {
        // defined in lowercase: id integer not null primary key
        $columns = $this->conn->columns('awesome_people');
        $this->assert_true($columns['id']->auto_increment);

        // defined in uppercase: `amenity_id` INTEGER NOT NULL PRIMARY KEY
        $columns = $this->conn->columns('amenities');
        $this->assert_true($columns['amenity_id']->auto_increment);

        // defined using int: `rm-id` INT NOT NULL
        $columns = $this->conn->columns('`rm-bldg`');
        $this->assert_false($columns['rm-id']->auto_increment);

        // defined using int: id INT NOT NULL PRIMARY KEY is not the rowid alias,
        // so SQLite never fills it (GH #66)
        $columns = $this->conn->columns('hosts');
        $this->assert_false($columns['id']->auto_increment);
    }

    public function test_columns_of_a_missing_table()
    {
        $this->expectException(ActiveRecord\DatabaseException::class);
        $this->conn->columns('no_such_table');
    }

    public function test_auto_increment_only_for_the_rowid_alias()
    {
        // GH #66: SQLite fills a pk only when it is the rowid alias; any other pk holds
        // the value inserted, which the model must keep instead of taking the rowid
        $forms = [
            '(id INTEGER PRIMARY KEY, n TEXT)' => ['id', true],
            '(id integer not null primary key, n TEXT)' => ['id', true],
            '(id INTEGER PRIMARY KEY AUTOINCREMENT, n TEXT)' => ['id', true],
            // a table constraint declared DESC is still the alias, unlike the inline form below
            '(id INTEGER, n TEXT, PRIMARY KEY(id DESC))' => ['id', true],
            '(id INT PRIMARY KEY, n TEXT)' => ['id', false],
            '(id INTEGER PRIMARY KEY DESC, n TEXT)' => ['id', false],
            '(id INTEGER PRIMARY KEY, n TEXT) WITHOUT ROWID' => ['id', false],
            '(a INTEGER, b INTEGER, n TEXT, PRIMARY KEY(a, b))' => ['a', false],
            '(id BIGINT PRIMARY KEY, n TEXT)' => ['id', false],
        ];

        foreach ($forms as $ddl => [$pk, $expected]) {
            $this->conn->query('DROP TABLE IF EXISTS rowid_alias_probe');
            $this->conn->query("CREATE TABLE rowid_alias_probe $ddl");

            try {
                $this->assert_same($expected, $this->conn->columns('rowid_alias_probe')[$pk]->auto_increment, $ddl);
                // backtick-quoted, as Table passes it
                $this->assert_same($expected, $this->conn->columns('`rowid_alias_probe`')[$pk]->auto_increment, "$ddl, quoted");
            } finally {
                $this->conn->query('DROP TABLE rowid_alias_probe');
            }
        }
    }

    public function test_omitted_pk_that_is_not_the_rowid_alias_stays_null()
    {
        // SQLite stores NULL in an omitted nullable INT PRIMARY KEY: the model took the
        // rowid as its id, and a later save() matched no row (GH #66). Now the id stays
        // null, as stored, and the writes are refused like on any record without a pk value (#41)
        $this->conn->query('DROP TABLE IF EXISTS rowid_alias_probe');
        $this->conn->query('CREATE TABLE rowid_alias_probe (id INT PRIMARY KEY, n TEXT)');

        try {
            $probe = SqliteRowidAliasProbe::create(['n' => 'no id']);
            $this->assert_null($probe->id);

            $probe->n = 'renamed';
            $this->assert_exception_message_contains(
                'Cannot update, primary key value is null for: SqliteRowidAliasProbe (id)',
                fn() => $probe->save(),
                ActiveRecord\ActiveRecordException::class
            );
            $this->assert_exception_message_contains(
                'Cannot delete, primary key value is null for: SqliteRowidAliasProbe (id)',
                fn() => $probe->delete(),
                ActiveRecord\ActiveRecordException::class
            );

            $stored = SqliteRowidAliasProbe::first();
            $this->assert_null($stored->id);
            $this->assert_same('no id', $stored->n);
        } finally {
            $this->conn->query('DROP TABLE rowid_alias_probe');
        }
    }

    public function test_boolean_column_introspection()
    {
        $columns = $this->conn->columns('venues');

        $this->assert_equals('boolean', $columns['is_available']->raw_type);
        $this->assert_equals(Column::BOOLEAN, $columns['is_available']->type);
        $this->assert_equals(Column::BOOLEAN, $columns['is_retired']->type);

        // pragma table_info reports the literal default expression text
        // ('true'/'false') — it must cast to native bools (GH-30)
        $this->assert_same(true, $columns['is_available']->default);
        $this->assert_same(false, $columns['is_retired']->default);
    }

    public function test_datetime_to_string()
    {
        $datetime = '2009-01-01 01:01:01';
        $this->assert_equals($datetime, $this->conn->datetime_to_string(date_create($datetime)));
    }

    public function test_date_to_string()
    {
        $datetime = '2009-01-01';
        $this->assert_equals($datetime, $this->conn->date_to_string(date_create($datetime)));
    }

    // not supported
    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function test_connect_with_port() {}

    public function test_query_column_info()
    {
        // sqlite's pragma statements report no rowCount (the base test's
        // assertion), so assert on the actual rows instead
        $names = [];
        $sth = $this->conn->query_column_info('authors');
        while (($row = $sth->fetch())) {
            $names[] = $row['name'];
        }

        $this->assert_true(in_array('author_id', $names));
        $this->assert_true(in_array('name', $names));
    }

    public function test_query_table_info()
    {
        $names = [];
        $sth = $this->conn->query_for_tables();
        while (($row = $sth->fetch())) {
            $names[] = $row['name'];
        }

        $this->assert_true(in_array('authors', $names));
    }

    public function test_gh65_tables_lists_only_tables()
    {
        $this->conn->query('CREATE INDEX idx_authors_name ON authors(name)');
        $this->conn->query('CREATE VIEW authors_view AS SELECT author_id FROM authors');
        $this->conn->query('CREATE TRIGGER authors_trg AFTER INSERT ON authors BEGIN SELECT 1; END');
        try {
            $tables = $this->conn->tables();
        } finally {
            $this->conn->query('DROP TRIGGER authors_trg');
            $this->conn->query('DROP VIEW authors_view');
            $this->conn->query('DROP INDEX idx_authors_name');
        }

        $this->assert_true(in_array('authors', $tables));
        $this->assert_equals([], array_values(array_intersect(
            ['idx_authors_name', 'authors_view', 'authors_trg', 'sqlite_autoindex_venues_1'],
            $tables
        )));
    }

    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function test_i_have_a_default_port() {}

    public function test_max_bind_params_is_conservative()
    {
        $this->assert_equals(999, $this->conn::$MAX_BIND_PARAMS);
    }

    public function test_named_placeholder_params_bind_by_name()
    {
        // regression: the typed-binding override must not break :name params
        $params = [':id' => 1];
        $sth = $this->conn->query('SELECT name FROM authors WHERE author_id = :id', $params);
        $row = $sth->fetch();
        $this->assert_equals('Tito', $row['name']);
    }
}
