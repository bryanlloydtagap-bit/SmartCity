/*
 * ESP32 sensor node (example, not hardware-tested).
 *
 * Sends telemetry to FarmConnect with its own per-device token and processes
 * any pending commands piggybacked on the telemetry response or polled from
 * GET /api/device/commands.
 *
 * Endpoints used (all require X-Device-Token: <DEVICE_TOKEN>):
 *   POST /api/device/telemetry
 *   GET  /api/device/commands
 *   POST /api/device/commands/<id>/ack
 *
 * Safety / fail-closed behavior:
 *   - Empty Wi-Fi, control-plane URL or device token disables all requests.
 *   - Sensor readings outside 0..100% (bad ADC/calibration) are skipped and
 *     never clamped or sent.
 *   - Without a configured relay (IRRIGATION_RELAY_PIN < 0) or for unknown
 *     actions, commands are acknowledged as failed and nothing is actuated.
 *   - Relay is initialized OFF on boot.
 *
 * Setup:
 *   1. In FarmConnect admin, provision a device (type sensor_node, module
 *      irrigation) and copy the token shown ONCE from the response/UI into
 *      config.h as DEVICE_TOKEN.
 *   2. Copy config.example.h to config.h, fill in Wi-Fi, URL, token, pin and
 *      calibration values for your exact sensor.
 *   3. Install ArduinoJson (v7) in Arduino IDE / PlatformIO and flash.
 */

#include <WiFi.h>
#include <HTTPClient.h>
#include <ArduinoJson.h>
#include <math.h>

#include "config.h"

static unsigned long lastTelemetryAt = 0;
static unsigned long lastCommandPollAt = 0;
static unsigned long lastWifiAttemptAt = 0;

static bool relayOn = false;

static bool networkConfigured() {
  return strlen(WIFI_SSID) > 0 && strlen(CONTROL_PLANE_URL) > 0 && strlen(DEVICE_TOKEN) > 0;
}

static bool relayConfigured() {
  return IRRIGATION_RELAY_PIN >= 0;
}

static void applyRelay(bool on) {
  if (!relayConfigured()) {
    return;
  }
  relayOn = on;
  const bool activeHigh = RELAY_ACTIVE_HIGH != 0;
  digitalWrite(IRRIGATION_RELAY_PIN, on == activeHigh ? HIGH : LOW);
}

static String endpoint(const char *path) {
  String base = String(CONTROL_PLANE_URL);
  while (base.endsWith("/")) {
    base.remove(base.length() - 1);
  }
  return base + path;
}

