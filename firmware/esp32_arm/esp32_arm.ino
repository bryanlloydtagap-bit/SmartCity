/*
 * ESP32 robotic arm actuator (example, not hardware-tested).
 *
 * HTTP API (JSON, all endpoints require X-Robot-Token matching ROBOT_DEVICE_TOKEN):
 *   POST /pick   {"id":"...", "pose":{"base":..,"shoulder":..,"elbow":..,"gripper":..}}
 *   POST /stop   {}   latching stop; detaches all servos
 *   POST /reset  {}   clears latch only if calibrated, token set, e-stop clear
 *
 * Safety behavior implemented in firmware as a second independent layer under
 * the FarmConnect PHP control plane:
 *   - Boots latched in stop; /reset is required after every boot.
 *   - Refuses every request when token, Wi-Fi, calibration or servo pins are
 *     not configured.
 *   - Validates every servo angle against the configured hard limits before
 *     any servo is attached or moved; never repairs/clamps a bad pose.
 *   - Rejects duplicate decision ids and malformed requests.
 *   - Physical e-stop input (if configured) latches stop and detaches servos.
 *   - On Wi-Fi loss no new commands arrive; the arm holds its last state and
 *     the local stop latch is unchanged. The PHP control plane locks out and
 *     reports a fault if a pick is not acknowledged before its timeout.
 *
 * Setup:
 *   1. Copy config.example.h to config.h, fill in Wi-Fi/token/pins/limits.
 *   2. Install the ArduinoJson library (v7) in Arduino IDE / PlatformIO.
 *   3. Calibrate the arm with pick poses configured in app/Config/Robot.php
 *      (robot.pickPosesJson) and set CALIBRATED 1 only after verification.
 */

#include <WiFi.h>
#include <WebServer.h>
#include <ArduinoJson.h>
#include <ESP32Servo.h>

#include "config.h"

static WebServer server(ARM_HTTP_PORT);

static bool stopLatched = true;

struct ServoChannel {
  const char *name;
  int pin;
  int minAngle;
  int maxAngle;
  Servo servo;
  bool attached;
};

static ServoChannel channels[] = {
  {"base", SERVO_BASE_PIN, SERVO_BASE_MIN, SERVO_BASE_MAX, Servo(), false},
  {"shoulder", SERVO_SHOULDER_PIN, SERVO_SHOULDER_MIN, SERVO_SHOULDER_MAX, Servo(), false},
  {"elbow", SERVO_ELBOW_PIN, SERVO_ELBOW_MIN, SERVO_ELBOW_MAX, Servo(), false},
  {"gripper", SERVO_GRIPPER_PIN, SERVO_GRIPPER_MIN, SERVO_GRIPPER_MAX, Servo(), false},
};
static const size_t CHANNEL_COUNT = sizeof(channels) / sizeof(channels[0]);

static String processedIds[PROCESSED_ID_CAPACITY];
static size_t processedCursor = 0;

static bool tokenConfigured() {
  return strlen(ROBOT_DEVICE_TOKEN) > 0;
}

static bool wiringConfigured() {
  if (strlen(WIFI_SSID) == 0 || CALIBRATED == 0) {
    return false;
  }
  for (size_t i = 0; i < CHANNEL_COUNT; ++i) {
    if (channels[i].pin < 0) {
      return false;
    }
  }
  return true;
}

static bool physicalEStopActive() {
  if (ESTOP_PIN < 0) {
    return false;
  }
  const int level = digitalRead(ESTOP_PIN);
  return ESTOP_ACTIVE_LOW ? (level == LOW) : (level == HIGH);
}

static void detachAllServos() {
  for (size_t i = 0; i < CHANNEL_COUNT; ++i) {
    if (channels[i].attached) {
      channels[i].servo.detach();
      channels[i].attached = false;
    }
  }
}

