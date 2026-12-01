<?php

namespace Ludo\Database\Builders;

use Ludo\Database\Connection;
use PDO;


/**
 * Immutable sql builder.
 *
 * Every chainable method returns a cloned builder, so a builder instance can be
 * safely shared and branched: clauses and their bound parameters are stored
 * together and never mutated by query execution.
 *
 * @package Ludo\Database\Builders
 */
class Builder
{
    /**
     * @var string $tableName table name with prefix
     */
    protected readonly string $tableName;

    /**
     * @var string $tableAlias current table's alias, default is table name without prefix
     */
    protected readonly string $tableAlias;

    /**
     * @var array $fields fields part of the select clause, default is '*'
     */
    protected array $fields = [];

    /**
     * @var array $joins join clauses, each: ['type'=>, 'table'=>, 'alias'=>, 'on'=>, 'params'=>]
     */
    protected array $joins = [];

    /**
     * @var array $where condition slot: ['sql'=>, 'params'=>], empty when unset
     */
    protected array $where = [];

    /**
     * @var array $havings having clauses, each: ['sql'=>, 'params'=>], appended in call order
     */
    protected array $havings = [];

    /**
     * @var string $order order by
     */
    protected string $order = '';

    /**
     * @var string $group group by
     */
    protected string $group = '';

    /**
     * @var array $userSql sql clause directly assigned by user: ['sql'=>, 'params'=>], empty when unset
     */
    protected array $userSql = [];

    /**
     * @var bool $distinct distinct
     */
    protected bool $distinct = false;

    /**
     * @var ?int $limitRows number of rows to fetch, null means no limit clause
     */
    protected ?int $limitRows = null;

    /**
     * @var int $limitOffset offset of the limit clause
     */
    protected int $limitOffset = 0;

    /**
     * @param Connection $db database connection object
     * @param string $tableName table name without prefix
     * @param string $tableAlias alias of table, Default equals table name without prefix
     */
    public function __construct(
        protected readonly Connection $db,
        string $tableName,
        string $tableAlias = '',
    ) {
        $this->tableName = $this->db->getTablePrefix() . $tableName;

        //tableAlias default is the table name without prefix
        $this->tableAlias = $tableAlias ?: $tableName;
    }

    /**
     * Set table Alias
     *
     * @param string $tableAlias Table's alias
     * @return static
     */
    #[\NoDiscard]
    public function setTableAlias(string $tableAlias): static
    {
        return clone($this, ['tableAlias' => $tableAlias]);
    }

    /**
     * Set or get sql
     *
     * @param string $sql if empty will return the sql clause of current state
     * @param array $params where parameters
     * @return static|string
     */
    #[\NoDiscard]
    public function sql(string $sql = '', array $params = []): string|static
    {
        if (empty($sql)) {
            return $this->toSql();
        }

        return clone($this, ['userSql' => ['sql' => $sql, 'params' => $params]]);
    }

    /**
     * Append to the field part of sql clause. NOTE: fields are APPENDED, joined fields
     * stay in front; use onlyField() when the query must select exactly one expression.
     *
     * @param string $fieldName comma separated list: id, User.name, UserType.name
     * @return static
     */
    #[\NoDiscard]
    public function setField(string $fieldName): static
    {
        return clone($this, [
            'fields' => empty($fieldName) ? $this->fields : [...$this->fields, $fieldName],
        ]);
    }

    /**
     * Replace the field part with exactly one expression, dropping any previously
     * selected/joined fields. Required for single-column queries (fetchColumn() reads
     * the first column, appended fields would shadow the intended one).
     *
     * @param string $fieldName e.g. 'title', 'count(*)', 'user.id'
     * @return static
     */
    #[\NoDiscard]
    public function onlyField(string $fieldName): static
    {
        return clone($this, [
            'fields' => empty($fieldName) ? [] : [$fieldName],
        ]);
    }

    /**
     * identical to setField()
     *
     * @param string $fieldName comma separated list: id, User.name, UserType.name
     * @return static
     */
    #[\NoDiscard]
    public function field(string $fieldName): static
    {
        if ($fieldName == '*') {
            $fieldName = $this->tableAlias . '.*';
        }

        return $this->setField($fieldName);
    }

    /**
     * whether to distinct search for the fields.
     *
     * @param bool $distinct whether to distinct rows, default is false;
     * @return static
     */
    #[\NoDiscard]
    public function distinct(bool $distinct = false): static
    {
        return clone($this, ['distinct' => $distinct]);
    }

