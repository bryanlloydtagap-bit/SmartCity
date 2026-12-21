<?php

namespace App\Services;

use App\Services\Contracts\StateStore;
use Config\Robot;

/**
 * Control plane for the ESP32-CAM -> Python YOLO/OpenCV -> validated decision
 * -> ESP32 robotic arm picking workflow.
 *
 * Every decision is validated here before any command can reach the arm:
 *  - shared device token is configured (device routes fail closed)
 *  - crop class is mapped to an existing, active product
 *  - confidence meets the configured threshold
 *  - capture timestamp is fresh and not in the future
 *  - image coordinates fall inside the configured workspace
 *  - servo angles exist and stay inside configured hard limits
 *  - emergency stop is clear, command id is unique, no pick is in flight
 *  - hardware mode requires an explicit calibration flag
 *
 * In simulation mode no network request is sent to physical hardware; the
 * pick is recorded as simulated. In hardware mode the validated command is
 * forwarded over HTTP JSON to the ESP32 arm.
 */
final class RobotArmService
{
    public function __construct(
        private ?StateStore $store = null,
        private ?Robot $config = null,
    ) {
        $this->store ??= new \App\Services\Storage\DatabaseStateStore();
        $this->config ??= config(Robot::class);
    }

    public function config(): Robot
    {
        return $this->config;
    }

    /**
     * Safe default robot state stored in system_settings['robot'].
     */
    public static function emptyState(): array
    {
        return [
            'emergency_stop' => false,
            'arm_state' => 'idle',
            'camera_connected' => false,
            'last_camera_seen' => null,
            'last_decision' => null,
            'decisions' => [],
            'processed_ids' => [],
            'last_pick_at' => null,
            'last_stop_at' => null,
            'stop_generation' => 0,
            'updated_at' => null,
        ];
    }

    /**
     * Configuration summary safe to render in the UI (never includes secrets).
     */
    public function configSummary(): array
    {
        $config = $this->config;

        return [
            'mode' => $config->isSimulation() ? 'simulation' : 'hardware',
            'device_token_configured' => $config->deviceTokenConfigured(),
            'arm_base_url_configured' => trim($config->armBaseUrl) !== '',
            'calibrated' => $config->calibrated,
            'min_confidence' => $config->minConfidence,
            'max_decision_age_seconds' => $config->maxDecisionAgeSeconds,
            'allowed_classes' => array_keys($config->allowedClasses()),
        ];
    }

    public function state(): array
    {
        return $this->robotState($this->store->read());
    }

    /**
     * Robot state plus non-secret configuration summary for the UI/API.
     */
    public function stateWithConfig(): array
    {
        return array_merge($this->state(), ['config' => $this->configSummary()]);
    }

