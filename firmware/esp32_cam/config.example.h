#pragma once

// ---------------------------------------------------------------------------
// ESP32-CAM snapshot node configuration EXAMPLE.
// Copy this file to config.h and fill in values for your deployment.
// config.h is git-ignored. Never commit real Wi-Fi credentials or tokens.
// ---------------------------------------------------------------------------

// Wi-Fi network. Leave empty to skip connecting (capture server still starts).
#define WIFI_SSID ""
#define WIFI_PASSWORD ""

// FarmConnect control plane base URL, e.g. "http://192.168.1.10:8080".
// Empty disables heartbeat posts.
#define CONTROL_PLANE_URL ""

// Must match robot.deviceToken in the FarmConnect .env / Config\Robot.
// Empty disables heartbeat posts; the snapshot endpoint is unauthenticated on
// the local camera LAN, so keep the camera network isolated.
#define ROBOT_DEVICE_TOKEN ""

// Set to the control-plane path if your deployment mounts the app elsewhere.
#define CONTROL_PLANE_HEARTBEAT_PATH "/api/device/heartbeat"
#define HEARTBEAT_INTERVAL_MS 30000UL

// Snapshot HTTP server port.
#define CAMERA_HTTP_PORT 80

// ---------------------------------------------------------------------------
// Camera pin mapping.
// The values below are the common AI-Thinker ESP32-CAM mapping. VERIFY them
// against the datasheet of the exact module you own before flashing and adjust
// here if your board differs. Camera location/focus/calibration is a physical
// deployment concern and is intentionally not encoded in firmware.
// ---------------------------------------------------------------------------
#define CAMERA_PIN_PWDN 32
#define CAMERA_PIN_RESET -1
#define CAMERA_PIN_XCLK 0
#define CAMERA_PIN_SIOD 26
#define CAMERA_PIN_SIOC 27
#define CAMERA_PIN_D7 35
#define CAMERA_PIN_D6 34
#define CAMERA_PIN_D5 39
#define CAMERA_PIN_D4 36
#define CAMERA_PIN_D3 21
#define CAMERA_PIN_D2 19
#define CAMERA_PIN_D1 18
#define CAMERA_PIN_D0 5
#define CAMERA_PIN_VSYNC 25
#define CAMERA_PIN_HREF 23
#define CAMERA_PIN_PCLK 22

#define CAMERA_XCLK_FREQ_HZ 20000000
#define CAMERA_FRAME_SIZE FRAMESIZE_SVGA
#define CAMERA_JPEG_QUALITY 12
