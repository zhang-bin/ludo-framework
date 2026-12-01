<?php

namespace Ludo\Database;

use Ludo\Support\ServiceProvider;
use Ludo\Database\Builders\BuilderFactory;
use Ludo\Database\Builders\Builder;
use Ludo\Database\Builders\JoinType;
use InvalidArgumentException;
use PDO;


/**
 * Class Dao
 *
 * @package Ludo\Database
 */
abstract class Dao
{
    /**
     * @var Connection $connection connection object
     */
    protected readonly Connection $connection;

    /**
     * @var Builder $builder immutable base builder, every query chains a fresh clone from it
     */
    protected readonly Builder $builder;

    /**
     * @param string $tblName table name
     * @param ?string $connectionName connection name
     */
    public function __construct(
        protected readonly string $tblName,
        ?string $connectionName = null,
    ) {
        $this->connection = ServiceProvider::getInstance()->getDBHandler($connectionName);
        $builderFactory = new BuilderFactory();
        $this->builder = $builderFactory->make($this->connection, $tblName);
    }

    /**
     * Insert data into DB
     *
     * @param array $arr array('field'=>value, 'field2'=>value2);
     * @return int Last insert id if insert successful, else SqlException will be thrown
     */
    public function add(array $arr): int
    {
        return $this->builder->insert($arr);
    }

    /**
     * Identical to LdBaseDao::add($arr);
     *
     * @param array $arr array('field'=>value, 'field2'=>value2);
     * @return int Last insert id if insert successful, else SqlException will be thrown
     */
    public function insert(array $arr): int
    {
        return $this->add($arr);
    }

    /**
     * Used for batch insert lots data into the table
     *
     * @param array $arr 2D array,
     *    assoc array:            array(array('field'=>value, 'field2'=>value2), array('field'=>value, 'field2'=>value2));
     *    or just indexed array:    array(array(value1, value2), array(value1, value2)); //if you use indexedNames, the 2nd argument "$fieldNames" must be passed.
     * @param array $fieldNames [Optional] only needed in indexed Data. field names for batch insert
     * @param bool $ignore
     * @return int true if insert successful, else SqlException will be thrown
     */
    public function batchInsert(array $arr, array $fieldNames = [], bool $ignore = false): int
    {
        if (empty($arr)) {
            return 0;
        }

        $keys = '(';
        if (!empty($fieldNames)) {
            if (is_array($fieldNames)) {
                $comma = '';
                foreach ($fieldNames as $field) {
                    $keys .= $comma . $this->connection->quoteIdentifier($field);
                    $comma = ',';
                }
            } else {
                $keys = $this->connection->quoteIdentifier($fieldNames);
            }
        } else {
            $fields = array_keys($arr[0]);
            $comma = '';
            foreach ($fields as $field) {
                $keys .= $comma . $this->connection->quoteIdentifier($field);
                $comma = ',';
            }
        }
        $keys .= ')';

        $sql = 'INSERT';
        if ($ignore) {
            $sql .= ' IGNORE ';
        }
        $sql .= ' INTO ' . $this->connection->quoteIdentifier($this->tblName) . " $keys VALUES ";

        $comma = '';
        $params = [];
        foreach ($arr as $a) {
            $sql .= $comma . '(';
            $comma2 = '';
            foreach ($a as $v) {
                $sql .= $comma2 . '?';
                $params[] = $v;
                $comma2 = ',';
            }
            $sql .= ')';
            $comma = ',';
        }

        $this->builder->exec($sql, $params);
        return $this->connection->lastInsertId();
    }

    /**
     * Update fields of object with id=$id
     *
     * @param int $id primary key of current table
     * @param array $arr update data
     * @return int affected row number
     */
    public function update(int $id, array $arr): int
    {
        return $this->updateWhere($arr, 'id = ?', [$id]);
    }

    /**
     * Update fields of object with some conditions
     *
     * @param array $newData update data
     * @param ?string $condition where condition
     * @param array $params where parameters
     * @return int affected row
     */
    public function updateWhere(array $newData, ?string $condition = null, array $params = []): int
    {
        return $this->builder->update($newData, $condition, $params);
    }

    /**
     * Delete record with id=$id
     *
     * @param int $id primary key of current table
     * @return int affected row
     */
    public function delete(int $id): int
    {
        return $this->deleteWhere('id = ?', [$id]);
    }

    /**
     * Delete record with condition
     *
     * @param string $condition where condition
     * @param array $params where parameters
     * @return int affected row
     */
    public function deleteWhere(string $condition, array $params = []): int
    {
        return $this->builder->delete($condition, $params);
    }