    /**
     * Validate and (in hardware mode) dispatch one AI picking decision.
     *
     * @return array{ok: bool, error?: string, status?: int, decision?: array}
     */
    public function acceptDecision(array $payload, string $source = 'vision'): array
    {
        $config = $this->config;
        $source = preg_replace('/[^a-z0-9_-]/i', '', $source) ?: 'vision';

        $reservation = $this->store->transact(function (array &$state) use ($payload, $source, $config): array {
            $robot = &$this->robotReference($state);
            $now = time();

            $validation = $this->validatePayload($payload, $state, $config, $now);
            if (! $validation['ok']) {
                $entry = $this->recordAttempt($state, $payload, $source, 'rejected', $validation['error'], null);
                return ['ok' => false, 'error' => $validation['error'], 'status' => 422, 'decision' => $entry];
            }

            $decision = $validation['decision'];

            if ($robot['emergency_stop']) {
                $error = 'Emergency stop is active. Reset it before any pick can be dispatched.';
                $entry = $this->recordAttempt($state, $payload, $source, 'rejected', $error, null);
                return ['ok' => false, 'error' => $error, 'status' => 423, 'decision' => $entry];
            }

            if (in_array($decision['id'], $robot['processed_ids'], true)) {
                $error = 'Duplicate decision id; the command was already processed.';
                $entry = $this->recordAttempt($state, $payload, $source, 'rejected', $error, null);
                return ['ok' => false, 'error' => $error, 'status' => 409, 'decision' => $entry];
            }

            if (($robot['arm_state'] ?? 'idle') === 'dispatching') {
                $error = 'Another pick command is still being dispatched. Wait for it to finish or press emergency stop.';
                $entry = $this->recordAttempt($state, $payload, $source, 'rejected', $error, null);
                return ['ok' => false, 'error' => $error, 'status' => 409, 'decision' => $entry];
            }

            if (! $config->isSimulation()) {
                if (! $config->deviceTokenConfigured()) {
                    $error = 'Hardware mode requires robot.deviceToken to be configured.';
                    $entry = $this->recordAttempt($state, $payload, $source, 'rejected', $error, null);
                    return ['ok' => false, 'error' => $error, 'status' => 503, 'decision' => $entry];
                }
                if (trim($config->armBaseUrl) === '') {
                    $error = 'Hardware mode requires robot.armBaseUrl to be configured.';
                    $entry = $this->recordAttempt($state, $payload, $source, 'rejected', $error, null);
                    return ['ok' => false, 'error' => $error, 'status' => 503, 'decision' => $entry];
                }
                if (! $config->calibrated) {
                    $error = 'Hardware mode is blocked until robot.calibrated is true after physical calibration.';
                    $entry = $this->recordAttempt($state, $payload, $source, 'rejected', $error, null);
                    return ['ok' => false, 'error' => $error, 'status' => 503, 'decision' => $entry];
                }
            }

            // Reserve this decision id and mark the arm busy while the command
            // is being handed to the device. A failure still consumes the id.
            $robot['processed_ids'][] = $decision['id'];
            $robot['processed_ids'] = array_slice(array_values(array_unique($robot['processed_ids'])), -max(1, $config->recentDecisionLimit));
            $robot['arm_state'] = 'dispatching';
            $robot['updated_at'] = date(DATE_ATOM, $now);

            $entry = $this->recordAttempt($state, $payload, $source, 'dispatching', null, $decision);

            return ['ok' => true, 'decision' => $decision];
        });

        if (! $reservation['ok']) {
            return [
                'ok' => false,
                'error' => $reservation['error'],
                'status' => $reservation['status'] ?? 422,
                'decision' => $reservation['decision'] ?? null,
            ];
        }

        $decision = $reservation['decision'];

        if ($config->isSimulation()) {
            $result = ['ok' => true, 'simulated' => true];
        } else {
            $result = $this->sendToArm('/pick', [
                'id' => $decision['id'],
                'crop_class' => $decision['crop_class'],
                'product_id' => $decision['product_id'],
                'confidence' => $decision['confidence'],
                'coordinates' => $decision['coordinates'],
                'pose' => $decision['pose'],
                'captured_at' => $decision['captured_at'],
                'source' => $source,
            ]);
        }

        return $this->store->transact(function (array &$state) use ($decision, $result, $source): array {
            $robot = &$this->robotReference($state);
            $now = date(DATE_ATOM);
            $success = (bool) ($result['ok'] ?? false);

            if ($success) {
                $this->updateDecision($state, $decision['id'], [
                    'status' => (bool) ($result['simulated'] ?? false) ? 'simulated' : 'picked',
                    'completed_at' => $now,
                    'arm_response' => $result['response'] ?? null,
                ]);
                $robot['arm_state'] = $robot['emergency_stop'] ? 'emergency_stop' : 'idle';
                $robot['last_pick_at'] = $now;
                $robot['updated_at'] = $now;
                StateEvents::activity(
                    $state,
                    ((bool) ($result['simulated'] ?? false) ? 'Simulated pick completed for ' : 'Robot arm picked ')
                    . $decision['crop_name'] . ' (decision ' . $decision['id'] . ').',
                    'robot'
                );
                StateEvents::notify($state, 'Robot Arm', $decision['crop_name'] . ' pick command completed.', 'success');
                return ['ok' => true, 'simulated' => (bool) ($result['simulated'] ?? false), 'decision' => $this->findDecision($state, $decision['id'])];
            }

            $failureError = (string) ($result['error'] ?? 'The robotic arm did not acknowledge the command.');
            $this->updateDecision($state, $decision['id'], [
                'status' => 'failed',
                'reason' => $failureError,
                'completed_at' => $now,
                'arm_response' => $result['response'] ?? null,
            ]);
            // Lock out further picks after a timeout/network failure: the arm
            // may have moved or may still be unreachable. An administrator must
            // reset the stop (which asks the arm to confirm /reset).
            $robot['emergency_stop'] = true;
            $robot['arm_state'] = 'fault';
            $robot['stop_generation'] = (int) ($robot['stop_generation'] ?? 0) + 1;
            if (($robot['last_stop_at'] ?? null) === null) {
                $robot['last_stop_at'] = $now;
            }
            $robot['updated_at'] = $now;
            StateEvents::activity($state, 'Robot arm command failed for ' . $decision['crop_name'] . ' and locked out further picks: ' . $failureError, 'robot');
            StateEvents::notify($state, 'Robot Arm', 'Pick command failed and robot is locked out: ' . $failureError, 'danger');
            return ['ok' => false, 'error' => $failureError, 'status' => 502, 'decision' => $this->findDecision($state, $decision['id'])];
        });
    }

