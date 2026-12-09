<?php

namespace App\Services\Contracts;

interface StateStore
{
    public function read(): array;

    public function transact(callable $operation): mixed;
}