    /**
     * join a table, This function can be multiple called and each call will be concatenated.
     *
     * Note: all clauses (join/where/having) must use the same placeholder style. bindings()
     * concatenates params positionally in join -> where -> having order; mixing '?' and named
     * placeholders like ':id' within one query makes PDO fail.
     *
     * @param string $table the table will be joined, which can have alias like "user u" or "user as u"
     * @param string $on on condition
     * @param string $fields the fields came from the joined table
     * @param JoinType $join join type
     * @param array $params params bound to placeholders in the on condition
     * @return static
     */
    #[\NoDiscard]
    public function join(string $table, string $on = '', string $fields = '', JoinType $join = JoinType::Inner, array $params = []): static
    {
        $as = $table;
        //if $table have ' ' which means $table have an alias,
        //so replace the as if you have and separate the table name and alias name.
        if (strchr($table, ' ')) {
            $tmp = explode(' ', str_replace(' as ', ' ', $table));
            $table = $tmp[0];
            $as = $tmp[1];
        }

        return clone($this, [
            'joins' => [...$this->joins, [
                'type'   => $join->value,
                'table'  => $this->db->quoteIdentifier($this->db->getTablePrefix() . $table),
                'alias'  => $as,
                'on'     => $on,
                'params' => $params,
            ]],
            'fields' => $fields ? [...$this->fields, $fields] : $this->fields,
        ]);
    }

    /**
     * left join a table, This function can be multiple called and each call will be concatenated.
     *
     * @param string $table the table will be joined, which can have alias like "user u" or "user as u"
     * @param string $on on condition
     * @param string $fields the fields came from the joined table
     * @return static
     */
    #[\NoDiscard]
    public function leftJoin(string $table, string $on = '', string $fields = ''): static
    {
        return $this->join($table, $on, $fields, JoinType::Left);
    }

    /**
     * Right join a table, This function can be multiple called and each call will be concatenated.
     *
     * @param string $table the table will be joined, which can have alias like "user u" or "user as u"
     * @param string $on on condition
     * @param string $fields the fields came from the joined table
     * @return static
     */
    #[\NoDiscard]
    public function rightJoin(string $table, string $on = '', string $fields = ''): static
    {
        return $this->join($table, $on, $fields, JoinType::Right);
    }

    /**
     * inner join a table, This function can be multiple called and each call will be concatenated.
     *
     * @param string $table the table will be joined, which can have alias like "user u" or "user as u"
     * @param string $on on condition
     * @param string $fields the fields came from the joined table
     * @return static
     */
    #[\NoDiscard]
    public function innerJoin(string $table, string $on = '', string $fields = ''): static
    {
        return $this->join($table, $on, $fields);
    }

    /**
     * set condition part in query clause. NOTE: a later call REPLACES the previous condition
     * (single slot), unlike having() which appends with AND. To combine conditions, put them
     * in one call: where('a = ? AND b = ?', [1, 2]).
     *
     * @param string $condition e.g. 'field1=1 & tableAlias.field3=3' or 'field1=? & tableAlias.field3=?' or
     *                               'field1=:name & tableAlias.field3=:user'
     * @param array $params
     * @return static
     */
    #[\NoDiscard]
    public function where(string $condition, array $params = []): static
    {
        return clone($this, [
            'where' => empty($condition) ? [] : ['sql' => $condition, 'params' => $params],
        ]);
    }

    /**
     * set having part in query clause, multiple calls are concatenated with AND
     *
     * @param string $condition e.g. 'count(*)>1' or 'count(*)>?'
     * @param array $params
     * @return static
     */
    #[\NoDiscard]
    public function having(string $condition, array $params = []): static
    {
        return clone($this, [
            'havings' => [...$this->havings, ['sql' => $condition, 'params' => $params]],
        ]);
    }

    /**
     * set order part in query clause
     * @param string $order : e.g. id DESC
     * @return static
     */
    #[\NoDiscard]
    public function orderBy(string $order): static
    {
        return clone($this, ['order' => $order]);
    }

    /**
     * set group part in query clause
     *
     * @param string $group e.g. 'field1'
     * @return static
     */
    #[\NoDiscard]
    public function groupBy(string $group): static
    {
        return clone($this, ['group' => $group]);
    }

    /**
     * set limit part in query clause
     *
     * @param int $rows
     * @param int $start
     * @return static
     */
    #[\NoDiscard]
    public function limit(int $rows = 0, int $start = 0): static
    {
        return clone($this, [
            'limitRows' => $rows > 0 ? $rows : null,
            'limitOffset' => $start,
        ]);
    }