    /**
     * Operator/admin emergency stop. Latches locally even if the arm is
     * unreachable so no further command can be dispatched.
     */
    public function emergencyStop(string $actor = 'Operator'): array
    {
        $actor = trim($actor) !== '' ? trim($actor) : 'Operator';

        $result = $this->store->transact(function (array &$state) use ($actor): array {
            $robot = &$this->robotReference($state);
            $now = date(DATE_ATOM);
            $robot['emergency_stop'] = true;
            $robot['arm_state'] = 'emergency_stop';
            $robot['last_stop_at'] = $now;
            $robot['stop_generation'] = (int) ($robot['stop_generation'] ?? 0) + 1;
            $robot['updated_at'] = $now;

            foreach ($robot['decisions'] as &$entry) {
                if (($entry['status'] ?? '') === 'dispatching') {
                    $entry['status'] = 'aborted';
                    $entry['reason'] = 'Emergency stop activated.';
                    $entry['completed_at'] = $now;
                }
            }
            unset($entry);
            if (($robot['last_decision']['status'] ?? '') === 'dispatching') {
                $robot['last_decision']['status'] = 'aborted';
                $robot['last_decision']['reason'] = 'Emergency stop activated.';
                $robot['last_decision']['completed_at'] = $now;
            }

            StateEvents::activity($state, $actor . ' activated the robot arm emergency stop.', 'robot');
            StateEvents::notify($state, 'Robot Arm', 'EMERGENCY STOP activated by ' . $actor . '.', 'danger');
            return ['ok' => true];
        });

        $notified = false;
        if (! $this->config->isSimulation() && trim($this->config->armBaseUrl) !== '' && $this->config->deviceTokenConfigured()) {
            $stop = $this->sendToArm('/stop', ['reason' => 'operator_stop', 'actor' => $actor], min($this->config->httpTimeoutSeconds, 2));
            $notified = (bool) ($stop['ok'] ?? false);
        }

        return ['ok' => true, 'arm_notified' => $notified, 'state' => $this->state()];
    }

