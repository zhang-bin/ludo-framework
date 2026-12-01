<?php

namespace Ludo\Database;

use Ludo\Support\Facades\Config;
use Ludo\Support\ServiceProvider;
use PDO;
use Closure;
use Throwable;


/**
 * Database Connection
 *
 * @package Ludo\Database
 */
class Connection
{
    /**
     * @var PDO $pdo The active PDO connection.
     */
    protected PDO $pdo;

    /**
     * @var ?PDO $readPdo The active PDO connection used for reads.
     */
    protected ?PDO $readPdo = null;

    /**
     * Decide select SQL whether to switch main PDO connection default select use read pdo
     *
     * @var bool $switchConnection
     */
    protected bool $switchConnection = false;

    /**
     * @var array $queryLog All the queries run against the connection.
     */
    protected array $queryLog = [];

    /**
     * @var ?string $lastQuery The last query run against the connection, regardless of debug mode.
     *
     * Coroutine safety: under Swoole each coroutine gets its own ServiceProvider
     * (keyed by Coroutine::getCid()), hence its own DatabaseManager and Connection,
     * so this mutable state is never shared between coroutines on the framework path.
     * A Connection manually shared across coroutines is NOT protected.
     */
    protected ?string $lastQuery = null;

    /**
     * @var int $fetchMode Deprecated default fetch mode, only used when select()/selectOne() get no explicit mode.
     */
    protected int $fetchMode = PDO::FETCH_ASSOC;

    /**
     * @var mixed $fetchArgument Deprecated default fetch argument (column index, class name, ...).
     * Null means no argument; PHP 8.5 rejects redundant arguments for modes like PDO::FETCH_ASSOC.
     */
    protected mixed $fetchArgument = null;

    /**
     * @var string $database The name of the connected database.
     */
    protected string $database;

    /**
     * Create a new database connection instance.
     *
     * @param PDO $pdo pdo object
     * @param string $database database name
     * @param string $tablePrefix prefix of table name
     * @param array $config connection config
     */
    public function __construct(
        PDO $pdo,
        string $database = '',
        protected readonly string $tablePrefix = '',
        protected readonly array $config = [],
    ) {
        $this->pdo = $pdo;
        $this->database = $database;
    }

    /**
     * Run a select statement and return a single column result.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @return mixed
     */
    public function selectColumn(string $query, array $params = []): mixed
    {
        return $this->run($query, $params, function ($me, $query, $params) {
            /**
             * @var Connection $me
             */
            $statement = $me->getReadPdo()->prepare($query);
            $statement->execute($params);
            return $statement->fetchColumn();
        });
    }

    /**
     * Run a select statement and return a single result.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @param ?int $fetchMode pdo fetch mode for this query, null falls back to the deprecated connection default
     * @param mixed $fetchArgument fetch argument (column index, class name, ...), only used with an explicit $fetchMode
     * @return mixed
     */
    public function selectOne(string $query, array $params = [], ?int $fetchMode = null, mixed $fetchArgument = null): mixed
    {
        return $this->run($query, $params, function ($me, $query, $params) use ($fetchMode, $fetchArgument) {
            /**
             * @var Connection $me
             */
            $statement = $me->getReadPdo()->prepare($query);
            $statement->execute($params);
            if (is_null($fetchMode)) {
                $fetchMode = $me->getFetchMode();
                $fetchArgument = $me->getFetchArgument();
            }
            if (is_null($fetchArgument)) {
                return $statement->fetch($fetchMode);
            }
            $statement->setFetchMode($fetchMode, $fetchArgument);
            return $statement->fetch();
        });
    }

    /**
     * Run a select statement against the database.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @param ?int $fetchMode pdo fetch mode for this query, null falls back to the deprecated connection default
     * @param mixed $fetchArgument fetch argument (column index, class name, ...), only used with an explicit $fetchMode
     * @return array
     */
    public function select(string $query, array $params = [], ?int $fetchMode = null, mixed $fetchArgument = null): array
    {
        return $this->run($query, $params, function ($me, $query, $params) use ($fetchMode, $fetchArgument) {
            /**
             * @var Connection $me
             */
            $statement = $me->getReadPdo()->prepare($query);
            $statement->execute($params);
            if (is_null($fetchMode)) {
                $fetchMode = $me->getFetchMode();
                $fetchArgument = $me->getFetchArgument();
            }
            if (is_null($fetchArgument)) {
                return $statement->fetchAll($fetchMode);
            }
            return $statement->fetchAll($fetchMode, $fetchArgument);
        });
    }

