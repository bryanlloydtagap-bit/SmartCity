<?php

namespace App\Controllers;

use App\Services\DeviceAuthService;
use App\Services\DeviceTelemetryService;
use App\Services\DeviceCommandService;
use App\Services\RobotArmService;
use Config\Robot;

/**
 * Machine-to-machine endpoints used by IoT devices.
 *
 * Authentication:
 * - X-Device-Token: per-device token (DeviceAuthService, SHA-256 stored)
 * - X-Robot-Token: legacy shared secret for robot/vision bridge (fail closed if empty)
 *
 * These routes are excluded from browser CSRF in Config\Filters and are outside
 * the session/role route groups.
 */
final class Device extends BaseController
{
    private DeviceAuthService $auth;
    private DeviceTelemetryService $telemetry;
    private DeviceCommandService $commands;

    // 64 KB payload limit for device endpoints
    private const MAX_PAYLOAD_BYTES = 64 * 1024;

    public function __construct()
    {
        $this->auth = new DeviceAuthService();
        $this->telemetry = new DeviceTelemetryService();
        $this->commands = new DeviceCommandService();
    }

    /**
     * Check if request payload exceeds the maximum allowed size.
     */
    private function checkPayloadSize(): ?array
    {
        $contentLength = (int) ($this->request->getHeaderLine('Content-Length') ?? 0);
        if ($contentLength > self::MAX_PAYLOAD_BYTES) {
            return ['ok' => false, 'error' => 'Request payload exceeds 64 KB limit.'];
        }
        return null;
    }

    /**
     * Authenticate a device request using either token type.
     *
     * @return array{ok: bool, device?: array, principal?: string, error?: string}
     */
    private function authenticate(): array
    {
        // Try X-Device-Token first (new IoT devices)
        $deviceToken = trim($this->request->getHeaderLine('X-Device-Token'));
        if ($deviceToken === '' && isset($_SERVER['HTTP_X_DEVICE_TOKEN'])) {
            $deviceToken = trim((string) $_SERVER['HTTP_X_DEVICE_TOKEN']);
        }
        if ($deviceToken !== '') {
            return $this->auth->authenticate($deviceToken, 'X-Device-Token');
        }

        // Fall back to X-Robot-Token (legacy robot/vision bridge)
        $robotToken = trim($this->request->getHeaderLine('X-Robot-Token'));
        if ($robotToken === '' && isset($_SERVER['HTTP_X_ROBOT_TOKEN'])) {
            $robotToken = trim((string) $_SERVER['HTTP_X_ROBOT_TOKEN']);
        }
        if ($robotToken !== '') {
            return $this->auth->authenticate($robotToken, 'X-Robot-Token');
        }

        return ['ok' => false, 'error' => 'Missing device token.'];
    }

    private function json(array $data, int $status = 200)
    {
        return $this->response->setStatusCode($status)->setJSON($data);
    }

    private function denied(string $error = 'Unauthorized device request.')
    {
        return $this->json(['ok' => false, 'error' => $error], 401);
    }

    // ------------------------------------------------------------------
    // Legacy robot endpoints (unchanged)
    // ------------------------------------------------------------------

    public function heartbeat()
    {
        $payloadError = $this->checkPayloadSize();
        if ($payloadError !== null) {
            return $this->json($payloadError, 413);
        }

        $auth = $this->authenticate();
        if (! $auth['ok']) {
            return $this->denied($auth['error']);
        }
        // Legacy robot token only works for robot endpoints
        if ($auth['principal'] !== 'legacy_robot') {
            return $this->denied('Legacy robot token not accepted for this endpoint.');
        }

        $data = $this->request->getJSON(true);
        if (! is_array($data)) {
            return $this->json(['ok' => false, 'error' => 'Request body must be a JSON object.'], 400);
        }

        $result = (new RobotArmService())->heartbeat($data);
        return $this->json($result);
    }