    /**
     * construct all the given information to a sql clause. pure function, no side effect.
     * @return string
     */
    public function toSql(): string
    {
        if (!empty($this->userSql)) {
            return $this->userSql['sql'];
        }

        $distinct = $this->distinct ? 'DISTINCT' : '';

        $joinClause = '';
        foreach ($this->joins as $join) {
            $on = $join['on'] ? 'ON ' . $join['on'] : '';
            $joinClause .= " {$join['type']} {$join['table']} {$join['alias']} $on ";
        }

        $whereClause = empty($this->where) ? '' : ' WHERE ' . $this->where['sql'];

        $groupBy = !empty($this->group) ? 'GROUP BY ' . $this->group : '';
        // HAVING is valid without GROUP BY (filters the whole result set) and must stay
        // in sync with bindings(), which always collects having params
        $having = !empty($this->havings) ? 'HAVING ' . implode(' AND ', array_column($this->havings, 'sql')) : '';
        $order = !empty($this->order) ? 'ORDER BY ' . $this->order : '';

        if (empty($this->fields)) {
            $fields = $this->tableAlias . '.*';
        } else {
            $fields = $this->fields;
            //a bare '*' is invalid once joined fields are present, qualify it with the main table alias
            if (!empty($this->joins)) {
                $fields = array_map(fn($f) => $f === '*' ? $this->tableAlias . '.*' : $f, $fields);
            }
            $fields = implode(',', $fields);
        }

        $limit = $this->limitRows !== null ? "LIMIT $this->limitRows OFFSET $this->limitOffset" : '';

        return "SELECT $distinct $fields FROM {$this->db->quoteIdentifier($this->tableName)} $this->tableAlias $joinClause $whereClause $groupBy $having $order $limit";
    }

    /**
     * collect bound parameters in the order their placeholders appear in the sql
     * @return array
     */
    private function bindings(): array
    {
        if (!empty($this->userSql)) {
            return $this->userSql['params'];
        }

        $params = [];
        foreach ($this->joins as $join) {
            $params = array_merge($params, $join['params']);
        }
        if (!empty($this->where)) {
            $params = array_merge($params, $this->where['params']);
        }
        foreach ($this->havings as $having) {
            $params = array_merge($params, $having['params']);
        }
        return $params;
    }

    /**
     * do a query directly, which will return a result
     *
     * @param int $fetchMode
     * @param mixed|null $fetchArgument
     * @return array
     */
    public function select(int $fetchMode = PDO::FETCH_ASSOC, mixed $fetchArgument = null): array
    {
        return $this->db->select($this->toSql(), $this->bindings(), $fetchMode, $fetchArgument);
    }

    /**
     * get one row from table into an array
     * @param int $fetchMode PDO::FETCH_ASSOC, PDO::FETCH_NUM, PDO::FETCH_BOTH
     *
     * @return array represent one row in a table, or empty array if not found
     */
    public function fetch(int $fetchMode = PDO::FETCH_ASSOC): array
    {
        // force one row but keep the caller's offset
        $limited = $this->limit(1, $this->limitOffset);
        $result = $this->db->selectOne($limited->toSql(), $limited->bindings(), $fetchMode);

        (false === $result) && ($result = []);
        return $result;
    }

    /**
     * get all rows from table into an 2D array
     *
     * @param int $fetchMode Controls the contents of the returned array.
     * Defaults to PDO::FETCH_ASSOC. Other useful options is:
     * PDO::FETCH_COLUMN|PDO::FETCH_UNIQUE: To fetch only the unique values of a single column from the result set
     * PDO::FETCH_COLUMN|PDO::FETCH_GROUP: To return an associative array grouped by the values of a specified column
     * @return array represents a table
     */
    public function fetchAll(int $fetchMode = PDO::FETCH_ASSOC): array
    {
        return $this->select($fetchMode);
    }

    /**
     * get the same column in each rows from table into an 1D array.
     * e.g. select col1 from table limit 0,3.
     * will return: array(row1_col1, row2_col1, row3_col1);
     *
     * @return array represents a table
     */
    public function fetchAllUnique(): array
    {
        return $this->select(PDO::FETCH_COLUMN | PDO::FETCH_UNIQUE, 0);
    }

    /**
     * get the same column in each rows from table into an 1D array.
     * note:
     *
     * @return array represents a table
     * @example
     * <pre>
     * select col1, col2 from table limit 0,3. \n
     * will return: array(row1_col1=>row1_col2, row2_col1=>row2_col2, row3_col1=>row3_col2);
     * </pre>
     *
     */
    public function fetchAllKvPair(): array
    {
        return $this->select(PDO::FETCH_KEY_PAIR);
    }

