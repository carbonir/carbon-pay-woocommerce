<?php

namespace Carbon\Pay\Tests;

/**
 * The part of wpdb that Payment\OrderLock uses. Answers every query with $result.
 */
final class FakeLockDb
{
    /** @var string */
    public $prefix = 'wp_';

    /** @var string[] */
    public $queries = [];

    /** @var string|null */
    private $result;

    public function __construct(?string $result)
    {
        $this->result = $result;
    }

    public function prepare(string $query, ...$args): string
    {
        return vsprintf($query, $args);
    }

    public function get_var(string $query): ?string
    {
        $this->queries[] = $query;

        return $this->result;
    }
}
