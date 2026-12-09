<?php

namespace App\Services\Contracts;

interface DeviceGateway
{
    public function state(): array;

    public function tick(): array;

    public function command(string $module, string $action, mixed $value = null): array;
}