    /**
     * Run an insert statement against the database.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @return bool
     */
    public function insert(string $query, array $params = []): bool
    {
        return $this->statement($query, $params);
    }

    /**
     * Run an update statement against the database.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @return int affected row
     */
    public function update(string $query, array $params = []): int
    {
        return $this->affectingStatement($query, $params);
    }

    /**
     * Run a delete statement against the database.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @return int affected row
     */
    public function delete(string $query, array $params = []): int
    {
        return $this->affectingStatement($query, $params);
    }

    /**
     * Execute an SQL statement and return the boolean result.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @return bool
     */
    public function statement(string $query, array $params = []): bool
    {
        return $this->run($query, $params, function ($me, $query, $params) {
            /**
             * @var Connection $me
             */
            return $me->getPdo()->prepare($query)->execute($params);
        });
    }

    /**
     * Run an SQL statement and get the number of rows affected.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @return int
     */
    public function affectingStatement(string $query, array $params = []): int
    {
        return $this->run($query, $params, function ($me, $query, $params) {
            /**
             * @var Connection $me
             */
            $statement = $me->getPdo()->prepare($query);
            $statement->execute($params);
            return $statement->rowCount();
        });
    }

    /**
     * Run a raw, unprepared query against the PDO connection.
     *
     * @param string $query sql statement
     * @return bool
     */
    public function unprepared(string $query): bool
    {
        return $this->run($query, [], function ($me, $query) {
            /**
             * @var Connection $me
             */
            return (bool)$me->getPdo()->exec($query);
        });
    }

    /**
     * Get last insert id
     *
     * @param string $name Name of the sequence object from which the ID should be returned.
     * @return int insert id
     */
    public function lastInsertId(string $name = 'id'): int
    {
        return $this->getPdo()->lastInsertId($name);
    }

    /**
     * Start a new database transaction.
     *
     * @param bool $switchConnection after start a transaction, select query will switch to write connection if it's set true
     */
    public function beginTransaction(bool $switchConnection): void
    {
        $this->switchConnection = $switchConnection;
        $this->pdo->beginTransaction();
    }

    /**
     * Commit the active database transaction.
     *
     * @return void
     */
    public function commit(): void
    {
        $this->switchConnection = false;
        $this->pdo->commit();
    }

    /**
     * Rollback the active database transaction.
     *
     * @return void
     */
    public function rollBack(): void
    {
        $this->switchConnection = false;
        $this->pdo->rollBack();
    }

    /**
     * Run a SQL statement and log its execution context.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @param Closure $callback sql callback
     * @return mixed
     *
     * @throws QueryException
     */
    protected function run(string $query, array $params, Closure $callback): mixed
    {
        $start = microtime(true);
        $this->lastQuery = $query;

        // To execute the statement, we'll simply call the callback, which will actually
        // run the SQL against the PDO connection. Then we can calculate the time it
        // took to execute and log the query SQL, bindings and time in our memory.
        $err = '';
        try {
            return $callback($this, $query, $params);
        } catch (Throwable $e) {
            $err = $e->getMessage();
            if (str_contains($err, 'server has gone away')) {//if mysql server has gone away, try reconnect
                $dbManager = ServiceProvider::getInstance()->getDBManagerHandler();

                //because we didn't know current connection belongs to whom, so we reconnect all connections
                $connections = $dbManager->getConnections();
                foreach ($connections as $name => $connection) {
                    $dbManager->reconnect($name);
                }

                return $callback($this, $query, $params);
            }
            $time = '[' . date('Y-m-d H:i:s') . ']    ';
            error_log($time . $e->getTraceAsString());
            throw new QueryException($query, $params, $e);
        } finally {
            // Once we have run the query we will calculate the time that it took to run and
            // then log the query, bindings, and execution time, so we will report them on
            // the event that the developer needs them. We'll log time in milliseconds.
            $time = $this->getElapsedTime($start);

            $this->logQuery($query, $params, $time, $err);
        }
    }