    /**
     * Get one row from table by ID
     *
     * @param int $id primary key of current table
     * @param string $fields fields needs to be fetched, comma separated
     * @param int $fetchMode pdo fetch mode
     * @return ?array key is field name and value is field value.
     */
    public function fetch(int $id, string $fields = '*', int $fetchMode = PDO::FETCH_ASSOC): ?array
    {
        return $this->builder->setField($fields)->where($this->tblName . '.id = ?', [$id])->fetch($fetchMode);
    }

    /**
     * Get one row from table by condition
     *
     * @param string $condition where condition
     * @param array $params where parameters
     * @param string $fields fields needs to be fetched, comma separated
     * @param int $fetchMode pdo fetch mode
     * @return ?array
     */
    public function find(string $condition, array $params, string $fields = '*', int $fetchMode = PDO::FETCH_ASSOC): ?array
    {
        return $this->builder->setField($fields)->where($condition, $params)->fetch($fetchMode);
    }

    /**
     * Get one column string from table by condition
     *
     * @param string $condition where condition
     * @param array $params where parameters
     * @param string $column column name
     * @return ?string
     */
    public function findColumn(string $condition, array $params, string $column): ?string
    {
        return $this->builder->onlyField($column)->where($condition, $params)->fetchColumn();
    }

    /**
     * Get one column string from table by id
     *
     * @param int $id primary key of current table
     * @param string $column column name
     * @return ?string
     */
    public function fetchColumn(int $id, string $column): ?string
    {
        return $this->builder->onlyField($column)->where($this->tblName . '.id = ?', [$id])->fetchColumn();
    }

    /**
     * Get record from table
     *
     * @param int $rows result row number
     * @param int $start result row start
     * @param string $order order statement
     * @param string $fields select fields
     * @param int $fetchMode pdo fetch mode
     * @return array
     */
    public function fetchAll(int $rows = 0, int $start = 0, string $order = '', string $fields = '*', int $fetchMode = PDO::FETCH_ASSOC): array
    {
        return $this->builder->field($fields)->limit($rows, $start)->orderby($order)->fetchAll($fetchMode);
    }

    /**
     * Get one column list from table
     *
     * @param string $fields select fields
     * @param int $rows result row number
     * @param int $start result row start
     * @param string $order order statement
     * @return array
     */
    public function fetchAllUnique(string $fields = '*', int $rows = 0, int $start = 0, string $order = ''): array
    {
        return $this->builder->field($fields)->limit($rows, $start)->orderby($order)->fetchAllUnique();
    }

    /**
     * Get record from table by condition
     *
     * @param array|string $condition where condition
     * @param int $rows result row number
     * @param int $start result row start
     * @param string $order order statement
     * @param string $fields select fields
     * @param int $fetchMode pdo fetch mode
     * @return array
     */
    public function findAll(array|string $condition = '', int $rows = 0, int $start = 0, string $order = '', string $fields = '*', int $fetchMode = PDO::FETCH_ASSOC): array
    {
        if (is_array($condition)) {
            $where = $condition[0];
            $params = $condition[1];
        } else {
            $where = $condition;
            $params = [];
        }
        return $this->builder->field($fields)->where($where, $params)->orderby($order)->limit($rows, $start)->fetchAll($fetchMode);
    }

    /**
     * Get one column list from table by condition
     *
     * @param array|string $condition where condition
     * @param string $fields select fields
     * @param int $rows result row number
     * @param int $start result row start
     * @param string $order order statement
     * @return array
     */
    public function findAllUnique(array|string $condition = '', string $fields = '*', int $rows = 0, int $start = 0, string $order = ''): array
    {
        if (is_array($condition)) {
            $where = $condition[0];
            $params = $condition[1];
        } else {
            $where = $condition;
            $params = [];
        }
        return $this->builder->field($fields)->where($where, $params)->orderby($order)->limit($rows, $start)->fetchAllUnique();
    }

    /**
     * Get key=>value formatted result from table
     *
     * @param array|string $condition where condition
     * @param string $fields select fields
     * @param int $rows result row number
     * @param int $start result row start
     * @param string $order order statement
     * @return array
     */
    public function findAllKvPair(array|string $condition = '', string $fields = '', int $rows = 0, int $start = 0, string $order = ''): array
    {
        if (is_array($condition)) {
            $where = $condition[0];
            $params = $condition[1];
        } else {
            $where = $condition;
            $params = [];
        }
        return $this->builder->field($fields)->where($where, $params)->orderby($order)->limit($rows, $start)->fetchAllKvPair();
    }

    /**
     * Count records
     *
     * @param string $condition where condition
     * @param array $params where parameters
     * @param string $distinctFields field(s) for count(DISTINCT ...), empty means count(*)
     * @return int
     */
    public function count(string $condition = '', array $params = [], string $distinctFields = ''): int
    {
        return $this->builder->where($condition, $params)->recordsCount($distinctFields);
    }