static void latchStop(const char *reason) {
  stopLatched = true;
  detachAllServos();
  Serial.print("STOP latched: ");
  Serial.println(reason);
}

static bool constantTimeEquals(const String &a, const String &b) {
  if (a.length() != b.length()) {
    return false;
  }
  uint8_t diff = 0;
  for (size_t i = 0; i < a.length(); ++i) {
    diff |= static_cast<uint8_t>(a[i] ^ b[i]);
  }
  return diff == 0;
}

static bool authorized() {
  if (!tokenConfigured()) {
    return false;
  }
  if (!server.hasHeader("X-Robot-Token")) {
    return false;
  }
  return constantTimeEquals(server.header("X-Robot-Token"), String(ROBOT_DEVICE_TOKEN));
}

static void sendJson(int status, const String &body) {
  server.send(status, "application/json", body);
}

static void sendError(int status, const String &error) {
  JsonDocument out;
  out["ok"] = false;
  out["error"] = error;
  String body;
  serializeJson(out, body);
  sendJson(status, body);
}

static bool alreadyProcessed(const String &id) {
  for (size_t i = 0; i < PROCESSED_ID_CAPACITY; ++i) {
    if (processedIds[i] == id) {
      return true;
    }
  }
  return false;
}

static void rememberProcessed(const String &id) {
  processedIds[processedCursor] = id;
  processedCursor = (processedCursor + 1) % PROCESSED_ID_CAPACITY;
}

