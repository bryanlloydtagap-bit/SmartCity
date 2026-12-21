<?php

namespace App\Services\Contracts;

interface StateStore
{
    public function read(): array;

    public function transact(callable $operation): mixed;

    /**
     * Get the underlying database connection for direct SQL operations.
     * Returns null if not available (e.g., in-memory test stores).
     */
    public function connection(): ?\mysqli;
}
