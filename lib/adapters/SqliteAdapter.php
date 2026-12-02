<?php

/**
 * @package ActiveRecord
 */

namespace ActiveRecord;

use PDO;

/**
 * Adapter for SQLite.
 *
 * @package ActiveRecord
 * @phpstan-import-type ConnectionInfo from Connection
 */
class SqliteAdapter extends Connection
{
    public static $datetime_format = 'Y-m-d H:i:s';

    // SQLITE_MAX_VARIABLE_NUMBER is 999 before SQLite 3.32.0 and 32766 after,
    // and is not readily queryable via PDO — use the safe lower bound.
    /**
     * @var int
     */
    public static $MAX_BIND_PARAMS = 999;

    /**
     * @param ConnectionInfo $info Parsed connection-url object (see Connection::parse_connection_url())
     */
    protected function __construct($info)
    {
        if (!file_exists($info->host)) {
            throw new DatabaseException("Could not find sqlite db: $info->host");
        }

        $this->connection = new PDO("sqlite:$info->host", null, null, static::$PDO_OPTIONS);
    }

    /**
     * Bind positional params by PHP type so numeric predicates work under
     * SQLite's dynamic typing. The default (PARAM_STR for everything) makes
     * `length(col) = 14` bind `'14'`; SQLite compares INTEGER vs TEXT across
     * storage classes and never matches. MySQL/Postgres coerce and are handled
     * by the base implementation — this override is SQLite-only.
     *
     * Only a 0-indexed list of positional (`?`) params is type-bound; a
     * non-list (named/associative `:name` params) falls back to the base
     * execute() so PDO binds by key, preserving prior behavior.
     *
     * Floats have no dedicated PDO param type; PARAM_STR is correct (SQLite
     * applies REAL affinity to numeric text in arithmetic contexts).
     *
     * Bools become ints here too (see Connection::bind_values) so boolean
     * columns store the same 0/1 integers as the other adapters.
     *
     * @param array<int, mixed> $values Positional bind values
     */
    protected function bind_values(\PDOStatement $sth, array $values): bool
    {
        foreach ($values as &$v) {
            if (is_bool($v)) {
                $v = (int) $v;
            }
        }
        unset($v);

        if (!array_is_list($values)) {
            return $sth->execute($values);
        }

        foreach ($values as $i => $value) {
            $type = match (true) {
                $this->binds_as_integer($value) => PDO::PARAM_INT,
                null === $value                 => PDO::PARAM_NULL,
                default                         => PDO::PARAM_STR,
            };
            $sth->bindValue($i + 1, $value, $type);
        }

        return $sth->execute();
    }

    /**
     * Whether bind_values() binds $value as an integer: an int, and a bool, which it turns into one first. Everything
     * else is bound as text, a float and a numeric string included, or as NULL. Query::to_raw_sql() writes what is bound
     * as an integer bare, and the rest quoted, since SQLite never equals the text '1' to the integer 1, nor an integer
     * expression to a number written as text.
     *
     * @internal Serves bind_values() and Query::to_raw_sql(); not a supported API.
     */
    public function binds_as_integer(mixed $value): bool
    {
        return is_int($value) || is_bool($value);
    }

    /**
     * Never: a column declared DECIMAL or NUMERIC has NUMERIC affinity, which stores a value with a fraction as a REAL (and
     * a whole one as an integer), so there are no exact decimals to read: the aggregates of such a column are floats.
     *
     * @internal Serves the aggregates of Query (AggregateCaster::kind()); not a supported API.
     */
    public function exact_decimals(): bool
    {
        return false;
    }

    public function limit($sql, $offset, $limit)
    {
        $offset = is_null($offset) ? '' : intval($offset) . ',';
        $limit = intval($limit);
        return "$sql LIMIT {$offset}$limit";
    }

    public function offset_without_limit(string $sql, int $offset): string
    {
        // SQLite needs a LIMIT before OFFSET; a negative LIMIT means no upper bound
        return "$sql LIMIT -1 OFFSET $offset";
    }

    public function query_column_info($table)
    {
        return $this->query("pragma table_info($table)");
    }

    /**
     * The three names of a table's rowid.
     *
     * @internal Serves QueryCompiler and Table; not a supported API.
     * @return list<string>
     */
    public function pseudo_columns(): array
    {
        return ['rowid', 'oid', '_rowid_'];
    }

    public function query_for_tables()
    {
        return $this->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\'");
    }

