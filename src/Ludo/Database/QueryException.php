<?php

namespace Ludo\Database;

use PDOException;
use Throwable;


/**
 * Query Exception
 *
 * @package Ludo\Database
 */
class QueryException extends PDOException
{
    /**
     * Create a new query exception instance.
     *
     * @param string $sql sql statement
     * @param array $params where parameters
     * @param Throwable $previous sql exception
     */
    public function __construct(
        protected readonly string $sql,
        protected readonly array $params,
        Throwable $previous,
    ) {
        parent::__construct('', 0, $previous);

        $this->code = $previous->getCode();
        $this->message = $this->formatMessage($sql, $params, $previous);

        if ($previous instanceof PDOException) {
            $this->errorInfo = $previous->errorInfo;
        }
    }

    /**
     * Format the SQL error message.
     *
     * @param string $sql sql statement
     * @param array $params where parameters
     * @param Throwable $previous sql exception
     * @return string
     */
    protected function formatMessage(string $sql, array $params, Throwable $previous): string
    {
        return $previous->getMessage() . ' (SQL: ' . str_replace_array('\?', $params, $sql) . ')';
    }

    /**
     * Get the SQL for the query.
     *
     * @return string
     */
    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * Get the params for the query.
     *
     * @return array
     */
    public function getParams(): array
    {
        return $this->params;
    }
}