static bool validId(const String &id) {
  if (id.length() < 4 || id.length() > 80) {
    return false;
  }
  for (size_t i = 0; i < id.length(); ++i) {
    const char c = id[i];
    const bool ok = (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9')
      || c == '.' || c == '_' || c == ':' || c == '-';
    if (!ok) {
      return false;
    }
  }
  return true;
}

static void handlePick() {
  if (!authorized()) {
    sendError(401, "Unauthorized device request.");
    return;
  }
  if (physicalEStopActive()) {
    latchStop("physical e-stop active");
    sendError(423, "Physical emergency stop is active.");
    return;
  }
  if (stopLatched) {
    sendError(423, "Emergency stop is latched. Send /reset first.");
    return;
  }
  if (!wiringConfigured()) {
    sendError(503, "Arm is not calibrated/configured; refusing to move.");
    return;
  }

  JsonDocument doc;
  const DeserializationError parseError = deserializeJson(doc, server.arg("plain"));
  if (parseError) {
    sendError(400, "Request body must be a JSON object.");
    return;
  }
  const String id = doc["id"] | "";
  if (!validId(id)) {
    sendError(422, "Invalid decision id.");
    return;
  }
  if (alreadyProcessed(id)) {
    sendError(409, "Duplicate decision id.");
    return;
  }
  if (!doc["pose"].is<JsonObject>()) {
    sendError(422, "pose must contain base, shoulder, elbow and gripper angles.");
    return;
  }
  JsonObject pose = doc["pose"].as<JsonObject>();

  // Validate every joint BEFORE attaching or moving any servo.
  int targets[CHANNEL_COUNT];
  for (size_t i = 0; i < CHANNEL_COUNT; ++i) {
    if (!pose[channels[i].name].is<float>() && !pose[channels[i].name].is<int>()) {
      sendError(422, String("Missing numeric angle for servo: ") + channels[i].name + ".");
      return;
    }
    const float value = pose[channels[i].name].as<float>();
    if (!isfinite(value)) {
      sendError(422, String("Non-finite angle for servo: ") + channels[i].name + ".");
      return;
    }
    if (value < static_cast<float>(channels[i].minAngle) || value > static_cast<float>(channels[i].maxAngle)) {
      sendError(422, String("Angle outside configured limits for servo: ") + channels[i].name + ".");
      return;
    }
    targets[i] = static_cast<int>(lroundf(value));
  }

  if (physicalEStopActive()) {
    latchStop("physical e-stop active before move");
    sendError(423, "Physical emergency stop is active.");
    return;
  }

  rememberProcessed(id);
  for (size_t i = 0; i < CHANNEL_COUNT; ++i) {
    if (physicalEStopActive()) {
      latchStop("physical e-stop active during move");
      sendError(423, "Physical emergency stop interrupted the pick.");
      return;
    }
    if (stopLatched) {
      sendError(423, "Emergency stop latched during the pick.");
      return;
    }
    channels[i].servo.setPeriodHertz(50);
    channels[i].servo.attach(channels[i].pin, SERVO_MIN_PULSE_US, SERVO_MAX_PULSE_US);
    channels[i].attached = true;
    channels[i].servo.write(targets[i]);
    delay(SERVO_SETTLE_MS);
  }

  if (physicalEStopActive()) {
    latchStop("physical e-stop active after move");
    sendError(423, "Physical emergency stop activated during the pick.");
    return;
  }

  JsonDocument out;
  out["ok"] = true;
  out["id"] = id;
  out["status"] = "picked";
  String body;
  serializeJson(out, body);
  sendJson(200, body);
}

static void handleStop() {
  if (!authorized()) {
    sendError(401, "Unauthorized device request.");
    return;
  }
  latchStop("operator stop request");
  JsonDocument out;
  out["ok"] = true;
  out["status"] = "emergency_stop";
  String body;
  serializeJson(out, body);
  sendJson(200, body);
}

static void handleReset() {
  if (!authorized()) {
    sendError(401, "Unauthorized device request.");
    return;
  }
  if (!wiringConfigured()) {
    sendError(503, "Arm is not calibrated/configured; stop remains latched.");
    return;
  }
  if (physicalEStopActive()) {
    latchStop("physical e-stop active during reset");
    sendError(423, "Physical emergency stop is active; cannot clear stop.");
    return;
  }
  stopLatched = false;
  detachAllServos();
  JsonDocument out;
  out["ok"] = true;
  out["status"] = "idle";
  String body;
  serializeJson(out, body);
  sendJson(200, body);
}

static void handleHealth() {
  JsonDocument out;
  out["ok"] = true;
  out["status"] = stopLatched ? "emergency_stop" : "idle";
  out["calibrated"] = CALIBRATED != 0;
  out["estop_active"] = physicalEStopActive();
  String body;
  serializeJson(out, body);
  sendJson(200, body);
}

void setup() {
  Serial.begin(115200);
  delay(500);
  if (ESTOP_PIN >= 0) {
    pinMode(ESTOP_PIN, ESTOP_ACTIVE_LOW ? INPUT_PULLUP : INPUT_PULLDOWN);
  }

  // Fail-safe boot state: no servo attached, emergency stop latched.
  detachAllServos();
  stopLatched = true;

  if (strlen(WIFI_SSID) == 0 || !tokenConfigured()) {
    Serial.println("Wi-Fi or device token not configured; arm will reject commands.");
  }
  if (wiringConfigured()) {
    WiFi.mode(WIFI_STA);
    WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
    const unsigned long startedAt = millis();
    while (WiFi.status() != WL_CONNECTED && millis() - startedAt < 20000UL) {
      delay(250);
    }
    if (WiFi.status() == WL_CONNECTED) {
      Serial.print("Arm IP: ");
      Serial.println(WiFi.localIP());
    }
  }

  server.on("/pick", HTTP_POST, handlePick);
  server.on("/stop", HTTP_POST, handleStop);
  server.on("/reset", HTTP_POST, handleReset);
  server.on("/health", HTTP_GET, handleHealth);
  server.begin();
  Serial.println("FarmConnect ESP32 arm listening (stop latched until /reset).");
}

void loop() {
  if (physicalEStopActive() && !stopLatched) {
    latchStop("physical e-stop active");
  }
  server.handleClient();
  if (stopLatched) {
    detachAllServos();
  }
  delay(2);
}
