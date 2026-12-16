<?php

/**
 * @package ActiveRecord
 */

namespace ActiveRecord;

/**
 * Helper class for building sql statements progmatically.
 *
 * @package ActiveRecord
 */
class SQLBuilder
{
    /**
     * The direction keyword that reverse_order() flips in one ORDER BY item (#37).
     *
     * An item ends in "ASC|DESC [NULLS FIRST|LAST]". Every gap after the keyword may hold
     * whitespace or comments (non-nesting block comments, "--" or "#" line comments), and
     * nothing else may follow. Only the text after the keyword is read that way, so a "#"
     * operator (Postgres) inside the expression is untouched. Because the keyword must end
     * the item, "desc" inside "description" never matches. Because it must follow
     * whitespace, a qualified name such as "t.desc" never matches either. String literals
     * are not parsed, so an item ending in 'x desc -- y' is flipped, as on master.
     */
    private const string REVERSE_ORDER_DIRECTION = <<<'REGEX'
        ~
        (?(DEFINE) (?<gap> \s++ | /\*(?:[^*]|\*(?!/))*+\*/ | (?:--|\#)\N*+ ) )
        (?<=\s) (?<direction> asc|desc )
        (?= (?: (?&gap)++ nulls (?&gap)++ (?:first|last) )? (?&gap)*+ \z )
        ~ix
        REGEX;

    private Connection $connection;
    private string $operation = 'SELECT';
    private ?string $table;
    private ?string $select = '*';

    /** @var list<mixed> */
    private array $select_values = [];

    /** @var list<mixed> */
    private array $from_values = [];

    /** @var list<mixed> */
    private array $join_values = [];

    /** @var list<mixed> */
    private array $group_values = [];

    /** @var list<mixed> */
    private array $having_values = [];

    /** @var list<mixed> */
    private array $order_values = [];

    private ?string $joins = null;
    private ?string $order = null;
    private ?int $limit = null;
    private ?int $offset = null;
    private ?string $group = null;
    private ?string $having = null;
    private ?string $update = null;

    // for where
    private ?string $where = null;

    /** @var list<mixed> */
    private array $where_values = [];

    /**
     * With joins, the only hash keys that get the table: the model's columns and pseudo-columns,
     * by the key the database compares their names by (see Connection::column_name_key()). Null:
     * every unqualified key gets it. See qualify_hash_keys().
     *
     * @var array<string, true>|null
     */
    private ?array $model_columns = null;

    // for insert/update
    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /** @var array{0: string, 1: string}|null */
    private ?array $sequence = null;

    /** The column an INSERT returns (RETURNING), if any (#47). */
    private ?string $returning = null;

    // for a multi-row insert, and for an upsert, which is one
    /** @var list<string>|null */
    private ?array $rows_columns = null;
    private ?int $rows_count = null;

    // for upsert
    /** @var list<string>|null */
    private ?array $upsert_unique_by = null;

    /** @var list<string>|null */
    private ?array $upsert_update = null;

    // for a limited update/delete where the adapter has no LIMIT on them
    /** @var list<string> */
    private array $key_columns = [];

    /**
     * Constructor.
     *
     * @param Connection $connection A database connection object
     * @param string|null $table Name of a table
     * @return SQLBuilder
     * @throws ActiveRecordException if connection was invalid
     */
    public function __construct($connection, $table)
    {
        if (!$connection) {
            throw new ActiveRecordException('A valid database connection is required.');
        }

        $this->connection	= $connection;
        $this->table		= $table;
    }

    /**
     * Returns the SQL string.
     *
     * @return string
     */
    public function __toString()
    {
        return $this->to_s();
    }

    /**
     * Returns the SQL string.
     *
     * @see __toString
     * @return string
     */
    public function to_s()
    {
        $func = 'build_' . strtolower($this->operation);
        return $this->$func();
    }

    /**
     * Returns the bind values.
     *
     * @return list<mixed>
     */
    public function bind_values()
    {
        $ret = [];

        if ($this->data) {
            $ret = array_values($this->data);
        }

        if ($this->get_where_values()) {
            $ret = array_merge($ret, $this->get_where_values());
        }

        return array_flatten($ret);
    }

    /**
     * The bind values of an UPDATE or a DELETE, in the order of their markers: those of the SET (see update()), of
     * the WHERE, then of the ORDER BY when the statement writes it (see order_values()). An adapter without ORDER BY
     * on UPDATE and DELETE writes the order only beside a limit, in the condition that picks the rows (see
     * limited_rows_condition()), so an order it leaves out binds nothing. A value that is an array gives its elements
     * in its place. The legacy writes give their ORDER BY no values: theirs are those of bind_values().
     *
     * @internal Serves the UPDATE and the DELETE of the Query engine; not a supported API.
     * @return list<mixed>
     */
    public function write_bind_values(): array
    {
        if ([] === $this->order_values || !$this->writes_order()) {
            return $this->bind_values();
        }

        return array_flatten([...$this->bind_values(), ...$this->order_values]);
    }

    /**
     * @return list<mixed>
     */
    public function get_where_values()
    {
        return $this->where_values;
    }

    /**
     * The bind values of a SELECT, in the order of its clauses: those of the select (see
     * select_values()), of the FROM (see from_values()), of the joins (see join_values()), of the
     * WHERE (see get_where_values()), of the GROUP BY (see group_values()), of the HAVING (see
     * having_values()), then of the ORDER BY (see order_values()), whatever the order of the calls
     * that gave them. A value that is an array gives its elements in its place.
     *
     * @return list<mixed>
     */
    public function select_bind_values(): array
    {
        return array_flatten([
            ...$this->select_values,
            ...$this->from_values,
            ...$this->join_values,
            ...$this->where_values,
            ...$this->group_values,
            ...$this->having_values,
            ...$this->order_values,
        ]);
    }

    /**
     * The WHERE fragment (without the keyword) whose bind values get_where_values() returns.
     *
     * @internal Serves Model's primary-key finders; not a supported API.
     */
    public function get_where(): ?string
    {
        return $this->where;
    }

    /**
     * @return $this
     */
    public function where(/* (conditions, values) || (hash) */)
    {
        $this->apply_where_conditions(func_get_args());
        return $this;
    }

    /**
     * WHERE from several conditions hashes, ANDed in order: like where($hash) for each,
     * without one hash overwriting a key of another.
     *
     * @internal Serves QueryCompiler, for hashes whose keys name the same column; not a supported API.
     * @param list<array<string, mixed>> $hashes
     */
    public function where_hashes(array $hashes): static
    {
        $this->apply_where_hashes($hashes);
        return $this;
    }

    /**
     * The WHERE of a query of the builder, as QueryCompiler renders it: the condition, without the
     * keyword, and the values of its bind markers in order, both taken as they are (no Expressions
     * pass, no table added to a name). The values are the statement's where values (see
     * get_where_values()).
     *
     * @internal Serves QueryCompiler; not a supported API.
     * @param array<mixed> $values The values, in order
     */
    public function where_condition(string $condition, array $values): static
    {
        $this->where = $condition;
        $this->where_values = array_values($values);
        return $this;
    }

    /**
     * @param string|null $order
     * @return $this
     */
    public function order($order)
    {
        $this->order = $order;
        return $this;
    }

    /**
     * The values of the bind markers in the ORDER BY (see order()): the last values of the statement
     * (see select_bind_values()).
     *
     * @internal Serves QueryCompiler; not a supported API.
     * @param array<mixed> $values The values, in order
     */
    public function order_values(array $values): static
    {
        $this->order_values = array_values($values);
        return $this;
    }

    /**
     * The columns that identify a row of the table (its primary key), unquoted. An adapter
     * without LIMIT/ORDER BY on UPDATE and DELETE (Postgres) picks the rows of a limited
     * UPDATE/DELETE by these columns in a subquery; without any it uses the adapter's own
     * row identity (#92). Other adapters do not use them.
     *
     * @internal Serves the UPDATE and DELETE of QueryCompiler; not a supported API.
     * @param list<string> $columns
     */
    public function key_columns(array $columns): static
    {
        $this->key_columns = $columns;
        return $this;
    }

    /**
     * @param string|null $group
     * @return $this
     */
    public function group($group)
    {
        $this->group = $group;
        return $this;
    }

    /**
     * The values of the bind markers in the GROUP BY (see group()): they follow those of the WHERE (see
     * select_bind_values()).
     *
     * @internal Serves QueryCompiler; not a supported API.
     * @param array<mixed> $values The values, in order
     */
    public function group_values(array $values): static
    {
        $this->group_values = array_values($values);
        return $this;
    }

    /**
     * @param string|null $having
     * @return $this
     */
    public function having($having)
    {
        $this->having = $having;
        return $this;
    }

    /**
     * The values of the bind markers in the HAVING (see having()): they follow those of the GROUP BY (see
     * select_bind_values()).
     *
     * @internal Serves QueryCompiler; not a supported API.
     * @param array<mixed> $values The values, in order
     */
    public function having_values(array $values): static
    {
        $this->having_values = array_values($values);
        return $this;
    }

    /**
     * An explicit zero (0 or '0') is a LIMIT 0 that returns/affects no rows (#34).
     * Any other value is cast with intval(), and one that casts to 0 (null, '', ...)
     * means no limit, as it always has.
     *
     * @param int|string $limit
     * @return $this
     */
    public function limit($limit)
    {
        $this->limit = (0 === $limit || '0' === $limit) ? 0 : (intval($limit) ?: null);
        return $this;
    }

    /**
     * @param int|string $offset
     * @return $this
     */
    public function offset($offset)
    {
        $this->offset = intval($offset);
        return $this;
    }

    /**
     * @param string|null $select
     * @return $this
     */
    public function select($select)
    {
        $this->operation = 'SELECT';
        $this->select = $select;
        return $this;
    }

    /**
     * The values of the bind markers in the select (see select()): the first values of the statement
     * (see select_bind_values()).
     *
     * @internal Serves QueryCompiler; not a supported API.
     * @param array<mixed> $values The values, in order
     */
    public function select_values(array $values): static
    {
        $this->select_values = array_values($values);
        return $this;
    }

    /**
     * The values of the bind markers in the table of the statement, a FROM written in SQL: they
     * follow those of the select (see select_bind_values()).
     *
     * @internal Serves QueryCompiler; not a supported API.
     * @param array<mixed> $values The values, in order
     */
    public function from_values(array $values): static
    {
        $this->from_values = array_values($values);
        return $this;
    }

    /**
     * @param string|null $joins
     * @return $this
     */
    public function joins($joins)
    {
        $this->joins = $joins;
        return $this;
    }

    /**
     * The values of the bind markers in the joins (see joins()), those of their ON conditions in
     * order: they follow those of the FROM (see select_bind_values()).
     *
     * @internal Serves QueryCompiler; not a supported API.
     * @param array<mixed> $values The values, in order
     */
    public function join_values(array $values): static
    {
        $this->join_values = array_values($values);
        return $this;
    }

    /**
     * With joins, prefix a hash of conditions with the table only where its key names one of
     * $columns, the model's own (its pseudo-columns included): any other key is a column of a
     * joined table, and stays as written. Without this call every unqualified key is prefixed (#35).
     *
     * A key names a column the way the database matches it (see Connection::column_reference_key()):
     * regardless of case where Connection::column_names_are_case_sensitive() is false (MySQL, MariaDB
     * and SQLite match 'author_id' to Author_Id), and a single pre-quoted identifier by its text.
     * Like joins(), this is read when where() applies a hash, so it comes first.
     *
     * @internal Serves QueryCompiler; not a supported API.
     * @param list<string> $columns the real names of the model's columns, and the connection's
     *                              pseudo-columns (see Connection::pseudo_columns())
     */
    public function qualify_hash_keys(array $columns): static
    {
        $this->model_columns = array_fill_keys(array_map($this->connection->column_name_key(...), $columns), true);

        return $this;
    }

    /**
     * @param array<string, mixed> $hash
     * @param string|null $pk
     * @param string|null $sequence_name
     * @return $this
     */
    public function insert($hash, $pk = null, $sequence_name = null)
    {
        if (!is_hash($hash)) {
            throw new ActiveRecordException('Inserting requires a hash.');
        }

        $this->operation = 'INSERT';
        $this->data = $hash;

        if ($pk && $sequence_name) {
            $this->sequence = [$pk,$sequence_name];
        }

        return $this;
    }

    /**
     * End the INSERT with RETURNING $column, the column's real name (#47).
     *
     * @internal Serves Table::insert_returning_pk(), through the Query engine; not a supported API.
     * @return $this
     */
    public function returning(string $column): static
    {
        $this->returning = $column;
        return $this;
    }

    /**
     * A multi-row INSERT: $row_count rows of one bind marker per column, as in
     * "INSERT INTO t (c1, c2) VALUES (?, ?), (?, ?)". The statement holds no values: the caller
     * binds them, row after row, each in the order of $columns. (insert() renders the INSERT of
     * one row from a hash, which is another statement.)
     *
     * @internal Serves the Query engine; not a supported API.
     * @param list<string> $columns The real names of the columns, unquoted
     * @param int $row_count How many rows the statement inserts: at least one
     */
    public function insert_rows(array $columns, int $row_count): static
    {
        $this->operation = 'INSERT_ROWS';
        $this->rows_columns = $columns;
        $this->rows_count = $row_count;

        return $this;
    }

    /**
     * @param list<string> $columns
     * @param list<string> $unique_by
     * @param list<string> $update
     * @return $this
     */
    public function upsert(array $columns, int $row_count, array $unique_by, array $update)
    {
        $this->operation = 'UPSERT';
        $this->rows_columns = $columns;
        $this->rows_count = $row_count;
        $this->upsert_unique_by = $unique_by;
        $this->upsert_update = $update;

        return $this;
    }

    /**
     * @param array<string, mixed>|string $mixed
     * @return $this
     */
    public function update($mixed)
    {
        $this->operation = 'UPDATE';

        if (is_hash($mixed)) {
            /** @var array<string, mixed> $mixed */
            $this->data = $mixed;
        } elseif (is_string($mixed)) {
            $this->update = $mixed;
        } else {
            throw new ActiveRecordException('Updating requires a hash or string.');
        }

        return $this;
    }

    /**
     * @return $this
     */
    public function delete()
    {
        $this->operation = 'DELETE';
        $this->apply_where_conditions(func_get_args());
        return $this;
    }

    /**
     * Reverses an order clause.
     *
     * @param string|null $order
     * @return string|null
     */
    public static function reverse_order($order)
    {
        if (!trim($order ?? "")) {
            return $order;
        }

        if (null === $order) {
            // Unreachable: a null $order is empty after the ?? "" coalesce above,
            // so trim() would be falsy and we would already have returned.
            return $order;
        }

        $parts = explode(',', $order);

        for ($i = 0,$n = count($parts); $i < $n; ++$i) {
            // Flip only the item's own direction keyword, never a substring of an identifier (#37).
            if (preg_match(self::REVERSE_ORDER_DIRECTION, $parts[$i], $m, PREG_OFFSET_CAPTURE)) {
                [$direction, $offset] = $m['direction'];
                $flipped = strcasecmp($direction, 'asc') === 0 ? 'DESC' : 'ASC';
                $parts[$i] = substr_replace($parts[$i], $flipped, $offset, strlen($direction));
            } else {
                $parts[$i] .= ' DESC';
            }
        }
        return join(',', $parts);
    }

    /**
     * Converts a string like "id_and_name_or_z" into a conditions value like array("id=? AND name=? OR z=?", values, ...).
     *
     * @param Connection $connection
     * @param string $name Underscored string
     * @param array<int, mixed> $values Array of values for the field names. This is used
     *   to determine what kind of bind marker to use: =?, IN(?), IS NULL
     * @param array<string, string>|null $map A hash of "mapped_column_name" => "real_column_name"
     * @return list<mixed>|null A conditions array in the form array(sql_string, value1, value2,...)
     */
    public static function create_conditions_from_underscored_string(Connection $connection, $name, &$values = [], &$map = null)
    {
        if (!$name) {
            return null;
        }

        $parts = preg_split('/(_and_|_or_)/i', $name, -1, PREG_SPLIT_DELIM_CAPTURE);

        if (false === $parts) {
            $parts = [];
        }

        // the names sit at the even offsets, the separators between them at the odd ones
        $columns = [];
        $separators = [];

        foreach ($parts as $i => $part) {
            if (0 === $i % 2) {
                $columns[] = $part;
            } else {
                $separators[] = $part;
            }
        }

        return self::build_conditions($connection, $columns, $separators, $values, $map);
    }

    /**
     * Like create_conditions_from_underscored_string() but takes the column names as a list, so a
     * name that itself contains _and_ or _or_ stays one column (#53). For the same names it builds
     * the same conditions: same SQL, same values.
     *
     * @internal Serves the library's own dynamic finders and relationship key conditions; not a
     *   supported API.
     * @param list<string> $columns Column names, in order
     * @param array<int, mixed> $values Array of values for the columns. This is used
     *   to determine what kind of bind marker to use: =?, IN(?), IS NULL
     * @param array<string, string>|null $map A hash of "mapped_column_name" => "real_column_name"
     * @param list<string> $separators The underscored separators of a dynamic finder name, '_and_' or
     *   '_or_' in any case: $separators[$i] joins $columns[$i] and $columns[$i + 1], with OR for '_or_'
     *   and AND for '_and_'. A missing entry means '_and_'; entries past the last column are ignored.
     * @return list<mixed>|null A conditions array in the form array(sql_string, value1, value2,...),
     *   or null for no columns or a single empty name (like an empty underscored string)
     * @throws ActiveRecordException if a separator is not '_and_' or '_or_'
     */
    public static function create_conditions_from_columns(Connection $connection, array $columns, array $values = [], ?array $map = null, array $separators = []): ?array
    {
        foreach ($separators as $separator) {
            if (!preg_match('/\A(_and_|_or_)\z/i', $separator)) {
                throw new ActiveRecordException("Invalid separator '$separator': expected '_and_' or '_or_'");
            }
        }

        if ([] === $columns || (1 === count($columns) && !$columns[0])) {
            return null;
        }

        return self::build_conditions($connection, $columns, $separators, $values, $map);
    }

    /**
     * Like create_hash_from_underscored_string() but takes the attribute names as a list (#53).
     *
     * @internal Serves the library's own find_or_create_by dynamic finder; not a supported API.
     * @param list<string> $columns Attribute names, in order
     * @param array<int, mixed> $values Array of values for each attribute in $columns
     * @param array<string, string>|null $map A hash of "mapped_column_name" => "real_column_name"
     * @return array<string, mixed> A hash of array(name => value, ...)
     */
    public static function create_hash_from_columns(array $columns, array $values = [], ?array $map = null): array
    {
        $hash = [];

        for ($i = 0,$n = count($columns); $i < $n; ++$i) {
            // map to correct name if $map was supplied
            $name = $map && isset($map[$columns[$i]]) ? $map[$columns[$i]] : $columns[$i];
            $hash[$name] = $values[$i];
        }
        return $hash;
    }

    /**
     * The conditions both builders above share; $values and $map stay untyped like
     * create_conditions_from_underscored_string()'s own parameters.
     *
     * @param list<string> $columns
     * @param list<string> $separators
     * @param array<int, mixed> $values
     * @param array<string, string>|null $map
     * @return list<mixed>
     */
    private static function build_conditions(Connection $connection, array $columns, array $separators, $values, $map): array
    {
        $num_values = count($values);
        $conditions = [''];

        for ($j = 0,$n = count($columns); $j < $n; ++$j) {
            if ($j > 0) {
                $conditions[0] .= 0 === strcasecmp($separators[$j - 1] ?? '', '_or_') ? ' OR ' : ' AND ';
            }

            // map to correct name if $map was supplied
            $name = $map && isset($map[$columns[$j]]) ? $map[$columns[$j]] : $columns[$j];
            $quoted_name = $connection->quote_name($name);

            if ($j < $num_values && is_array($values[$j]) && count($values[$j]) > 0) {
                // A null inside an IN list never matches under SQL three-valued
                // logic, so partition in one pass: keep the non-null values for
                // IN(?) and turn any null into an OR'd literal IS NULL (Rails
                // parity), parenthesized so it composes with the AND/OR glue.
                $has_null = false;
                $non_null = [];

                foreach ($values[$j] as $element) {
                    if (is_null($element)) {
                        $has_null = true;
                    } else {
                        $non_null[] = $element;
                    }
                }

                if (!$has_null) {
                    $condition = "$quoted_name IN(?)";
                    $conditions[] = $values[$j];
                } elseif ([] === $non_null) {
                    // all nulls collapse to a single IS NULL, no bind value
                    $condition = "$quoted_name IS NULL";
                } else {
                    $condition = "($quoted_name IN(?) OR $quoted_name IS NULL)";
                    $conditions[] = $non_null;
                }
            } elseif ($j < $num_values && !is_null($values[$j])) {
                $condition = $quoted_name . (is_array($values[$j]) ? ' IN(?)' : '=?');
                $conditions[] = $values[$j];
            } else {
                $condition = "$quoted_name IS NULL";
            }

            $conditions[0] .= $condition;
        }
        return $conditions;
    }

    /**
     * Like create_conditions_from_underscored_string but returns a hash of name => value array instead.
     *
     * @param string $name A string containing attribute names connected with _and_ or _or_
     * @param array<int, mixed> $values Array of values for each attribute in $name
     * @param array<string, string>|null $map A hash of "mapped_column_name" => "real_column_name"
     * @return array<string, mixed> A hash of array(name => value, ...)
     */
    public static function create_hash_from_underscored_string($name, &$values = [], &$map = null)
    {
        $parts = preg_split('/(_and_|_or_)/i', $name);

        if (false === $parts) {
            $parts = [];
        }

        $hash = [];

        for ($i = 0,$n = count($parts); $i < $n; ++$i) {
            // map to correct name if $map was supplied
            $name = $map && isset($map[$parts[$i]]) ? $map[$parts[$i]] : $parts[$i];
            $hash[$name] = $values[$i];
        }
        return $hash;
    }

    /**
     * prepends table name to hash of field names to get around ambiguous fields when SQL builder
     * has joins. A key that is already table-qualified is kept as is (#35), and so is one that
     * names no column of the model, once qualify_hash_keys() gave them: a joined table's.
     *
     * Keys that end up naming the same column ('id' and `id` both become `t`.`id`) would
     * overwrite each other in one hash, so a repeated key starts a new hash: every
     * condition is kept, in order, and the caller ANDs the hashes. Without a repeated key
     * there is a single hash, as before.
     *
     * @param array<string, mixed> $hash
     * @return non-empty-list<array<string, mixed>>
     */
    private function prepend_table_name_to_fields(array $hash = []): array
    {
        $hashes = [];
        $new = [];
        $table = $this->connection->quote_name($this->table ?? '');

        foreach ($hash as $key => $value) {
            $k = $this->is_qualified_key((string) $key) || !$this->names_model_column((string) $key) ? (string) $key : $table . '.' . $this->connection->quote_name($key);

            if (array_key_exists($k, $new)) {
                $hashes[] = $new;
                $new = [];
            }

            $new[$k] = $value;
        }

        $hashes[] = $new;

        return $hashes;
    }

    /**
     * Whether a hash-condition key already names its table: an unquoted dotted
     * key ('events.title', quoted part by part by Expressions), or a dotted name of
     * two or more parts, quoted or bare (`events`.`title`, `events`.title; see
     * {@see Connection::split_name_parts()}). A single quoted identifier, even one
     * containing a dot (`a.b`), is not qualified.
     */
    private function is_qualified_key(string $key): bool
    {
        $q = $this->connection::$QUOTE_CHARACTER;

        if (!str_contains($key, $q)) {
            return str_contains($key, '.');
        }

        return count(Connection::split_name_parts($key, $q) ?? []) > 1;
    }

    /**
     * Whether an unqualified hash-condition key names a column of the model (see
     * qualify_hash_keys()). A single pre-quoted identifier is read by its text. Every key
     * does until the model's columns are given.
     */
    private function names_model_column(string $key): bool
    {
        return null === $this->model_columns || isset($this->model_columns[$this->connection->column_reference_key($key)]);
    }

    /**
     * Renders conditions hashes ANDed in order. With joins each hash is prefixed with the
     * table, which may split it further (see prepend_table_name_to_fields()).
     *
     * @param list<array<string, mixed>> $hashes
     */
    private function apply_where_hashes(array $hashes): void
    {
        $where = [];
        $values = [];

        foreach ($hashes as $hash) {
            foreach (is_null($this->joins) ? [$hash] : $this->prepend_table_name_to_fields($hash) as $h) {
                $e = new Expressions($this->connection, $h);
                $where[] = $e->to_s();
                $values[] = $e->values();
            }
        }

        $this->where = implode(' AND ', $where);
        $this->where_values = array_flatten($values);
    }

    /**
     * @param list<mixed> $args
     */
    private function apply_where_conditions(array $args): void
    {
        $num_args = count($args);

        if ($num_args == 1 && is_hash($args[0])) {
            $this->apply_where_hashes([$args[0]]);
        } elseif ($num_args > 0) {
            // if the values has a nested array then we'll need to use Expressions to expand the bind marker for us
            $values = array_slice($args, 1);

            foreach ($values as $name => &$value) {
                if (is_array($value)) {
                    $e = new Expressions($this->connection, $args[0]);
                    $e->bind_values($values);
                    $where = $e->to_s();
                    $this->where = self::condition_sql($where);
                    // 1 = 0 holds no placeholder, so a zero condition binds none of the values beside it
                    $this->where_values = $this->where === $where ? array_flatten($e->values()) : [];
                    return;
                }
            }

            // no nested array so nothing special to do
            $where = $args[0];
            $this->where = self::condition_sql($where);
            // 1 = 0 holds no placeholder, so a zero condition binds none of the values beside it
            $this->where_values = $this->where === $where ? $values : [];
        }
    }

    /**
     * The SQL of a condition as the legacy where() takes it, with the one value PHP reads as false though SQL
     * reads a condition: the number zero, as 0, 0.0 and '0'. Written as 1 = 0 it matches no row on every adapter
     * (a bare 0 is a type error on Postgres), where truthiness would leave it out and the statement would act on
     * every row (#150). null, '' and [] are no condition, as they always were. 1 = 0 holds no placeholder, so the
     * values written beside a zero condition bind none of them.
     */
    private static function condition_sql(mixed $condition): mixed
    {
        return 0 === $condition || 0.0 === $condition || '0' === $condition ? '1 = 0' : $condition;
    }

    private function build_delete(): string
    {
        $sql = "DELETE FROM $this->table";
        $where = $this->limited_rows_condition() ?? $this->where;

        if ($where) {
            $sql .= " WHERE $where";
        }

        if ($this->connection->accepts_limit_and_order_for_update_and_delete()) {
            if ($this->order) {
                $sql .= " ORDER BY $this->order";
            }

            if (null !== $this->limit) {
                $sql = $this->connection->limit($sql, null, $this->limit);
            }
        }

        return $sql;
    }

    private function build_insert(): string
    {
        if (null === $this->data) {
            throw new ActiveRecordException('SQLBuilder: insert() must be called before building an INSERT statement');
        }

        $keys = join(',', $this->quoted_key_names());

        if ($this->sequence) {
            $sql
                = "INSERT INTO $this->table($keys," . $this->connection->quote_name($this->sequence[0])
                . ") VALUES(?," . $this->connection->next_sequence_value($this->sequence[1]) . ")";
        } else {
            $sql = "INSERT INTO $this->table($keys) VALUES(?)";
        }

        if (null !== $this->returning) {
            $sql .= ' RETURNING ' . $this->connection->quote_name($this->returning);
        }

        $e = new Expressions($this->connection, $sql, array_values($this->data));
        return $e->to_s();
    }

    private function build_insert_rows(): string
    {
        if (null === $this->rows_columns || null === $this->rows_count) {
            throw new ActiveRecordException('SQLBuilder: insert_rows() must be called before building an INSERT statement');
        }

        return $this->rows_insert($this->rows_columns, $this->rows_count);
    }

    /**
     * The INSERT of a statement of several rows: all that insert_rows() renders, and what an
     * upsert goes on from, with its conflict clause.
     *
     * @param list<string> $columns
     */
    private function rows_insert(array $columns, int $row_count): string
    {
        $keys = implode(', ', array_map([$this->connection, 'quote_name'], $columns));

        $one_row = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $rows = implode(', ', array_fill(0, $row_count, $one_row));

        return "INSERT INTO $this->table ($keys) VALUES $rows";
    }

    private function build_upsert(): string
    {
        if (null === $this->rows_columns || null === $this->rows_count
            || null === $this->upsert_unique_by || null === $this->upsert_update) {
            throw new ActiveRecordException('SQLBuilder: upsert() must be called before building an UPSERT statement');
        }

        $sql = $this->rows_insert($this->rows_columns, $this->rows_count);

        if (!empty($this->upsert_update)) {
            $sql .= ' ' . $this->connection->upsert_conflict_clause($this->upsert_unique_by, $this->upsert_update);
        }

        return $sql;
    }

    private function build_select(): string
    {
        $sql = "SELECT $this->select FROM $this->table";

        if ($this->joins) {
            $sql .= ' ' . $this->joins;
        }

        if ($this->where) {
            $sql .= " WHERE $this->where";
        }

        if ($this->group) {
            $sql .= " GROUP BY $this->group";
        }

        if ($this->having) {
            $sql .= " HAVING $this->having";
        }

        if ($this->order) {
            $sql .= " ORDER BY $this->order";
        }

        if (null !== $this->limit || ($this->offset ?? 0) < 0) {
            // a limit (0 included, #34); a negative offset without one renders as it always has
            $sql = $this->connection->limit($sql, $this->offset, $this->limit ?? 0);
        } elseif ($this->offset) {
            // an offset without a limit: every row after the offset (#34)
            $sql = $this->connection->offset_without_limit($sql, $this->offset);
        }

        return $sql;
    }

    private function build_update(): string
    {
        if ($this->update) {
            $set = $this->update;
        } else {
            $set = join('=?, ', $this->quoted_key_names()) . '=?';
        }

        $sql = "UPDATE $this->table SET $set";
        $where = $this->limited_rows_condition() ?? $this->where;

        if ($where) {
            $sql .= " WHERE $where";
        }

        if ($this->connection->accepts_limit_and_order_for_update_and_delete()) {
            if ($this->order) {
                $sql .= " ORDER BY $this->order";
            }

            if (null !== $this->limit) {
                $sql = $this->connection->limit($sql, null, $this->limit);
            }
        }

        return $sql;
    }

    /**
     * Whether an UPDATE or a DELETE writes its ORDER BY (see build_update() and build_delete()): where the adapter
     * takes ORDER BY on them, or else inside the condition that picks the rows of a limited one.
     */
    private function writes_order(): bool
    {
        if (!$this->order) {
            return false;
        }

        return $this->connection->accepts_limit_and_order_for_update_and_delete() || null !== $this->limited_rows_condition();
    }

    /**
     * Where the adapter has no LIMIT/ORDER BY on UPDATE and DELETE, the WHERE of a limited
     * one: the adapter's condition picking the rows, with the statement's own WHERE inside
     * it, so the bind values keep their order (#92). Null when there is no limit (an order
     * alone is left out, as before: it cannot widen the statement).
     *
     * @throws ActiveRecordException for a limit the adapter can apply neither way, with no
     *   LIMIT on UPDATE and DELETE and no such condition: without it the statement would write
     *   every row it matches
     */
    private function limited_rows_condition(): ?string
    {
        if (null === $this->limit || $this->connection->accepts_limit_and_order_for_update_and_delete()) {
            return null;
        }

        return $this->connection->limited_rows_condition(
            $this->table ?? '',
            $this->where ?: null,
            $this->order ?: null,
            $this->limit,
            array_map($this->connection->quote_name(...), $this->key_columns),
        ) ?? throw new ActiveRecordException(sprintf(
            '%s cannot apply the limit of an UPDATE or a DELETE: it has no LIMIT on them and no limited_rows_condition(), and the statement would write every row it matches without it, so it is not built',
            $this->connection::class,
        ));
    }

    /**
     * @return list<string>
     */
    private function quoted_key_names(): array
    {
        $keys = [];

        foreach ($this->data ?? [] as $key => $value) {
            $keys[] = $this->connection->quote_name($key);
        }

        return $keys;
    }
}