    /**
     * Returns a single column from the next row of a result set
     *
     * @return mixed Returns a single column from the next row of a result set or FALSE if there are no more rows.
     */
    public function fetchColumn(): mixed
    {
        return $this->db->selectColumn($this->toSql(), $this->bindings());
    }

    /**
     * get the records count
     *
     * When groupBy() is set, counts the number of groups (the grouped query is wrapped
     * in a subquery); $distinctFields is ignored in that case.
     *
     * @param string $distinctFields which field(s) for identifying distinct.
     * @return int the record count
     */
    public function recordsCount(string $distinctFields = ''): int
    {
        // the count expression replaces any selected/joined fields, fetchColumn() must see count as the first column;
        // limit/order are pagination for the list query and must not constrain the count (OFFSET past the end yields 0)
        $counted = clone($this, [
            'fields' => [$distinctFields ? "count(DISTINCT $distinctFields)" : 'count(*)'],
            'limitRows' => null,
            'order' => '',
        ]);
        if (!empty($this->group)) {
            // a grouped query yields one count row per group, fetchColumn() would only see the first;
            // wrap it and count the groups instead (having still filters which groups count)
            $grouped = clone($counted, ['fields' => [$this->group]]);
            return $this->db->selectColumn('SELECT count(*) FROM (' . $grouped->toSql() . ') t', $grouped->bindings());
        }
        return $counted->fetchColumn();
    }

    /**
     * insert a new record into table
     *
     * @param array $arr key is the field name and value is the field value
     *              array(  'field1_name' => 'value',
     *                      'field2_name' => 'value',
     *                      ...);
     * @return int Last insert id if insert successful, else SqlException will be thrown
     */
    public function insert(array $arr): int
    {
        if (empty($arr)) {
            return 0;
        }

        $comma = '';
        $setFields = '(';
        $setValues = '(';
        $params = [];
        foreach ($arr as $key => $value) {
            $params[] = $value;
            $key = $this->db->quoteIdentifier($key);
            $setFields .= "$comma$key";
            $setValues .= $comma . '?';
            $comma = ',';
        }
        $setFields .= ')';
        $setValues .= ')';

        $sql = "INSERT INTO  {$this->db->quoteIdentifier($this->tableName)} $setFields values $setValues";
        $this->db->insert($sql, $params);
        return $this->db->lastInsertId();
    }

    /**
     * update a record in the table
     *
     * @param array $arr key is the field name and value is the field value
     *              array(  'field1_name' => 'value',
     *                      'field2_name' => 'value',
     *                      ...);
     * @param ?string $condition The query condition. e.g. 'id=? and uname=?'
     * @param array $params The query parameters
     *
     * @return int row number if update successful, else SqlException will be thrown
     */
    public function update(array $arr, ?string $condition = null, array $params = []): int
    {
        if (empty($arr)) {
            return 0;
        }

        $comma = '';
        $setFields = '';
        $sqlParams = [];
        foreach ($arr as $key => $value) {
            $sqlParams[] = $value;
            $key = $this->db->quoteIdentifier($key);
            $setFields .= "$comma $key=?";
            $comma = ',';
        }
        $sql = "UPDATE {$this->db->quoteIdentifier($this->tableName)} set $setFields";

        if (!empty($condition)) {
            $sql .= ' WHERE ' . $condition;
            $sqlParams = array_merge($sqlParams, $params);
        }

        return $this->db->update($sql, $sqlParams);
    }

    /**
     * delete record from table
     *
     * @param string $condition The query condition. e.g. 'id=2 and uname="jack"' or 'id=? and uname=?'
     * @param array|string|null $params params which will be used in prepared statement.
     *        String: if you just need one parameter in above prepared statement. e.g. '1111'
     *        Array: array(2, 'jack') or array(':id'=>2, ':uname'=>'jack')
     *
     * @return int row nums if delete successful, else SqlException will be thrown
     */
    public function delete(string $condition = '', array|string|null $params = null): int
    {
        $sql = "DELETE FROM {$this->db->quoteIdentifier($this->tableName)}";

        if (!empty($condition)) {
            if (!is_null($params) && !is_array($params)) { //using prepared statement.
                $params = [$params];
            }
            $sql .= ' WHERE ' . $condition;
        }

        return $this->db->delete($sql, $params);
    }

    /**
     * execute an insert/update/delete sql clause directly,
     * @param string $sql sql clause
     * @param array $params
     * @return int affected rows
     */
    public function exec(string $sql, array $params = []): int
    {
        return $this->db->affectingStatement($sql, $params);
    }
}