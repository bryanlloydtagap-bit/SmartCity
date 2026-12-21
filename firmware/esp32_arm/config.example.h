#pragma once

// ---------------------------------------------------------------------------
// ESP32 robotic arm configuration EXAMPLE.
// Copy this file to config.h and fill in values for your deployment.
// config.h is git-ignored. Never commit real Wi-Fi credentials or tokens.
//
// All pins, limits and calibration flags are placeholders. Do not enable
// CALIBRATED until the arm has been commissioned with the servos powered from
// a current-limited supply / with the linkage disconnected, as appropriate.
// ---------------------------------------------------------------------------

// Wi-Fi network. Empty means the arm cannot receive commands (fail closed).
#define WIFI_SSID ""
#define WIFI_PASSWORD ""

// Must be identical to robot.deviceToken in the FarmConnect .env and to
// ROBOT_DEVICE_TOKEN in the ESP32-CAM / vision service configuration.
// Empty rejects every request.
#define ROBOT_DEVICE_TOKEN ""

// HTTP port the arm listens on. FarmConnect calls /pick, /stop and /reset here.
#define ARM_HTTP_PORT 80

// Set to 1 only after the servo pins, limits and pick poses have been verified
// on the physical arm. While 0, every /pick and /reset is refused.
#define CALIBRATED 0

// Servo signal pins. -1 means "not wired"; /pick and /reset refuse to actuate.
#define SERVO_BASE_PIN -1
#define SERVO_SHOULDER_PIN -1
#define SERVO_ELBOW_PIN -1
#define SERVO_GRIPPER_PIN -1

// Servo pulse widths in microseconds for the range used by your servos.
// These are the common hobby-servo defaults; verify for your exact servos.
#define SERVO_MIN_PULSE_US 500
#define SERVO_MAX_PULSE_US 2500

// Hard software limits in degrees. Match these to app/Config/Robot.php's
// servoLimits and tighten them to the mechanically safe range of your arm.
#define SERVO_BASE_MIN 0
#define SERVO_BASE_MAX 180
#define SERVO_SHOULDER_MIN 0
#define SERVO_SHOULDER_MAX 180
#define SERVO_ELBOW_MIN 0
#define SERVO_ELBOW_MAX 180
#define SERVO_GRIPPER_MIN 0
#define SERVO_GRIPPER_MAX 90

// Optional physical emergency-stop / limit switch input. Set to -1 if unused.
// Recommended: wire a normally-closed emergency-stop button between the pin
// and GND (with pull-up) so a disconnected wire also latches a stop.
#define ESTOP_PIN -1
#define ESTOP_ACTIVE_LOW 1

// Time to wait after each servo write before the next joint move (ms).
// Tune this to your arm's speed/torque safety. It does not command position.
#define SERVO_SETTLE_MS 350

// Number of recently processed decision ids remembered for duplicate rejection.
#define PROCESSED_ID_CAPACITY 24