    /**
     * Like Connection::columns(), but auto_increment stays only on the rowid alias, the
     * one pk SQLite fills itself: a single pk column declared exactly INTEGER with no
     * index of its own. A composite pk, an inline `INTEGER PRIMARY KEY DESC` and a
     * WITHOUT ROWID table are backed by an index of origin 'pk': their pk holds the
     * value inserted, which the model keeps after create() (GH #66).
     *
     * @param string $table Name of a table
     * @return array<string, Column> An array of {@link Column} objects, keyed by column name.
     * @throws DatabaseException when the table is not found
     */
    public function columns($table)
    {
        $columns = parent::columns($table);

        if (!$columns) {
            throw new DatabaseException("Table not found: $table");
        }

        $pk = array_filter($columns, fn(Column $c) => $c->pk);
        $origins = array_column($this->query("pragma index_list($table)")->fetchAll(), 'origin');

        if (count($pk) > 1 || in_array('pk', $origins, true)) {
            foreach ($pk as $c) {
                $c->auto_increment = false;
            }
        }

        return $columns;
    }

    /**
     * @param array{cid: int, name: string, type: string, notnull: int, dflt_value: string|null, pk: int} $column
     *   One row from `pragma table_info($table)`.
     * @return Column
     */
    public function create_column($column)
    {
        $c = new Column();
        $c->inflected_name  = Inflector::instance()->variablize($column['name']);
        $c->name            = $column['name'];
        $c->nullable        = $column['notnull'] ? false : true;
        $c->pk              = $column['pk'] ? true : false;
        // only a pk column declared exactly INTEGER can be the rowid alias; columns() rules out the rest
        $c->auto_increment  = 'INTEGER' === strtoupper($column['type']) && $c->pk;

        $column['type'] = preg_replace('/ +/', ' ', $column['type']) ?? $column['type'];
        $column['type'] = str_replace(['(',')'], ' ', $column['type']);
        $column['type'] = Utils::squeeze(' ', $column['type']);
        $matches = explode(' ', $column['type']);

        $c->raw_type = strtolower($matches[0]);

        if (count($matches) > 1) {
            $c->length = intval($matches[1]);
        }

        $c->map_raw_type();

        if ($c->type == Column::DATETIME) {
            $c->length = 19;
        } elseif ($c->type == Column::DATE) {
            $c->length = 10;
        }

        // From SQLite3 docs: The value is a signed integer, stored in 1, 2, 3, 4, 6,
        // or 8 bytes depending on the magnitude of the value.
        // so is it ok to assume it's possible an int can always go up to 8 bytes?
        if ($c->type == Column::INTEGER && !$c->length) {
            $c->length = 8;
        }

        $c->default = $c->cast($column['dflt_value'], $this);

        return $c;
    }

    /**
     * @param string $charset
     * @return void
     */
    public function set_encoding($charset)
    {
        throw new ActiveRecordException("SqliteAdapter::set_charset not supported.");
    }

    /**
     * @return bool
     */
    public function accepts_limit_and_order_for_update_and_delete()
    {
        return true;
    }

    /**
     * SQLite's LIKE matches ASCII letters in any case, and its GLOB in the case given: a
     * case-sensitive LIKE is "column GLOB ?", whose pattern like_pattern() translates.
     */
    public function like_condition(string $column_sql, bool $case_sensitive, bool $not): string
    {
        if (!$case_sensitive) {
            return parent::like_condition($column_sql, false, $not);
        }

        return $this->like_column($column_sql) . ($not ? ' NOT GLOB ?' : ' GLOB ?');
    }

    /**
     * The GLOB pattern of a case-sensitive LIKE pattern: GLOB's own wildcards * and ? and its bracket
     * [ stand for themselves in a bracket expression ([*], [?], [[]), then LIKE's wildcards become
     * GLOB's, % the * and _ the ?. One pass, so that no character is translated twice.
     */
    public function like_pattern(string $pattern, bool $case_sensitive): string
    {
        if (!$case_sensitive) {
            return $pattern;
        }

        return strtr($pattern, ['[' => '[[]', '*' => '[*]', '?' => '[?]', '%' => '*', '_' => '?']);
    }

    /**
     * @return array<string, string|array{name: string, length?: int}>
     */
    public function native_database_types()
    {
        return [
            'primary_key' => 'integer not null primary key',
            'string' => ['name' => 'varchar', 'length' => 255],
            'text' => ['name' => 'text'],
            'integer' => ['name' => 'integer'],
            'float' => ['name' => 'float'],
            'decimal' => ['name' => 'decimal'],
            'datetime' => ['name' => 'datetime'],
            'timestamp' => ['name' => 'datetime'],
            'time' => ['name' => 'time'],
            'date' => ['name' => 'date'],
            'binary' => ['name' => 'blob'],
            'boolean' => ['name' => 'boolean'],
        ];
    }

}
