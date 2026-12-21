<?php

use App\Services\Contracts\StateStore;
use App\Services\DeviceAuthService;
use App\Services\DeviceCommandService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Devices;
use Config\Robot;

/**
 * @internal
 */
final class CommandTestInMemoryStore implements StateStore
{
    public function __construct(public array $data)
    {
    }

    public function read(): array
    {
        return $this->data;
    }

    public function transact(callable $operation): mixed
    {
        return $operation($this->data);
    }

    public function connection(): ?\mysqli
    {
        return null;
    }
}

/**
 * @internal
 */
final class DeviceCommandTest extends CIUnitTestCase
{
    private function store(): CommandTestInMemoryStore
    {
        return new CommandTestInMemoryStore([
            'products' => [
                'crop_a' => [
                    'id' => 'crop_a',
                    'name' => 'Placeholder crop',
                    'unit' => 'kg',
                    'stock' => 5,
                    'reserved' => 0,
                    'active' => true,
                    'archived_at' => null,
                ],
            ],
            'activity' => [],
            'notifications' => [],
            'devices' => [],
            'settings' => ['simulation_enabled' => true, 'tick_seconds' => 5, 'module_modes' => []],
            'flood' => ['level' => 34, 'warn' => 60, 'critical' => 82, 'safe' => 40, 'pump' => false, 'auto' => true, 'alarm' => false, 'history' => [], 'last_reading_at' => null],
            'irrigation' => ['moisture' => 56, 'minimum' => 30, 'stop_at' => 62, 'pump' => false, 'auto' => true, 'water_litres' => 0, 'history' => [], 'last_reading_at' => null],
            'environment' => ['temperature' => 26.4, 'humidity' => 68, 'history' => [], 'last_reading_at' => null],
            'device_commands' => [],
        ]);
    }

    private function provisionDevice(StateStore $store, string $name, string $type, string $module): array
    {
        $auth = new DeviceAuthService($store);
        return $auth->provisionDevice(['name' => $name, 'type' => $type, 'module' => $module]);
    }

    public function testEnqueueCommand(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        $result = $cmd->enqueueCommand($device['id'], 'irrigation', [
            'action' => 'pump_on',
            'payload' => [],
        ]);

        $this->assertTrue($result['ok']);
        $this->assertNotEmpty($result['command_id']);

        $state = $store->read();
        $this->assertArrayHasKey($result['command_id'], $state['device_commands']);
        $this->assertEquals('pending', $state['device_commands'][$result['command_id']]['status']);
    }