    /**
     * Clear the latched emergency stop. Only allowed for administrators at
     * the route level. The arm must still be idle.
     */
    public function resetStop(string $actor = 'Administrator'): array
    {
        $actor = trim($actor) !== '' ? trim($actor) : 'Administrator';

        $current = $this->robotState($this->store->read());
        if (! $current['emergency_stop'] && $current['arm_state'] !== 'emergency_stop') {
            return ['ok' => true, 'already_clear' => true, 'arm_notified' => false, 'state' => $this->state()];
        }
        if ($current['arm_state'] === 'dispatching') {
            return ['ok' => false, 'error' => 'Cannot reset the emergency stop while a pick is being dispatched.'];
        }

        // Hardware mode fails closed: keep the local stop latched until the
        // physical arm explicitly confirms /reset. This prevents any new pick
        // from being dispatched during the reset round-trip or if it times out.
        $notified = false;
        if (! $this->config->isSimulation()) {
            if (trim($this->config->armBaseUrl) === '' || ! $this->config->deviceTokenConfigured()) {
                return ['ok' => false, 'error' => 'Emergency stop remained latched because the robot arm endpoint or device token is not configured.'];
            }
            $reset = $this->sendToArm('/reset', ['actor' => $actor], min($this->config->httpTimeoutSeconds, 2));
            $notified = (bool) ($reset['ok'] ?? false);
            if (! $notified) {
                $error = (string) ($reset['error'] ?? 'The robot arm did not confirm the reset.');
                $this->store->transact(static function (array &$state) use ($actor, $error): void {
                    $robot = &$state['robot'];
                    if (! is_array($robot)) {
                        $robot = RobotArmService::emptyState();
                    }
                    $robot['emergency_stop'] = true;
                    $robot['updated_at'] = date(DATE_ATOM);
                    StateEvents::activity($state, 'Emergency stop remained latched because the robot arm did not confirm reset for ' . $actor . ': ' . $error, 'robot');
                });

                return [
                    'ok' => false,
                    'error' => 'Emergency stop could not be cleared: ' . $error,
                    'already_clear' => false,
                    'arm_notified' => false,
                    'state' => $this->state(),
                ];
            }
        }

        $result = $this->store->transact(function (array &$state) use ($actor, $current): array {
            $robot = &$this->robotReference($state);
            if ($robot['arm_state'] === 'dispatching') {
                return ['ok' => false, 'error' => 'Cannot reset the emergency stop while a pick is being dispatched.'];
            }
            // A new stop may have latched while /reset was in flight; never
            // clear that newer stop with an older reset request.
            if (
                ! $robot['emergency_stop']
                || (int) ($robot['stop_generation'] ?? 0) !== (int) ($current['stop_generation'] ?? 0)
            ) {
                return ['ok' => false, 'error' => 'A new emergency stop was activated while resetting; the stop remains latched.'];
            }
            $now = date(DATE_ATOM);
            $robot['emergency_stop'] = false;
            $robot['arm_state'] = 'idle';
            $robot['updated_at'] = $now;
            StateEvents::activity($state, $actor . ' reset the robot arm emergency stop.', 'robot');
            return ['ok' => true, 'already_clear' => false];
        });

        if (! $result['ok']) {
            return $result;
        }

        return ['ok' => true, 'already_clear' => false, 'arm_notified' => $notified, 'state' => $this->state()];
    }

    /**
     * Build one mock detection in simulation mode and push it through the
     * exact same validation/dispatch path used by the Python vision service.
     */
    public function simulateDetection(string $actor = 'Operator'): array
    {
        if (! $this->config->isSimulation()) {
            return ['ok' => false, 'error' => 'Simulated detection is only available in simulation mode.'];
        }

        $state = $this->store->read();
        $product = null;
        foreach (($state['products'] ?? []) as $candidate) {
            if (($candidate['active'] ?? false) && ($candidate['archived_at'] ?? null) === null) {
                $product = $candidate;
                break;
            }
        }
        if ($product === null) {
            return ['ok' => false, 'error' => 'Add or restore an active vegetable before simulating a vision detection.'];
        }

        $workspace = $this->config->workspace;
        $x = round(((float) ($workspace['min_x'] ?? 0) + (float) ($workspace['max_x'] ?? 1)) / 2, 3);
        $y = round(((float) ($workspace['min_y'] ?? 0) + (float) ($workspace['max_y'] ?? 1)) / 2, 3);
        $confidence = min(0.99, max(0.9, (float) $this->config->minConfidence + 0.1));

        $payload = [
            'id' => 'sim-' . bin2hex(random_bytes(6)),
            'crop_class' => (string) $product['id'],
            'product_id' => (string) $product['id'],
            'confidence' => $confidence,
            'captured_at' => date(DATE_ATOM),
            'coordinates' => ['x' => $x, 'y' => $y],
            'source' => 'simulation',
            'actor' => $actor,
        ];

        $result = $this->acceptDecision($payload, 'simulation');
        return $result;
    }