static bool validCommandId(const String &id) {
  if (id.length() < 4 || id.length() > 80) {
    return false;
  }
  for (size_t i = 0; i < id.length(); ++i) {
    const char c = id[i];
    const bool ok = (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z')
      || (c >= '0' && c <= '9') || c == '-' || c == '_';
    if (!ok) {
      return false;
    }
  }
  return true;
}

static int httpPostJson(const String &url, const String &body, String *responseBody) {
  HTTPClient http;
  if (!http.begin(url)) {
    return -1;
  }
  http.setTimeout(HTTP_TIMEOUT_MS);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Device-Token", DEVICE_TOKEN);
  const int status = http.POST(body);
  if (responseBody != nullptr) {
    *responseBody = http.getString();
  }
  http.end();
  return status;
}

static int httpGet(const String &url, String *responseBody) {
  HTTPClient http;
  if (!http.begin(url)) {
    return -1;
  }
  http.setTimeout(HTTP_TIMEOUT_MS);
  http.addHeader("Accept", "application/json");
  http.addHeader("X-Device-Token", DEVICE_TOKEN);
  const int status = http.GET();
  if (responseBody != nullptr) {
    *responseBody = http.getString();
  }
  http.end();
  return status;
}

static bool readMoisturePercent(double &percent, int &rawValue) {
  if (SOIL_MOISTURE_PIN < 0) {
    return false;
  }
  const int dryRaw = SOIL_MOISTURE_DRY_RAW;
  const int wetRaw = SOIL_MOISTURE_WET_RAW;
  if (dryRaw <= wetRaw || wetRaw < 0 || dryRaw > 4095) {
    Serial.println("Moisture calibration invalid; no telemetry sent.");
    return false;
  }

  rawValue = analogRead(SOIL_MOISTURE_PIN);
  const double computed = 100.0 * (static_cast<double>(dryRaw - rawValue) / static_cast<double>(dryRaw - wetRaw));
  if (!isfinite(computed) || computed < 0.0 || computed > 100.0) {
    return false;
  }
  percent = computed;
  return true;
}

static bool sendAck(const String &commandId, const char *status, const char *reason, bool includeRelay) {
  if (!validCommandId(commandId)) {
    return false;
  }
  JsonDocument doc;
  doc["status"] = status;
  JsonObject result = doc["result"].to<JsonObject>();
  if (includeRelay) {
    result["relay"] = relayOn ? "on" : "off";
  } else if (reason != nullptr) {
    result["reason"] = reason;
  }
  String body;
  serializeJson(doc, body);
  const String url = endpoint(ACK_PATH_PREFIX) + commandId + "/ack";
  const int httpStatus = httpPostJson(url, body, nullptr);
  Serial.printf("Ack %s -> HTTP %d\n", commandId.c_str(), httpStatus);
  return httpStatus == 200;
}

static void executeCommand(const String &commandId, const String &action) {
  if (!relayConfigured()) {
    // Pure sensor node: reject actuator commands explicitly instead of pretending success.
    sendAck(commandId, "failed", "no_actuator_configured", false);
    return;
  }
  if (action == "pump_on") {
    applyRelay(true);
    sendAck(commandId, "acked", nullptr, true);
    return;
  }
  if (action == "pump_off") {
    applyRelay(false);
    sendAck(commandId, "acked", nullptr, true);
    return;
  }
  sendAck(commandId, "failed", "unsupported_action", false);
}

static void handleCommands(JsonArrayConst commands) {
  size_t processed = 0;
  for (JsonVariantConst item : commands) {
    if (processed >= MAX_COMMANDS_PER_RESPONSE) {
      break;
    }
    if (!item.is<JsonObjectConst>()) {
      continue;
    }
    processed++;
    const String id = item["id"] | "";
    const String action = item["action"] | "";
    if (!validCommandId(id)) {
      Serial.println("Ignoring command with invalid id.");
      continue;
    }
    executeCommand(id, action);
  }
}

static void handleCommandResponse(const String &responseBody) {
  if (responseBody.length() == 0) {
    return;
  }
  JsonDocument doc;
  const DeserializationError error = deserializeJson(doc, responseBody);
  if (error) {
    Serial.println("Unable to parse command response JSON.");
    return;
  }
  if (doc["commands"].is<JsonArrayConst>()) {
    handleCommands(doc["commands"].as<JsonArrayConst>());
  }
}

static void sendTelemetry() {
  double percent = 0.0;
  int rawValue = 0;
  if (!readMoisturePercent(percent, rawValue)) {
    return;
  }

  JsonDocument doc;
  JsonArray readings = doc["readings"].to<JsonArray>();
  JsonObject reading = readings.add<JsonObject>();
  reading["module"] = DEVICE_MODULE;
  reading["metric"] = DEVICE_METRIC;
  reading["value"] = percent;

  JsonObject meta = doc["meta"].to<JsonObject>();
  meta["firmware"] = FIRMWARE_VERSION;
  JsonObject metadata = meta["metadata"].to<JsonObject>();
  metadata["raw_adc"] = rawValue;

  String body;
  serializeJson(doc, body);
  String response;
  const int status = httpPostJson(endpoint(TELEMETRY_PATH), body, &response);
  Serial.printf("Telemetry moisture=%.2f%% raw=%d -> HTTP %d\n", percent, rawValue, status);
  if (status == 202 || status == 200) {
    // Telemetry responses piggyback pending commands and mark them delivered.
    handleCommandResponse(response);
  }
}

static void pollCommands() {
  String response;
  const int status = httpGet(endpoint(COMMANDS_PATH), &response);
  if (status == 200) {
    handleCommandResponse(response);
  } else if (status < 0) {
    Serial.println("Command poll failed (network).");
  }
}

static void maintainWifi() {
  if (WiFi.status() == WL_CONNECTED) {
    return;
  }
  const unsigned long now = millis();
  if (now - lastWifiAttemptAt < 10000UL) {
    return;
  }
  lastWifiAttemptAt = now;
  Serial.println("Connecting to Wi-Fi...");
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
}

void setup() {
  Serial.begin(115200);
  delay(200);

  if (relayConfigured()) {
    pinMode(IRRIGATION_RELAY_PIN, OUTPUT);
  }
  // Fail-safe boot state: relay OFF (or inactive).
  applyRelay(false);

  if (!networkConfigured()) {
    Serial.println("Wi-Fi, CONTROL_PLANE_URL or DEVICE_TOKEN not configured; network disabled.");
    return;
  }
  maintainWifi();
}

void loop() {
  if (!networkConfigured()) {
    delay(1000);
    return;
  }

  maintainWifi();
  if (WiFi.status() != WL_CONNECTED) {
    delay(100);
    return;
  }

  const unsigned long now = millis();
  if (now - lastTelemetryAt >= TELEMETRY_INTERVAL_MS) {
    lastTelemetryAt = now;
    sendTelemetry();
  }
  if (now - lastCommandPollAt >= COMMAND_POLL_INTERVAL_MS) {
    lastCommandPollAt = now;
    pollCommands();
  }
  delay(50);
}