    public function testEnqueueCommandValidatesDevice(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        // Non-existent device
        $result = $cmd->enqueueCommand('non-existent', 'irrigation', ['action' => 'pump_on']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('not found', $result['error']);

        // Inactive device
        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];
        $store->transact(static function (array &$state) use ($device): void {
            $state['devices'][$device['id']]['active'] = false;
        });
        $result = $cmd->enqueueCommand($device['id'], 'irrigation', ['action' => 'pump_on']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('inactive', $result['error']);

        // Wrong module
        $store->transact(static function (array &$state) use ($device): void {
            $state['devices'][$device['id']]['active'] = true;
        });
        $result = $cmd->enqueueCommand($device['id'], 'flood', ['action' => 'pump_on']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('not bound', $result['error']);
    }

    public function testAcknowledgeCommandAppliesState(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        $enqueue = $cmd->enqueueCommand($device['id'], 'irrigation', ['action' => 'pump_on']);
        $commandId = $enqueue['command_id'];

        // Ack the command
        $result = $cmd->acknowledgeCommand($device, ['id' => $commandId, 'status' => 'acked']);
        $this->assertTrue($result['ok']);

        // State should be updated
        $state = $store->read();
        $this->assertTrue($state['irrigation']['pump']);
        $this->assertFalse($state['irrigation']['auto']);
        $this->assertEquals('acked', $state['device_commands'][$commandId]['status']);
    }

    public function testAcknowledgeFailedCommandNotifies(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        $enqueue = $cmd->enqueueCommand($device['id'], 'irrigation', ['action' => 'pump_on']);
        $commandId = $enqueue['command_id'];

        $result = $cmd->acknowledgeCommand($device, ['id' => $commandId, 'status' => 'failed']);
        $this->assertTrue($result['ok']);

        $state = $store->read();
        // State should NOT be changed for failed ack
        $this->assertFalse($state['irrigation']['pump']);
        $this->assertEquals('failed', $state['device_commands'][$commandId]['status']);
        // Should have notification
        $this->assertNotEmpty($state['notifications']);
    }

    public function testAcknowledgeRejectsInvalidStatus(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        $enqueue = $cmd->enqueueCommand($device['id'], 'irrigation', ['action' => 'pump_on']);
        $commandId = $enqueue['command_id'];

        $result = $cmd->acknowledgeCommand($device, ['id' => $commandId, 'status' => 'invalid']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Invalid ack payload', $result['error']);
    }

    public function testAcknowledgeRejectsAlreadyFinalized(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        $enqueue = $cmd->enqueueCommand($device['id'], 'irrigation', ['action' => 'pump_on']);
        $commandId = $enqueue['command_id'];

        // First ack
        $cmd->acknowledgeCommand($device, ['id' => $commandId, 'status' => 'acked']);

        // Second ack should fail
        $result = $cmd->acknowledgeCommand($device, ['id' => $commandId, 'status' => 'acked']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('already finalized', $result['error']);
    }

    public function testGetPendingCommandsFiltersExpired(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        // Add expired command
        $store->transact(static function (array &$state) use ($device): void {
            $state['device_commands']['cmd-expired'] = [
                'id' => 'cmd-expired',
                'device_id' => $device['id'],
                'module' => 'irrigation',
                'action' => 'pump_on',
                'payload' => null,
                'status' => 'pending',
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 minutes')),
                'delivered_at' => null,
                'acked_at' => null,
                'expires_at' => date('Y-m-d H:i:s', strtotime('-1 minute')),
                'result' => null,
            ];
            $state['device_commands']['cmd-valid'] = [
                'id' => 'cmd-valid',
                'device_id' => $device['id'],
                'module' => 'irrigation',
                'action' => 'pump_off',
                'payload' => null,
                'status' => 'pending',
                'created_at' => date('Y-m-d H:i:s'),
                'delivered_at' => null,
                'acked_at' => null,
                'expires_at' => date('Y-m-d H:i:s', strtotime('+1 minute')),
                'result' => null,
            ];
        });

        $commands = $cmd->getPendingCommandsForDevice($device['id']);
        $this->assertCount(1, $commands);
        $this->assertEquals('cmd-valid', $commands[0]['id']);
    }

    public function testSweepExpired(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        // Add expired command
        $store->transact(static function (array &$state) use ($device): void {
            $state['device_commands']['cmd-expired'] = [
                'id' => 'cmd-expired',
                'device_id' => $device['id'],
                'module' => 'irrigation',
                'action' => 'pump_on',
                'payload' => null,
                'status' => 'pending',
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 minutes')),
                'delivered_at' => null,
                'acked_at' => null,
                'expires_at' => date('Y-m-d H:i:s', strtotime('-1 minute')),
                'result' => null,
            ];
        });

        $result = $cmd->sweepExpired();
        $this->assertTrue($result['ok']);
        $this->assertEquals(1, $result['expired']);

        $state = $store->read();
        $this->assertEquals('expired', $state['device_commands']['cmd-expired']['status']);
    }

    public function testGetCommandHistory(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        $cmd->enqueueCommand($device['id'], 'irrigation', ['action' => 'pump_on']);
        $cmd->enqueueCommand($device['id'], 'irrigation', ['action' => 'pump_off']);

        $history = $cmd->getCommandHistory($device['id']);
        $this->assertCount(2, $history);
        // Should be sorted newest first (both have same timestamp, so order may vary)
        $actions = array_column($history, 'action');
        $this->assertEquals(['pump_on', 'pump_off'], $actions);
    }

    public function testPruneFinalizedCommandsKeepsNewestAndActive(): void
    {
        $store = $this->store();
        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        $state = $store->read();
        $state['device_commands'] = [];
        for ($i = 0; $i < 205; $i++) {
            $id = sprintf('fin-%03d', $i);
            $state['device_commands'][$id] = [
                'id' => $id,
                'device_id' => $device['id'],
                'module' => 'irrigation',
                'action' => 'pump_off',
                'payload' => null,
                'status' => ['acked', 'failed', 'expired'][$i % 3],
                'created_at' => gmdate('Y-m-d H:i:s', strtotime('2020-01-01 00:00:00 UTC') + $i),
                'delivered_at' => null,
                'acked_at' => null,
                'expires_at' => null,
                'result' => null,
            ];
        }
        $state['device_commands']['pending-1'] = [
            'id' => 'pending-1',
            'device_id' => $device['id'],
            'module' => 'irrigation',
            'action' => 'pump_on',
            'payload' => null,
            'status' => 'pending',
            'created_at' => '2026-01-01 00:00:00',
            'delivered_at' => null,
            'acked_at' => null,
            'expires_at' => '2026-01-01 00:01:00',
            'result' => null,
        ];
        $state['device_commands']['delivered-1'] = [
            'id' => 'delivered-1',
            'device_id' => $device['id'],
            'module' => 'irrigation',
            'action' => 'pump_off',
            'payload' => null,
            'status' => 'delivered',
            'created_at' => '2026-01-01 00:00:00',
            'delivered_at' => '2026-01-01 00:00:01',
            'acked_at' => null,
            'expires_at' => '2026-01-01 00:01:00',
            'result' => null,
        ];
        $notificationsBefore = $state['notifications'];
        $activityBefore = $state['activity'];

        $removed = DeviceCommandService::pruneFinalizedCommands($state);

        $this->assertSame(5, $removed);
        $finalized = array_filter(
            $state['device_commands'],
            static fn (array $cmd): bool => in_array($cmd['status'], ['acked', 'failed', 'expired'], true),
        );
        $this->assertCount(200, $finalized);
        $this->assertArrayNotHasKey('fin-000', $state['device_commands']);
        $this->assertArrayHasKey('fin-204', $state['device_commands']);
        $this->assertArrayHasKey('pending-1', $state['device_commands']);
        $this->assertArrayHasKey('delivered-1', $state['device_commands']);
        $this->assertSame('pending', $state['device_commands']['pending-1']['status']);
        $this->assertSame('delivered', $state['device_commands']['delivered-1']['status']);
    }

    public function testPruneFinalizedCommandsEmitsNoNotifications(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);
        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        // Seed old finalized history first, then enqueue (which prunes).
        $store->transact(static function (array &$state) use ($device): void {
            for ($i = 0; $i < 205; $i++) {
                $id = sprintf('old-%03d', $i);
                $state['device_commands'][$id] = [
                    'id' => $id,
                    'device_id' => $device['id'],
                    'module' => 'irrigation',
                    'action' => 'pump_off',
                    'payload' => null,
                    'status' => 'acked',
                    'created_at' => '2020-01-01 00:00:00',
                    'delivered_at' => '2020-01-01 00:00:01',
                    'acked_at' => '2020-01-01 00:00:02',
                    'expires_at' => '2020-01-01 00:01:00',
                    'result' => null,
                ];
            }
        });
        $before = $store->read();
        $notificationsBefore = count($before['notifications']);
        $activityBefore = count($before['activity']);

        $result = $cmd->enqueueCommand($device['id'], 'irrigation', ['action' => 'pump_on']);
        $this->assertTrue($result['ok']);

        $after = $store->read();
        $this->assertCount(200, array_filter(
            $after['device_commands'],
            static fn (array $command): bool => $command['status'] === 'acked',
        ));
        $this->assertArrayHasKey($result['command_id'], $after['device_commands']);
        $this->assertCount($notificationsBefore, $after['notifications']);
        $this->assertCount($activityBefore, $after['activity']);
    }

    public function testGetDeviceReadings(): void
    {
        $store = $this->store();
        $cmd = new DeviceCommandService($store);

        $prov = $this->provisionDevice($store, 'Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        // Add some readings via direct DB (since we use in-memory, we can't use the DB)
        // This test mainly checks the method exists and returns array
        $readings = $cmd->getDeviceReadings($device['id'], null, null, null);
        $this->assertIsArray($readings);
    }
}