    /**
     * Check if the records exists according to the $condition.
     *
     * @param string $condition where condition
     * @param array $params where parameters
     * @return bool
     */
    public function exists(string $condition = '', array $params = []): bool
    {
        // recordsCount() replaces fields and drops limit/order, safe on a hasA() copy with joined fields
        return $this->builder->where($condition, $params)->recordsCount() > 0;
    }

    /**
     * Check if the records exists according to the $condition. if exists, return the row data.
     * result[0] is a bool value represent exists or not.
     * If exists, result[1] will store the "1st db row" result
     *
     * @param string $condition where condition
     * @param array $params where parameters
     * @param string $fields select fields
     * @return array list(exists, row) = Array(0=>true/false, 1=>rowArray/false)
     */
    public function existsRow(string $condition = '', array $params = [], string $fields = '*'): array
    {
        $row = $this->builder->setField($fields)->where($condition, $params)->fetch(PDO::FETCH_BOTH);
        $exists = !empty($row);
        return [$exists, $row];
    }

    /**
     * Return the max id from current table
     *
     * @return int the max id
     */
    public function maxId(): int
    {
        // qualify id with the main table: a bare id is ambiguous once hasA() joined another table
        return $this->builder->onlyField($this->tblName . '.id')->orderBy($this->tblName . '.id DESC')->limit(1)->fetchColumn();
    }

    /**
     * One-to-one relation.
     *
     * @param string $table table name [and alias] which need to be joined. e.g. User as Author
     * @param string $fields the fields you need to retrieve. default is all. E.G. Author uname as authorUname, Author password as password.
     * @param ?string $foreignKey ForeignKey field name. default is null which will use tableName+Id as its FK. eg. userId, productId
     * @param JoinType|string $joinType a JoinType case, or legacy short name [inner, left, right]. default is left.
     * @return Dao a copy of this dao with the relation joined, the original dao is left untouched
     */
    #[\NoDiscard]
    public function hasA(string $table, string $fields = '', ?string $foreignKey = null, JoinType|string $joinType = JoinType::Left): Dao
    {
        //if $table have alias like ('User  author'), extract the table name and alias.
        if (str_contains($table, ' ')) {
            $tmp = preg_split('/\s+/', str_replace(' as ', ' ', $table));
            $tblName = $tmp[0];
            $tblAlias = $tmp[1];
        } else {
            $tblName = $table;
            $tblAlias = $table;
        }

        $foreignKey = $foreignKey ?: lcfirst($tblName) . 'Id';
        $foreignKey = $this->connection->quoteIdentifier($foreignKey);
        if (is_string($joinType)) {
            $upper = strtoupper($joinType);
            $joinType = JoinType::tryFrom($upper) ?? JoinType::tryFrom($upper . ' JOIN');
            if (is_null($joinType)) {
                throw new InvalidArgumentException(sprintf('Unsupported join type [%s]', $upper));
            }
        }

        $tblName = $this->connection->quoteIdentifier($tblName);
        return clone($this, [
            'builder' => $this->builder->join("$tblName $tblAlias", "$this->tblName.$foreignKey=$tblAlias.id", $fields, $joinType),
        ]);
    }

    /**
     * Start a new database transaction.
     *
     * @param bool $switchConnection 事务开启后，如果该值为true，那么事务内的查询操作会切换到主库
     */
    public function beginTransaction(bool $switchConnection = true): void
    {
        $this->connection->beginTransaction($switchConnection);
    }

    /**
     * Commit transaction
     */
    public function commit(): void
    {
        $this->connection->commit();
    }

    /**
     * Rollback transaction
     */
    public function rollback(): void
    {
        $this->connection->rollback();
    }

    /**
     * Get last executed sql statement, or the sql preview of a given builder
     *
     * @param ?Builder $builder builder object
     * @return string
     */
    public function lastSql(?Builder $builder = null): string
    {
        if (!is_null($builder)) {
            return $builder->toSql();
        }
        return $this->connection->getLastQuery() ?? '';
    }

    /**
     * Return the slave table handler object
     *
     * @return Builder
     */
    #[\NoDiscard]
    public function tbl(): Builder
    {
        return $this->builder;
    }

    /**
     * Get current table name
     *
     * @return string
     */
    public function tblName(): string
    {
        return $this->tblName;
    }

    /**
     * Truncate table
     */
    public function truncate(): void
    {
        $this->connection->statement('TRUNCATE ' . $this->tblName);
    }

    /**
     * Show create table
     *
     * @return string
     */
    public function showCreate(): string
    {
        return $this->connection->select('SHOW CREATE TABLE ' . $this->tblName)[0]['Create Table'];
    }
}
