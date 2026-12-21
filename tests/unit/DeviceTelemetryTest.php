<?php

use App\Services\Contracts\StateStore;
use App\Services\DeviceTelemetryService;
use App\Services\DeviceAuthService;
use App\Services\DeviceCommandService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Devices;
use Config\Robot;

/**
 * @internal
 */
final class TelemetryTestInMemoryStore implements StateStore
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
final class DeviceTelemetryTest extends CIUnitTestCase
{
    private function store(): TelemetryTestInMemoryStore
    {
        return new TelemetryTestInMemoryStore([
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

    public function testIngestAcceptsValidReadings(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Soil Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        $result = $telemetry->ingest($device, [
            'device_time' => date(DATE_ATOM),
            'readings' => [
                ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 45.5],
            ],
        ]);

        $this->assertTrue($result['ok']);
        $this->assertEquals(1, $result['accepted']);
        $this->assertEquals(0, count($result['rejected']));
    }

    public function testIngestRejectsInvalidModule(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Soil Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        // Device bound to irrigation but sending flood data
        $result = $telemetry->ingest($device, [
            'readings' => [
                ['module' => 'flood', 'metric' => 'level', 'value' => 50],
            ],
        ]);

        $this->assertTrue($result['ok']); // overall ok but reading rejected
        $this->assertEquals(0, $result['accepted']);
        $this->assertEquals(1, count($result['rejected']));
        $this->assertStringContainsString('not bound', $result['rejected'][0]['reason']);
    }

    public function testIngestRejectsInvalidMetric(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Soil Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        $result = $telemetry->ingest($device, [
            'readings' => [
                ['module' => 'irrigation', 'metric' => 'invalid_metric', 'value' => 50],
            ],
        ]);

        $this->assertEquals(0, $result['accepted']);
        $this->assertEquals(1, count($result['rejected']));
        $this->assertStringContainsString('Invalid module/metric', $result['rejected'][0]['reason']);
    }

    public function testIngestRejectsNonNumericValue(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Soil Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        $result = $telemetry->ingest($device, [
            'readings' => [
                ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 'not-a-number'],
            ],
        ]);

        $this->assertEquals(0, $result['accepted']);
        $this->assertEquals(1, count($result['rejected']));
        $this->assertStringContainsString('numeric', $result['rejected'][0]['reason']);
    }

    public function testIngestRejectsNonFiniteValue(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Soil Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        $result = $telemetry->ingest($device, [
            'readings' => [
                ['module' => 'irrigation', 'metric' => 'moisture', 'value' => NAN],
            ],
        ]);

        $this->assertEquals(0, $result['accepted']);
        $this->assertEquals(1, count($result['rejected']));
        $this->assertStringContainsString('finite', $result['rejected'][0]['reason']);
    }

    public function testIngestRejectsOutOfBoundsValue(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Soil Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        // Moisture must be 0-100
        $result = $telemetry->ingest($device, [
            'readings' => [
                ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 150],
            ],
        ]);

        $this->assertEquals(0, $result['accepted']);
        $this->assertEquals(1, count($result['rejected']));
        $this->assertStringContainsString('outside allowed range', $result['rejected'][0]['reason']);
    }

    public function testIngestUpdatesModuleState(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Soil Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        $telemetry->ingest($device, [
            'readings' => [
                ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 42.5],
            ],
        ]);

        $state = $store->read();
        $this->assertEquals(42.5, $state['irrigation']['moisture']);
        $this->assertNotNull($state['irrigation']['last_reading_at']);
        $this->assertCount(1, $state['irrigation']['history']);
    }

    public function testIngestMultipleReadings(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Env Sensor', 'sensor_node', 'environment');
        $device = $prov['device'];

        $result = $telemetry->ingest($device, [
            'readings' => [
                ['module' => 'environment', 'metric' => 'temperature', 'value' => 25.0],
                ['module' => 'environment', 'metric' => 'humidity', 'value' => 65.0],
            ],
        ]);

        $this->assertEquals(2, $result['accepted']);
        $state = $store->read();
        $this->assertEquals(25.0, $state['environment']['temperature']);
        $this->assertEquals(65.0, $state['environment']['humidity']);
    }

    public function testClockSkewValidation(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Soil Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        // Future time beyond skew
        $futureTime = date(DATE_ATOM, time() + 60); // 60 seconds in future, max skew is 30
        $result = $telemetry->ingest($device, [
            'device_time' => $futureTime,
            'readings' => [
                ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 50],
            ],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('clock skew', $result['rejected'][0]['reason']);
    }

    public function testGetPendingCommands(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);

        $prov = $this->provisionDevice($store, 'Actuator', 'actuator', 'irrigation');
        $device = $prov['device'];

        // Add a command manually
        $store->transact(static function (array &$state) use ($device): void {
            $state['device_commands']['cmd-1'] = [
                'id' => 'cmd-1',
                'device_id' => $device['id'],
                'module' => 'irrigation',
                'action' => 'pump_on',
                'payload' => null,
                'status' => 'pending',
                'created_at' => date('Y-m-d H:i:s'),
                'delivered_at' => null,
                'acked_at' => null,
                'expires_at' => date('Y-m-d H:i:s', strtotime('+60 seconds')),
                'result' => null,
            ];
        });

        $commands = $telemetry->getPendingCommands($device['id']);
        $this->assertCount(1, $commands);
        $this->assertEquals('cmd-1', $commands[0]['id']);
    }

    public function testDevicesConfigRetentionAndSilenceBounds(): void
    {
        $config = new Devices();
        $this->assertSame(30, $config->readingRetentionDays);
        $this->assertSame(30, $config->minMaxSilenceSeconds);
        $this->assertSame(3600, $config->maxMaxSilenceSeconds);
        $this->assertSame(30, $config->maxClockSkewSeconds);
        $this->assertArrayHasKey('irrigation', $config->modules);
        $this->assertSame('moisture', array_key_first($config->metricsForModule('irrigation')));
    }

    public function testIngestRejectsEmptyOrMalformedReadings(): void
    {
        $store = $this->store();
        $telemetry = new DeviceTelemetryService($store);
        $prov = $this->provisionDevice($store, 'Soil Sensor', 'sensor_node', 'irrigation');
        $device = $prov['device'];

        $empty = $telemetry->ingest($device, ['readings' => []]);
        $this->assertFalse($empty['ok']);
        $this->assertSame(0, $empty['accepted']);
        $this->assertNotSame([], $empty['rejected']);

        $objectForm = $telemetry->ingest($device, [
            'readings' => ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 50],
        ]);
        $this->assertFalse($objectForm['ok']);

        $malformed = $telemetry->ingest($device, [
            'readings' => [
                'not-an-object',
                ['module' => ['x'], 'metric' => 'moisture', 'value' => 50],
                ['module' => 'irrigation', 'metric' => 'moisture', 'value' => 50.5],
            ],
        ]);
        $this->assertTrue($malformed['ok']);
        $this->assertSame(1, $malformed['accepted']);
        $this->assertCount(2, $malformed['rejected']);
        $this->assertStringContainsString('object', $malformed['rejected'][0]['reason']);
        $this->assertStringContainsString('strings', $malformed['rejected'][1]['reason']);
    }
}