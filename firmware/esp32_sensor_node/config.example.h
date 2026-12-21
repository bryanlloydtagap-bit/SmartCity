#pragma once

// ---------------------------------------------------------------------------
// ESP32 sensor node configuration EXAMPLE.
// Copy this file to config.h and fill in values for your deployment.
// config.h is git-ignored. Never commit real Wi-Fi credentials or tokens.
//
// The node is fail-closed: with an empty URL/token, an unconfigured sensor pin
// or invalid calibration it sends no telemetry and actuates nothing.
// ---------------------------------------------------------------------------

// Wi-Fi network. Empty disables all network traffic.
#define WIFI_SSID ""
#define WIFI_PASSWORD ""

// FarmConnect control plane base URL, e.g. "http://192.168.1.10:8080".
// Empty disables all network traffic. Use HTTPS (reverse proxy) if traffic
// leaves the isolated farm LAN.
#define CONTROL_PLANE_URL ""

// Per-device token shown ONCE when the admin provisions this device under
// FarmConnect -> Devices. Sent as the X-Device-Token header. Empty disables
// every request. Do not reuse the robot.deviceToken shared secret here.
#define DEVICE_TOKEN ""

// Device API paths (change only if the app is mounted under a sub-path).
#define TELEMETRY_PATH "/api/device/telemetry"
#define COMMANDS_PATH "/api/device/commands"
#define ACK_PATH_PREFIX "/api/device/commands/"

// Must match the module/metric the device is bound to in FarmConnect.
// Generic bounds: irrigation/moisture is 0..100 (%).
#define DEVICE_MODULE "irrigation"
#define DEVICE_METRIC "moisture"
#define FIRMWARE_VERSION "esp32-sensor-node-example"

// Analog soil-moisture sensor pin. -1 disables sampling and telemetry.
// GPIO34 is ADC1 (input-only); prefer ADC1 pins while Wi-Fi is active.
#define SOIL_MOISTURE_PIN 34

// Raw ADC readings measured on YOUR sensor (12-bit ESP32 ADC, 0..4095).
// DRY_RAW is the probe in dry air, WET_RAW is the probe fully wet in water.
// Keep DRY_RAW > WET_RAW. Readings outside 0..100% are rejected, never clamped.
#define SOIL_MOISTURE_DRY_RAW 3200
#define SOIL_MOISTURE_WET_RAW 1200

// Optional relay output. Leave -1 for a pure sensor node: received commands
// are acknowledged as failed and nothing is switched. Set only after wiring a
// safe, fail-OFF relay and provisioning the device as an actuator.
#define IRRIGATION_RELAY_PIN -1
#define RELAY_ACTIVE_HIGH 1

// Sampling and polling intervals.
#define TELEMETRY_INTERVAL_MS 30000UL
#define COMMAND_POLL_INTERVAL_MS 5000UL
#define HTTP_TIMEOUT_MS 4000

// Upper bound of pending commands processed from one response.
#define MAX_COMMANDS_PER_RESPONSE 8
