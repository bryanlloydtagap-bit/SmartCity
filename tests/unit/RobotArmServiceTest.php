<?php

use App\Services\Contracts\StateStore;
use App\Services\RobotArmService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Robot;

/**
 * @internal
 */
final class RobotTestInMemoryStore implements StateStore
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
final class RobotArmServiceTest extends CIUnitTestCase
{
    private function store(): RobotTestInMemoryStore
    {
        return new RobotTestInMemoryStore([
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
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'id' => 'vision-test-0001',
            'crop_class' => 'crop_a',
            'product_id' => 'crop_a',
            'confidence' => 0.91,
            'captured_at' => date(DATE_ATOM),
            'coordinates' => ['x' => 0.5, 'y' => 0.5],
        ], $overrides);
    }

    private function hardwareConfig(): Robot
    {
        $config = new Robot();
        $config->mode = 'hardware';
        $config->deviceToken = 'test-only-token';
        $config->armBaseUrl = 'http://127.0.0.1:9';
        $config->httpTimeoutSeconds = 1;
        $config->calibrated = true;
        $config->allowedClassMap = '{"crop_a":"crop_a"}';
        $config->pickPosesJson = '{"crop_a":{"base":90,"shoulder":100,"elbow":70,"gripper":30}}';

        return $config;
    }

    public function testDefaultsAreFailSafe(): void
    {
        $config = new Robot();

        $this->assertTrue($config->isSimulation());
        $this->assertFalse($config->deviceTokenConfigured());
        $this->assertFalse($config->calibrated);
        $this->assertSame([], $config->allowedClasses());
        $this->assertSame([], $config->pickPoses());
    }

    public function testSimulationDetectionRunsThroughValidation(): void
    {
        $store = $this->store();
        $service = new RobotArmService($store, new Robot());

        $result = $service->simulateDetection('Tester');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['simulated']);
        $this->assertSame('simulated', $result['decision']['status']);
        $this->assertSame('crop_a', $result['decision']['product_id']);
    }

    public function testLowConfidenceAndNonFiniteValuesAreRejectedSafely(): void
    {
        $store = $this->store();
        $service = new RobotArmService($store, new Robot());

        $low = $service->acceptDecision($this->payload(['id' => 'vision-low-0001', 'confidence' => 0.2]));
        $this->assertFalse($low['ok']);
        $this->assertSame(422, $low['status']);

        $nanConfidence = $service->acceptDecision($this->payload(['id' => 'vision-nan-0001', 'confidence' => NAN]));
        $this->assertFalse($nanConfidence['ok']);
        $this->assertSame(422, $nanConfidence['status']);
        $this->assertNull($nanConfidence['decision']['confidence']);

        $nanCoordinates = $service->acceptDecision($this->payload([
            'id' => 'vision-nan-0002',
            'coordinates' => ['x' => NAN, 'y' => 0.5],
        ]));
        $this->assertFalse($nanCoordinates['ok']);
        $this->assertSame(422, $nanCoordinates['status']);
        $this->assertNull($nanCoordinates['decision']['coordinates']);

        $boolCoordinates = $service->acceptDecision($this->payload([
            'id' => 'vision-bool-0001',
            'coordinates' => ['x' => true, 'y' => 0.5],
        ]));
        $this->assertFalse($boolCoordinates['ok']);
        $this->assertSame(422, $boolCoordinates['status']);

        $this->assertIsString(json_encode($store->data));
    }

    public function testOutsideWorkspaceAndStaleCaptureAreRejected(): void
    {
        $store = $this->store();
        $config = new Robot();
        $config->workspace = ['min_x' => 0.2, 'max_x' => 0.8, 'min_y' => 0.2, 'max_y' => 0.8];
        $service = new RobotArmService($store, $config);

        $outside = $service->acceptDecision($this->payload([
            'id' => 'vision-out-0001',
            'coordinates' => ['x' => 0.9, 'y' => 0.5],
        ]));
        $this->assertFalse($outside['ok']);
        $this->assertStringContainsString('workspace', $outside['error']);

        $stale = $service->acceptDecision($this->payload([
            'id' => 'vision-stale-0001',
            'captured_at' => date(DATE_ATOM, time() - 60),
        ]));
        $this->assertFalse($stale['ok']);
        $this->assertStringContainsString('stale', $stale['error']);
    }

    public function testDuplicateDecisionIdIsRejected(): void
    {
        $store = $this->store();
        $service = new RobotArmService($store, new Robot());

        $first = $service->acceptDecision($this->payload(['id' => 'vision-dup-0001']));
        $this->assertTrue($first['ok']);
        $this->assertTrue($first['simulated']);

        $second = $service->acceptDecision($this->payload(['id' => 'vision-dup-0001']));
        $this->assertFalse($second['ok']);
        $this->assertSame(409, $second['status']);
        $this->assertStringContainsString('Duplicate', $second['error']);
    }

    public function testEmergencyStopLatchesAndBlocksPicksUntilReset(): void
    {
        $store = $this->store();
        $service = new RobotArmService($store, new Robot());

        $stop = $service->emergencyStop('Operator');
        $this->assertTrue($stop['ok']);
        $this->assertFalse($stop['arm_notified']);

        $blocked = $service->simulateDetection('Operator');
        $this->assertFalse($blocked['ok']);
        $this->assertSame(423, $blocked['status']);

        $reset = $service->resetStop('Administrator');
        $this->assertTrue($reset['ok']);
        $this->assertFalse($reset['state']['emergency_stop']);

        $afterReset = $service->simulateDetection('Operator');
        $this->assertTrue($afterReset['ok']);
    }

    public function testHardwareModeRequiresTokenEndpointAndCalibration(): void
    {
        foreach (['deviceToken' => '', 'armBaseUrl' => '', 'calibrated' => false] as $property => $value) {
            $store = $this->store();
            $config = $this->hardwareConfig();
            $config->{$property} = $value;
            $service = new RobotArmService($store, $config);

            $result = $service->acceptDecision($this->payload(['id' => 'vision-hw-' . $property]));

            $this->assertFalse($result['ok'], $property);
            $this->assertSame(503, $result['status'], $property);
            $this->assertFalse($store->data['robot']['emergency_stop'] ?? false, $property);
        }
    }

    public function testHardwareDispatchFailureLatchesStopAndResetStaysBlocked(): void
    {
        $store = $this->store();
        $service = new RobotArmService($store, $this->hardwareConfig());

        $result = $service->acceptDecision($this->payload(['id' => 'vision-hw-fail-01']));

        $this->assertFalse($result['ok']);
        $this->assertSame(502, $result['status']);
        $this->assertTrue($store->data['robot']['emergency_stop']);
        $this->assertSame('fault', $store->data['robot']['arm_state']);
        $this->assertSame('failed', $store->data['robot']['last_decision']['status']);

        // The unreachable arm cannot confirm /reset, so the local stop must
        // remain latched and further picks must stay blocked.
        $reset = $service->resetStop('Administrator');
        $this->assertFalse($reset['ok']);
        $this->assertTrue($store->data['robot']['emergency_stop']);

        $blocked = $service->acceptDecision($this->payload(['id' => 'vision-hw-fail-02']));
        $this->assertFalse($blocked['ok']);
        $this->assertSame(423, $blocked['status']);
    }
}
