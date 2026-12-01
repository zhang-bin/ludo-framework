<?php

namespace Ludo\Database\Builders;

/**
 * SQL join type
 *
 * @package Ludo\Database\Builders
 */
enum JoinType: string
{
    case Left = 'LEFT JOIN';
    case Inner = 'INNER JOIN';
    case Right = 'RIGHT JOIN';
}