    public function decision()
    {
        $payloadError = $this->checkPayloadSize();
        if ($payloadError !== null) {
            return $this->json($payloadError, 413);
        }

        $auth = $this->authenticate();
        if (! $auth['ok']) {
            return $this->denied($auth['error']);
        }
        // Legacy robot token only works for robot endpoints
        if ($auth['principal'] !== 'legacy_robot') {
            return $this->denied('Legacy robot token not accepted for this endpoint.');
        }

        $data = $this->request->getJSON(true);
        if (! is_array($data)) {
            return $this->json(['ok' => false, 'error' => 'Request body must be a JSON object.'], 400);
        }

        $source = (string) ($data['source'] ?? 'vision');
        $result = (new RobotArmService())->acceptDecision($data, $source);
        if (! $result['ok']) {
            return $this->json([
                'ok' => false,
                'error' => $result['error'] ?? 'Decision rejected.',
                'decision' => $result['decision'] ?? null,
            ], (int) ($result['status'] ?? 422));
        }

        return $this->json([
            'ok' => true,
            'simulated' => (bool) ($result['simulated'] ?? false),
            'decision' => $result['decision'] ?? null,
        ]);
    }

    // ------------------------------------------------------------------
    // New IoT device endpoints
    // ------------------------------------------------------------------

    /**
     * POST /api/device/telemetry
     * Ingest sensor readings from a device.
     *
     * Body: {device_time?: string, readings: [{module, metric, value}], meta?: {...}}
     */
    public function telemetry()
    {
        $payloadError = $this->checkPayloadSize();
        if ($payloadError !== null) {
            return $this->json($payloadError, 413);
        }

        $auth = $this->authenticate();
        if (! $auth['ok']) {
            return $this->denied($auth['error']);
        }
        // Only X-Device-Token accepted for telemetry
        if ($auth['principal'] !== 'device') {
            return $this->denied('Per-device token required for telemetry.');
        }

        $data = $this->request->getJSON(true);
        if (! is_array($data)) {
            return $this->json(['ok' => false, 'error' => 'Request body must be a JSON object.'], 400);
        }

        $result = $this->telemetry->ingest($auth['device'], $data);
        $allRejected = $result['accepted'] === 0 && $result['rejected'] !== [];
        $status = ($result['ok'] && ! $allRejected) ? 202 : 422;
        return $this->json($result, $status);
    }

    /**
     * GET /api/device/commands
     * Device polls for pending commands.
     */
    public function getCommands()
    {
        $auth = $this->authenticate();
        if (! $auth['ok']) {
            return $this->denied($auth['error']);
        }
        // Only X-Device-Token accepted for command polling
        if ($auth['principal'] !== 'device') {
            return $this->denied('Per-device token required for command polling.');
        }

        $commands = $this->commands->getPendingCommandsForDevice($auth['device']['id']);
        return $this->json(['ok' => true, 'commands' => $commands]);
    }

    /**
     * POST /api/device/commands/{id}/ack
     * Device acknowledges a command.
     */
    public function acknowledgeCommand(string $id = '')
    {
        $payloadError = $this->checkPayloadSize();
        if ($payloadError !== null) {
            return $this->json($payloadError, 413);
        }

        $auth = $this->authenticate();
        if (! $auth['ok']) {
            return $this->denied($auth['error']);
        }
        // Only X-Device-Token accepted for acks
        if ($auth['principal'] !== 'device') {
            return $this->denied('Per-device token required for command acknowledgment.');
        }

        $data = $this->request->getJSON(true);
        if (! is_array($data)) {
            return $this->json(['ok' => false, 'error' => 'Request body must be a JSON object.'], 400);
        }

        // Add the command ID from the route
        $data['id'] = $id;

        $result = $this->commands->acknowledgeCommand($auth['device'], $data);
        $status = $result['ok'] ? 200 : 422;
        return $this->json($result, $status);
    }
}