    /**
     * Record a camera/vision-service heartbeat.
     */
    public function heartbeat(array $payload): array
    {
        $connected = (bool) ($payload['camera_connected'] ?? true);
        $source = preg_replace('/[^a-z0-9_-]/i', '', (string) ($payload['source'] ?? 'esp32cam')) ?: 'esp32cam';

        $this->store->transact(function (array &$state) use ($connected, $source): void {
            $robot = &$this->robotReference($state);
            $robot['camera_connected'] = $connected;
            $robot['last_camera_seen'] = date(DATE_ATOM);
            $robot['updated_at'] = date(DATE_ATOM);
        });

        return ['ok' => true, 'camera_connected' => $connected, 'source' => $source];
    }

    /**
     * @return array{ok: bool, error?: string, decision?: array}
     */
    private function validatePayload(array $payload, array $state, Robot $config, int $now): array
    {
        $id = trim((string) ($payload['id'] ?? ''));
        if ($id === '' || ! preg_match('/^[A-Za-z0-9._:-]{4,80}$/', $id)) {
            return ['ok' => false, 'error' => 'Decision id must be 4-80 characters (letters, numbers, . _ : -).'];
        }

        $cropClass = strtolower(trim((string) ($payload['crop_class'] ?? '')));
        if ($cropClass === '' || ! preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $cropClass)) {
            return ['ok' => false, 'error' => 'crop_class is required and must be a simple detector class name.'];
        }

        $confidence = $payload['confidence'] ?? null;
        if (! is_numeric($confidence) || ! is_finite((float) $confidence) || (float) $confidence < 0 || (float) $confidence > 1) {
            return ['ok' => false, 'error' => 'confidence must be a finite number between 0 and 1.'];
        }
        $confidence = (float) $confidence;
        if ($confidence < (float) $config->minConfidence) {
            return ['ok' => false, 'error' => sprintf('Confidence %.3f is below the configured minimum %.3f.', $confidence, $config->minConfidence)];
        }

        $capturedAt = trim((string) ($payload['captured_at'] ?? ''));
        $capturedTs = $capturedAt === '' ? false : strtotime($capturedAt);
        if ($capturedTs === false) {
            return ['ok' => false, 'error' => 'captured_at must be a valid ISO-8601 timestamp.'];
        }
        $age = $now - $capturedTs;
        if ($age < -max(0, (int) $config->maxClockSkewSeconds)) {
            return ['ok' => false, 'error' => 'captured_at is in the future beyond the allowed clock skew.'];
        }
        if ($age > max(1, (int) $config->maxDecisionAgeSeconds)) {
            return ['ok' => false, 'error' => 'Decision is stale; the camera capture is older than the configured limit.'];
        }

        $coordinates = $payload['coordinates'] ?? null;
        if (
            ! is_array($coordinates)
            || ! isset($coordinates['x'], $coordinates['y'])
            || ! is_numeric($coordinates['x'])
            || ! is_numeric($coordinates['y'])
            || ! is_finite((float) $coordinates['x'])
            || ! is_finite((float) $coordinates['y'])
        ) {
            return ['ok' => false, 'error' => 'coordinates must contain finite numeric x and y values in the normalised camera frame.'];
        }
        $x = (float) $coordinates['x'];
        $y = (float) $coordinates['y'];
        $workspace = $config->workspace;
        if (
            $x < (float) ($workspace['min_x'] ?? 0) || $x > (float) ($workspace['max_x'] ?? 1)
            || $y < (float) ($workspace['min_y'] ?? 0) || $y > (float) ($workspace['max_y'] ?? 1)
        ) {
            return ['ok' => false, 'error' => 'Detection coordinates are outside the configured robot workspace.'];
        }