    /**
     * Log a query in the connection's query log.
     *
     * @param string $query sql statement
     * @param array $params where parameters
     * @param ?float $time sql execute time
     * @param ?string $err error message
     * @return void
     */
    public function logQuery(string $query, array $params, ?float $time = null, ?string $err = null): void
    {
        if (!Config::get('app.debug')) {
            return;
        }

        $this->queryLog[] = compact('query', 'params', 'time', 'err');
    }

    /**
     * Get the last query run against the connection.
     *
     * @return ?string sql statement, null if no query has run yet
     */
    public function getLastQuery(): ?string
    {
        return $this->lastQuery;
    }

    /**
     * Get the elapsed time since a given starting point.
     *
     * @param float $start sql execute start time
     * @return float
     */
    protected function getElapsedTime(float $start): float
    {
        return microtime(true) - $start;
    }

    /**
     * Get the current PDO connection.
     *
     * @return PDO
     */
    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Get the current PDO connection used for reading.
     *
     * @return PDO
     */
    public function getReadPdo(): PDO
    {
        return $this->switchConnection ? $this->pdo : ($this->readPdo ?: $this->pdo);
    }

    /**
     * Set the PDO connection.
     *
     * @param PDO $pdo pdo object
     * @return Connection
     */
    public function setPdo(PDO $pdo): Connection
    {
        $this->pdo = $pdo;
        return $this;
    }

    /**
     * Set the PDO connection used for reading.
     *
     * @param PDO $pdo pdo object
     * @return Connection
     */
    public function setReadPdo(PDO $pdo): Connection
    {
        $this->readPdo = $pdo;
        return $this;
    }

    /**
     * Get the database connection name.
     *
     * @return ?string
     */
    public function getName(): ?string
    {
        return $this->getConfig('name');
    }

    /**
     * Get an option from the configuration options.
     *
     * @param string $option config option
     * @return mixed
     */
    public function getConfig(string $option): mixed
    {
        return array_get($this->config, $option);
    }

    /**
     * Get the PDO driver name.
     *
     * @return string
     */
    public function getDriverName(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /**
     * Get the default fetch mode for the connection.
     *
     * @return int
     */
    public function getFetchMode(): int
    {
        return $this->fetchMode;
    }

    /**
     * Set the default fetch mode for the connection.
     *
     * @deprecated pass $fetchMode to select()/selectOne() per query instead
     * @param int $fetchMode pdo fetch mode
     * @return void
     */
    public function setFetchMode(int $fetchMode): void
    {
        $this->fetchMode = $fetchMode;
    }

    /**
     * Get the default fetch argument for the connection.
     *
     * @return mixed
     */
    public function getFetchArgument(): mixed
    {
        return $this->fetchArgument;
    }

    /**
     * Set the default fetch argument for the connection.
     *
     * @deprecated pass $fetchArgument to select()/selectOne() per query instead
     * @param mixed $fetchArgument fetch argument (column index, class name, ...)
     * @return void
     */
    public function setFetchArgument(mixed $fetchArgument = null): void
    {
        $this->fetchArgument = $fetchArgument;
    }

    /**
     * Get the name of the connected database.
     *
     * @return string
     */
    public function getDatabaseName(): string
    {
        return $this->database;
    }

    /**
     * Set the name of the connected database.
     *
     * @param string $database database name
     * @return void
     */
    public function setDatabaseName(string $database): void
    {
        $this->database = $database;
    }

    /**
     * Get the table prefix for the connection.
     *
     * @return string
     */
    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /**
     * Quote identifier
     *
     * @param string $str string will to be quoted
     * @return string
     */
    public function quoteIdentifier(string $str): string
    {
        $str = trim($str, '`');
        return "`$str`";
    }
}
