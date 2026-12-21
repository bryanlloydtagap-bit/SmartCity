<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Hardware, safety and integration configuration for the
 * ESP32-CAM -> Python YOLO/OpenCV -> validated decision -> ESP32 robotic arm
 * crop-picking workflow.
 *
 * Every public property below can be overridden in `.env` using the `robot.`
 * prefix. Examples (never commit real secrets or credentials):
 *
 *   robot.mode = simulation           # simulation | hardware
 *   robot.deviceToken = <secret>      # shared secret for device endpoints
 *   robot.armBaseUrl = http://<arm-ip>
 *   robot.minConfidence = 0.75
 *   robot.allowedClassMap = {"<detector-class>":"<product-id>"}
 *   robot.pickPosesJson = {"<detector-class>":{"base":<deg>,"shoulder":<deg>,"elbow":<deg>,"gripper":<deg>}}
 *   robot.calibrated = true
 *
 * Defaults are deliberately fail-safe for local development:
 *  - simulation mode (no network calls are made to a physical arm)
 *  - empty device token (device API refuses every request until configured)
 *  - empty crop class map, empty calibrated pick poses, calibrated = false
 *    (hardware mode refuses to actuate until a real calibration is supplied)
 */
class Robot extends BaseConfig
{
    /**
     * 'simulation' keeps every decision inside the application and records a
     * simulated arm result. 'hardware' forwards validated picks to armBaseUrl.
     */
    public string $mode = 'simulation';

    /**
     * Shared secret expected in the `X-Robot-Token` header on device API
     * routes. An empty value disables all device routes (fail closed).
     */
    public string $deviceToken = '';

    /** Base URL of the ESP32 robotic arm (for example http://192.168.1.50). */
    public string $armBaseUrl = '';

    /** Timeout, in seconds, for HTTP calls to the ESP32 arm. */
    public int $httpTimeoutSeconds = 3;

    /** Minimum YOLO/OpenCV confidence (0..1) accepted for actuation. */
    public float $minConfidence = 0.70;

    /** Maximum age, in seconds, of a camera capture before a decision is stale. */
    public int $maxDecisionAgeSeconds = 10;

    /** Maximum allowed future clock skew, in seconds, for captured_at. */
    public int $maxClockSkewSeconds = 2;

    /** Number of recent decision ids kept for duplicate-command detection. */
    public int $recentDecisionLimit = 100;

    /**
     * JSON object mapping detector class name => existing product id.
     * Only listed classes can trigger a pick. Example:
     *   {"<detector-class>":"<product-id>"}
     */
    public string $allowedClassMap = '';

    /**
     * Normalised camera-frame workspace (0..1 on both axes) that the arm can
     * safely reach. Detections whose target falls outside this box are
     * rejected before any command is sent to the arm.
     */
    public array $workspace = [
        'min_x' => 0.0,
        'max_x' => 1.0,
        'min_y' => 0.0,
        'max_y' => 1.0,
    ];

    /** Hard software limits per servo, in degrees. */
    public array $servoLimits = [
        'base' => ['min' => 0, 'max' => 180],
        'shoulder' => ['min' => 0, 'max' => 180],
        'elbow' => ['min' => 0, 'max' => 180],
        'gripper' => ['min' => 0, 'max' => 90],
    ];

    /**
     * JSON object mapping crop class => calibrated servo angles. Example:
     *   {"<detector-class>":{"base":<deg>,"shoulder":<deg>,"elbow":<deg>,"gripper":<deg>}}
     * Required for hardware mode. Angles outside servoLimits are rejected
     * before use (never clamped).
     */
    public string $pickPosesJson = '';

    /**
     * JSON object of example poses used only in simulation mode when no
     * calibrated pose is configured. These are placeholders for the local
     * mock arm and do not describe real hardware geometry.
     */
    public string $simulationPoseJson = '{"default":{"base":90,"shoulder":100,"elbow":70,"gripper":30}}';

    /**
     * Set to true only after workspace bounds, servo limits and pick poses
     * have been verified against the physical arm.
     */
    public bool $calibrated = false;

    /**
     * Parse `allowedClassMap` into a class => product id map.
     *
     * @return array<string, string>
     */
    public function allowedClasses(): array
    {
        return self::decodeStringMap($this->allowedClassMap);
    }

    /**
     * Parse `pickPosesJson` into a class => servo angle map.
     *
     * @return array<string, array<string, float|int>>
     */
    public function pickPoses(): array
    {
        return $this->decodePoseMap($this->pickPosesJson);
    }

    /**
     * Parse `simulationPoseJson` into a class/default => servo angle map.
     *
     * @return array<string, array<string, float|int>>
     */
    public function simulationPoses(): array
    {
        return $this->decodePoseMap($this->simulationPoseJson);
    }

    public function isSimulation(): bool
    {
        return strtolower(trim($this->mode)) !== 'hardware';
    }

    public function deviceTokenConfigured(): bool
    {
        return trim($this->deviceToken) !== '';
    }

    /**
     * @return array<string, string>
     */
    private static function decodeStringMap(string $json): array
    {
        $decoded = json_decode(trim($json), true);
        if (! is_array($decoded)) {
            return [];
        }

        $map = [];
        foreach ($decoded as $class => $productId) {
            if (! is_string($class) || ! is_string($productId)) {
                continue;
            }
            $class = strtolower(trim($class));
            $productId = trim($productId);
            if ($class !== '' && $productId !== '') {
                $map[$class] = $productId;
            }
        }

        return $map;
    }

    /**
     * @return array<string, array<string, float|int>>
     */
    private function decodePoseMap(string $json): array
    {
        $decoded = json_decode(trim($json), true);
        if (! is_array($decoded)) {
            return [];
        }

        $poses = [];
        foreach ($decoded as $class => $pose) {
            if (! is_string($class) || ! is_array($pose)) {
                continue;
            }
            $angles = [];
            foreach ($pose as $servo => $angle) {
                if (is_string($servo) && is_numeric($angle) && is_finite((float) $angle)) {
                    $angles[$servo] = $angle + 0;
                }
            }
            if ($angles !== []) {
                $poses[strtolower(trim($class))] = $angles;
            }
        }

        return $poses;
    }
}