        $classMap = $config->allowedClasses();
        if (isset($classMap[$cropClass])) {
            $productId = $classMap[$cropClass];
        } elseif ($config->isSimulation()) {
            // Simulation may use an existing inventory product without a
            // hardware class map. Hardware mode requires an explicit mapping.
            $productId = trim((string) ($payload['product_id'] ?? $cropClass));
        } else {
            return ['ok' => false, 'error' => 'Crop class is not present in the configured allowed class map.'];
        }

        if ($productId === '' || ! isset($state['products'][$productId])) {
            return ['ok' => false, 'error' => 'Matched product was not found in vegetable inventory.'];
        }
        $product = $state['products'][$productId];
        if (! ($product['active'] ?? false) || ($product['archived_at'] ?? null) !== null) {
            return ['ok' => false, 'error' => 'Matched product is archived or inactive.'];
        }

        $poses = $config->pickPoses();
        $pose = $poses[$cropClass] ?? null;
        if ($pose === null && $config->isSimulation()) {
            $simulationPoses = $config->simulationPoses();
            $pose = $simulationPoses[$cropClass] ?? $simulationPoses['default'] ?? null;
        }
        if (! is_array($pose) || $pose === []) {
            return ['ok' => false, 'error' => 'No calibrated pick pose is configured for this crop class.'];
        }

        $limits = $config->servoLimits;
        foreach ($limits as $servo => $range) {
            if (! array_key_exists($servo, $pose) || ! is_numeric($pose[$servo]) || ! is_finite((float) $pose[$servo])) {
                return ['ok' => false, 'error' => 'Pick pose is missing a finite numeric angle for servo: ' . $servo . '.'];
            }
            $angle = (float) $pose[$servo];
            $min = (float) ($range['min'] ?? 0);
            $max = (float) ($range['max'] ?? 180);
            if ($angle < $min || $angle > $max) {
                return ['ok' => false, 'error' => 'Pick pose for ' . $servo . ' is outside its configured servo limits.'];
            }
        }

