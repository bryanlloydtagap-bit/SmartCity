/*
 * ESP32-CAM snapshot node (example, not hardware-tested).
 *
 * Workflow:
 *   ESP32-CAM GET /capture -> Python vision service YOLO/OpenCV detection
 *   -> FarmConnect PHP validation -> ESP32 arm /pick (or /stop, /reset)
 *
 * This sketch only captures and serves JPEG frames and optionally posts a
 * camera heartbeat to POST /api/device/heartbeat with the X-Robot-Token header.
 * It never receives pick commands and never talks to the robotic arm.
 *
 * Setup:
 *   1. Copy config.example.h to config.h and fill in your values.
 *   2. Select your ESP32-CAM board and flash. The example uses the AI-Thinker
 *      pin map from config.example.h; verify it against your exact module.
 *   3. Point vision_service config camera_snapshot_url at:
 *        http://<camera-ip>/capture
 *      (camera_snapshot_url is configured in vision_service, not here).
 */

#include <WiFi.h>
#include <esp_camera.h>
#include <HTTPClient.h>

#include "config.h"

static WiFiServer snapshotServer(CAMERA_HTTP_PORT);
static unsigned long lastHeartbeatAt = 0;

static String jsonEscape(const String &value) {
  String out;
  out.reserve(value.length() + 8);
  for (size_t i = 0; i < value.length(); ++i) {
    const char c = value[i];
    if (c == '"' || c == '\\') {
      out += '\\';
      out += c;
    } else if (c == '\n') {
      out += "\\n";
    } else if (c == '\r') {
      out += "\\r";
    } else {
      out += c;
    }
  }
  return out;
}

static bool tokenConfigured() {
  return strlen(ROBOT_DEVICE_TOKEN) > 0;
}

static bool controlPlaneConfigured() {
  return strlen(CONTROL_PLANE_URL) > 0 && strlen(WIFI_SSID) > 0;
}

static bool initCamera() {
  camera_config_t config = {};
  config.ledc_channel = LEDC_CHANNEL_0;
  config.ledc_timer = LEDC_TIMER_0;
  config.pin_d0 = CAMERA_PIN_D0;
  config.pin_d1 = CAMERA_PIN_D1;
  config.pin_d2 = CAMERA_PIN_D2;
  config.pin_d3 = CAMERA_PIN_D3;
  config.pin_d4 = CAMERA_PIN_D4;
  config.pin_d5 = CAMERA_PIN_D5;
  config.pin_d6 = CAMERA_PIN_D6;
  config.pin_d7 = CAMERA_PIN_D7;
  config.pin_xclk = CAMERA_PIN_XCLK;
  config.pin_pclk = CAMERA_PIN_PCLK;
  config.pin_vsync = CAMERA_PIN_VSYNC;
  config.pin_href = CAMERA_PIN_HREF;
  config.pin_sccb_sda = CAMERA_PIN_SIOD;
  config.pin_sccb_scl = CAMERA_PIN_SIOC;
  config.pin_pwdn = CAMERA_PIN_PWDN;
  config.pin_reset = CAMERA_PIN_RESET;
  config.xclk_freq_hz = CAMERA_XCLK_FREQ_HZ;
  config.frame_size = CAMERA_FRAME_SIZE;
  config.pixel_format = PIXFORMAT_JPEG;
  config.jpeg_quality = CAMERA_JPEG_QUALITY;
  config.fb_count = 1;
  config.grab_mode = CAMERA_GRAB_WHEN_EMPTY;

  const esp_err_t error = esp_camera_init(&config);
  if (error != ESP_OK) {
    Serial.printf("Camera init failed: 0x%x\n", error);
    return false;
  }
  return true;
}

static void connectWifi() {
  if (strlen(WIFI_SSID) == 0) {
    Serial.println("Wi-Fi SSID is not configured; snapshot server only.");
    return;
  }
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  const unsigned long startedAt = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - startedAt < 20000UL) {
    delay(250);
    Serial.print('.');
  }
  Serial.println();
  if (WiFi.status() == WL_CONNECTED) {
    Serial.print("Camera IP: ");
    Serial.println(WiFi.localIP());
  } else {
    Serial.println("Wi-Fi connection failed; snapshot server only.");
  }
}

static void sendHeartbeat(bool connected) {
  if (!controlPlaneConfigured()) {
    return;
  }
  if (WiFi.status() != WL_CONNECTED) {
    return;
  }
  if (!tokenConfigured()) {
    // The control plane rejects tokenless requests; fail closed and do not send.
    return;
  }

  HTTPClient http;
  const String url = String(CONTROL_PLANE_URL) + CONTROL_PLANE_HEARTBEAT_PATH;
  if (!http.begin(url)) {
    return;
  }
  http.setTimeout(3000);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Robot-Token", ROBOT_DEVICE_TOKEN);
  const String body = String("{\"camera_connected\":") + (connected ? "true" : "false") + ",\"source\":\"esp32cam\"}";
  const int status = http.POST(body);
  http.end();
  Serial.printf("Heartbeat status: %d\n", status);
}

static void handleClient(WiFiClient &client) {
  client.setTimeout(1000);
  const String requestLine = client.readStringUntil('\n');
  if (requestLine.length() == 0) {
    return;
  }
  while (client.connected()) {
    const String header = client.readStringUntil('\n');
    if (header.length() == 0 || header == "\r") {
      break;
    }
  }

  const bool wantsCapture = requestLine.startsWith("GET /capture ");
  const bool wantsHealth = requestLine.startsWith("GET /health ");
  if (!wantsCapture && !wantsHealth) {
    client.print("HTTP/1.1 404 Not Found\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n{\"ok\":false,\"error\":\"Not found\"}");
    return;
  }

  if (wantsHealth) {
    const String body = "{\"ok\":true,\"camera_connected\":true}";
    client.print("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: ");
    client.print(body.length());
    client.print("\r\n\r\n");
    client.print(body);
    return;
  }

  camera_fb_t *frame = esp_camera_fb_get();
  if (frame == nullptr) {
    sendHeartbeat(false);
    client.print("HTTP/1.1 503 Service Unavailable\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n{\"ok\":false,\"error\":\"Camera capture failed\"}");
    return;
  }
  client.print("HTTP/1.1 200 OK\r\nContent-Type: image/jpeg\r\nConnection: close\r\nContent-Length: ");
  client.print(frame->len);
  client.print("\r\n\r\n");
  size_t sent = 0;
  while (sent < frame->len && client.connected()) {
    const size_t written = client.write(frame->buf + sent, frame->len - sent);
    if (written == 0) {
      break;
    }
    sent += written;
  }
  esp_camera_fb_return(frame);
  if (sent == frame->len) {
    sendHeartbeat(true);
  } else {
    sendHeartbeat(false);
  }
}

void setup() {
  Serial.begin(115200);
  delay(500);
  Serial.println();
  Serial.println("FarmConnect ESP32-CAM snapshot node");

  const bool cameraReady = initCamera();
  connectWifi();

  snapshotServer.begin();
  if (cameraReady) {
    sendHeartbeat(true);
  }
  lastHeartbeatAt = millis();
}

void loop() {
  const bool cameraConnected = true;
  if (WiFi.status() == WL_CONNECTED && millis() - lastHeartbeatAt >= HEARTBEAT_INTERVAL_MS) {
    lastHeartbeatAt = millis();
    sendHeartbeat(cameraConnected);
  }

  WiFiClient client = snapshotServer.accept();
  if (client) {
    handleClient(client);
    delay(2);
    client.stop();
  }
}
