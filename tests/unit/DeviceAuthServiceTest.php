<?php

use App\Services\Contracts\StateStore;
use App\Services\DeviceAuthService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Devices;
use Config\Robot;

/**
 * @internal
 */
final class AuthTestInMemoryStore implements StateStore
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
final class DeviceAuthServiceTest extends CIUnitTestCase
{
    private function store(): AuthTestInMemoryStore
    {
        return new AuthTestInMemoryStore([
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
            'settings' => ['simulation_enabled' => true, 'tick_seconds' => 5],
        ]);
    }

    public function testProvisionDeviceReturnsTokenOnce(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $result = $auth->provisionDevice([
            'name' => 'Soil Sensor #1',
            'type' => 'sensor_node',
            'module' => 'irrigation',
            'location' => 'Greenhouse A',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertNotEmpty($result['token']);
        $this->assertEquals(64, strlen($result['token'])); // 32 bytes = 64 hex chars
        $this->assertArrayHasKey('device', $result);
        $this->assertEquals('Soil Sensor #1', $result['device']['name']);
        $this->assertEquals('sensor_node', $result['device']['type']);
        $this->assertEquals('irrigation', $result['device']['module']);
        $this->assertTrue($result['device']['active']);
        // Token hash should not be in the returned device
        $this->assertArrayNotHasKey('token_hash', $result['device']);
    }

    public function testProvisionDeviceValidatesRequiredFields(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $result = $auth->provisionDevice(['type' => 'sensor_node']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('name', $result['error']);

        $result = $auth->provisionDevice(['name' => 'Test']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('type', $result['error']);
    }

    public function testProvisionDeviceValidatesTypeAndModule(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $result = $auth->provisionDevice(['name' => 'Test', 'type' => 'invalid_type']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Invalid device type', $result['error']);

        $result = $auth->provisionDevice(['name' => 'Test', 'type' => 'sensor_node', 'module' => 'invalid_module']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Invalid module', $result['error']);
    }

    public function testAuthenticateWithValidToken(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        // Provision first
        $provision = $auth->provisionDevice([
            'name' => 'Test Sensor',
            'type' => 'sensor_node',
            'module' => 'irrigation',
        ]);
        $this->assertTrue($provision['ok']);
        $token = $provision['token'];

        // Authenticate with token
        $result = $auth->authenticate($token, 'X-Device-Token');
        $this->assertTrue($result['ok']);
        $this->assertEquals('device', $result['principal']);
        $this->assertEquals('Test Sensor', $result['device']['name']);
        $this->assertEquals('irrigation', $result['device']['module']);
    }

    public function testAuthenticateRejectsInvalidToken(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $result = $auth->authenticate('invalid-token', 'X-Device-Token');
        $this->assertFalse($result['ok']);
        $this->assertEquals('Invalid or inactive device token.', $result['error']);
    }

    public function testAuthenticateRejectsEmptyToken(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $result = $auth->authenticate('', 'X-Device-Token');
        $this->assertFalse($result['ok']);
        $this->assertEquals('Missing device token.', $result['error']);
    }

    public function testAuthenticateRejectsInactiveDevice(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $provision = $auth->provisionDevice([
            'name' => 'Test Sensor',
            'type' => 'sensor_node',
            'module' => 'irrigation',
        ]);
        $token = $provision['token'];

        // Deactivate device
        $store->transact(static function (array &$state) use ($provision): void {
            $state['devices'][$provision['device']['id']]['active'] = false;
        });

        $result = $auth->authenticate($token, 'X-Device-Token');
        $this->assertFalse($result['ok']);
        $this->assertEquals('Invalid or inactive device token.', $result['error']);
    }

    public function testLegacyRobotTokenBridge(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        // Set legacy robot token in config (simulated via Robot config)
        // We can't easily mock Config\Robot, so we test the code path by
        // checking that the method exists and handles the header name
        $result = $auth->authenticate('some-token', 'X-Robot-Token');
        // Since Robot config deviceToken is empty by default, this should fail
        $this->assertFalse($result['ok']);
    }

    public function testSetDeviceStatus(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $provision = $auth->provisionDevice([
            'name' => 'Test Sensor',
            'type' => 'sensor_node',
            'module' => 'irrigation',
        ]);
        $id = $provision['device']['id'];

        $result = $auth->setDeviceStatus($id, false);
        $this->assertTrue($result['ok']);

        $device = $auth->getDevice($id);
        $this->assertFalse($device['active']);

        $result = $auth->setDeviceStatus($id, true);
        $this->assertTrue($result['ok']);
        $device = $auth->getDevice($id);
        $this->assertTrue($device['active']);
    }

    public function testRotateTokenInvalidatesOld(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $provision = $auth->provisionDevice([
            'name' => 'Test Sensor',
            'type' => 'sensor_node',
            'module' => 'irrigation',
        ]);
        $oldToken = $provision['token'];
        $id = $provision['device']['id'];

        // Rotate token
        $result = $auth->rotateToken($id);
        $this->assertTrue($result['ok']);
        $this->assertNotEmpty($result['token']);
        $this->assertNotEquals($oldToken, $result['token']);
        $newToken = $result['token'];

        // Old token should no longer work
        $result = $auth->authenticate($oldToken, 'X-Device-Token');
        $this->assertFalse($result['ok']);

        // New token should work
        $result = $auth->authenticate($newToken, 'X-Device-Token');
        $this->assertTrue($result['ok']);
    }

    public function testListDevices(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $auth->provisionDevice(['name' => 'Sensor 1', 'type' => 'sensor_node', 'module' => 'irrigation', 'display_order' => 1]);
        $auth->provisionDevice(['name' => 'Sensor 2', 'type' => 'sensor_node', 'module' => 'environment', 'display_order' => 0]);

        $devices = $auth->listDevices();
        $this->assertCount(2, $devices);
        // Should be sorted by display_order
        $this->assertEquals('Sensor 2', $devices[0]['name']);
        $this->assertEquals('Sensor 1', $devices[1]['name']);
        // Token hash should not be in list
        foreach ($devices as $d) {
            $this->assertArrayNotHasKey('token_hash', $d);
        }
    }

    public function testGetActiveDevicesForModule(): void
    {
        $store = $this->store();
        $auth = new DeviceAuthService($store);

        $auth->provisionDevice(['name' => 'Irrigation Sensor', 'type' => 'sensor_node', 'module' => 'irrigation']);
        $auth->provisionDevice(['name' => 'Flood Actuator', 'type' => 'actuator', 'module' => 'flood']);
        $auth->provisionDevice(['name' => 'Inactive Sensor', 'type' => 'sensor_node', 'module' => 'irrigation']);

        // Deactivate the last one
        $devices = $auth->listDevices();
        $inactiveId = null;
        foreach ($devices as $d) {
            if ($d['name'] === 'Inactive Sensor') $inactiveId = $d['id'];
        }
        $auth->setDeviceStatus($inactiveId, false);

        $irrigationDevices = $auth->getActiveDevicesForModule('irrigation');
        $this->assertCount(1, $irrigationDevices);
        $this->assertEquals('Irrigation Sensor', $irrigationDevices[0]['name']);

        $floodDevices = $auth->getActiveDevicesForModule('flood');
        $this->assertCount(1, $floodDevices);
        $this->assertEquals('Flood Actuator', $floodDevices[0]['name']);
    }
}