        return ['ok' => true, 'decision' => [
            'id' => $id,
            'crop_class' => $cropClass,
            'crop_name' => (string) $product['name'],
            'product_id' => $productId,
            'confidence' => round($confidence, 4),
            'captured_at' => date(DATE_ATOM, $capturedTs),
            'coordinates' => ['x' => round($x, 4), 'y' => round($y, 4)],
            'pose' => $pose,
        ]];
    }

    /**
     * Append a decision log entry and update last_decision. The returned entry
     * is the same array that was stored.
     */
    private function recordAttempt(array &$state, array $payload, string $source, string $status, ?string $reason, ?array $decision): array
    {
        $robot = &$this->robotReference($state);
        $id = substr(preg_replace('/[^A-Za-z0-9._:-]/', '', (string) ($payload['id'] ?? '')) ?? '', 0, 80);
        // Store only sanitised scalar telemetry in the audit log so malformed
        // payloads (NaN, arrays, objects) can never corrupt persisted state.
        $rawConfidence = $payload['confidence'] ?? null;
        $confidence = (is_numeric($rawConfidence) && is_finite((float) $rawConfidence)) ? round((float) $rawConfidence, 4) : null;
        $coordinates = null;
        $rawCoordinates = $payload['coordinates'] ?? null;
        if (
            is_array($rawCoordinates)
            && isset($rawCoordinates['x'], $rawCoordinates['y'])
            && is_numeric($rawCoordinates['x'])
            && is_numeric($rawCoordinates['y'])
            && is_finite((float) $rawCoordinates['x'])
            && is_finite((float) $rawCoordinates['y'])
        ) {
            $coordinates = ['x' => round((float) $rawCoordinates['x'], 4), 'y' => round((float) $rawCoordinates['y'], 4)];
        }
        $entry = [
            'id' => $id,
            'crop_class' => substr((string) ($payload['crop_class'] ?? ''), 0, 40),
            'product_id' => $decision['product_id'] ?? substr((string) ($payload['product_id'] ?? ''), 0, 40),
            'crop_name' => $decision['crop_name'] ?? null,
            'confidence' => $confidence,
            'coordinates' => $coordinates,
            'pose' => $decision['pose'] ?? null,
            'source' => $source,
            'status' => $status,
            'reason' => $reason,
            'received_at' => date(DATE_ATOM),
            'completed_at' => null,
        ];

        array_unshift($robot['decisions'], $entry);
        $robot['decisions'] = array_slice(array_values($robot['decisions']), 0, 50);
        $robot['last_decision'] = $entry;
        $robot['updated_at'] = date(DATE_ATOM);

        return $entry;
    }

    private function updateDecision(array &$state, string $id, array $changes): void
    {
        $robot = &$this->robotReference($state);
        foreach ($robot['decisions'] as &$entry) {
            if (($entry['id'] ?? '') === $id && ($entry['status'] ?? '') === 'dispatching') {
                $entry = array_merge($entry, $changes);
            }
        }
        unset($entry);
        if (($robot['last_decision']['id'] ?? '') === $id && ($robot['last_decision']['status'] ?? '') === 'dispatching') {
            $robot['last_decision'] = array_merge($robot['last_decision'], $changes);
        }
    }

    private function findDecision(array &$state, string $id): ?array
    {
        $robot = &$this->robotReference($state);
        foreach ($robot['decisions'] as $entry) {
            if (($entry['id'] ?? '') === $id) {
                return $entry;
            }
        }
        return $robot['last_decision'] ?? null;
    }

    private function robotState(array $state): array
    {
        $robot = is_array($state['robot'] ?? null) ? $state['robot'] : [];
        return array_merge(self::emptyState(), $robot);
    }

    private function &robotReference(array &$state): array
    {
        if (! is_array($state['robot'] ?? null)) {
            $state['robot'] = self::emptyState();
        } else {
            $state['robot'] += self::emptyState();
        }
        return $state['robot'];
    }

    /**
     * HTTP JSON POST to the ESP32 arm. Never called in simulation mode.
     *
     * @return array{ok: bool, error?: string, response?: mixed}
     */
    private function sendToArm(string $path, array $payload, ?int $timeout = null): array
    {
        $config = $this->config;
        $base = rtrim(trim($config->armBaseUrl), '/');
        if ($base === '' || ! preg_match('#^https?://#i', $base)) {
            return ['ok' => false, 'error' => 'Robot arm base URL is not configured.'];
        }
        if (! $config->deviceTokenConfigured()) {
            return ['ok' => false, 'error' => 'Robot device token is not configured.'];
        }

        $url = $base . $path;
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (! is_string($body)) {
            return ['ok' => false, 'error' => 'Unable to encode robot command.'];
        }
        $timeout = max(1, $timeout ?? (int) $config->httpTimeoutSeconds);
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Robot-Token: ' . $config->deviceToken,
        ];

        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            if ($curl === false) {
                return ['ok' => false, 'error' => 'Unable to initialise the robot HTTP client.'];
            }
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_CONNECTTIMEOUT => $timeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $responseBody = curl_exec($curl);
            $error = curl_error($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            if ($responseBody === false) {
                return ['ok' => false, 'error' => 'Robot arm request failed: ' . ($error !== '' ? $error : 'network error')];
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => implode("\r\n", $headers),
                    'content' => $body,
                    'timeout' => $timeout,
                    'ignore_errors' => true,
                ],
            ]);
            $responseBody = @file_get_contents($url, false, $context);
            if ($responseBody === false) {
                return ['ok' => false, 'error' => 'Robot arm request failed: network error'];
            }
            $status = 0;
            foreach (($http_response_header ?? []) as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
                    $status = (int) $matches[1];
                }
            }
        }

        $decoded = json_decode((string) $responseBody, true);
        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) && isset($decoded['error']) ? (string) $decoded['error'] : 'HTTP ' . $status;
            return ['ok' => false, 'error' => 'Robot arm rejected the command: ' . $message, 'response' => $decoded];
        }

        return ['ok' => true, 'response' => $decoded];
    }
}
