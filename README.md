# FarmConnect — Smart Farm with ESP32-CAM Crop Vision & Robotic Picking

A local CodeIgniter 4 prototype for farm monitoring, ESP32-CAM crop vision, validated robotic-arm picking, produce inventory, customer orders/reservations, irrigation, soil/environment monitoring, and water-resource alerts.

## Run on this PC

1. Open this project folder in VS Code.
2. Choose **Terminal → Run Task → FarmConnect: serve**.
3. Open `http://localhost:8080` in a browser.

The project uses the PHP installation bundled with XAMPP. Composer dependencies are included in `vendor`. The local MySQL database is `smartcity_db`.

## User roles and demo accounts

| Role | Username | Password |
| --- | --- | --- |
| Admin | `admin` | `admin123` |
| Farmer/Staff | `staff` | `staff123` |
| Customer | `resident` | `resident123` |

The demo accounts are for local development only. Do not expose this app to the internet with these credentials.

## Farm applications

- **Smart irrigation** — soil moisture readings, pump thresholds, manual controls, estimated water use.
- **Soil & environment** — temperature and humidity readings.
- **Smart water resources** — water-level monitoring, alerts, thresholds, pump response.
- **Crop vision & robotic picking** — ESP32-CAM snapshot → Python YOLO/OpenCV detection → validated decision → ESP32 robotic arm, with operator/admin emergency stop and simulated picking.
- **Produce inventory, orders & reservations** — staff confirm actual picked harvest quantities into stock; customers order/reserve and receive availability alerts; monthly harvest/staff reports.

Removed modules: Smart Waste Management (pages, service, tasks, API, JS, settings), Greenhouse monitoring (pages, view, metrics, status, settings), and the old Crop Harvest Readiness feature (readiness percentages/estimates, maturity dashboard, scan simulation, readiness API/JS/CSS). Harvest recording and monthly reporting remain as a general farm feature with no readiness dependency.

## Crop vision & robotic picking workflow

```
ESP32-CAM  --JPEG snapshot-->  Python vision service (YOLO + OpenCV)
                                      |
                                      | local validation
                                      v
                           POST /api/device/decision
                           X-Robot-Token: <robot.deviceToken>
                                      |
                                      v
                    FarmConnect PHP control plane (RobotArmService)
                    re-validates -> logs -> dispatches over Wi-Fi HTTP
                                      |
                                      v
                      ESP32 robotic arm /pick (or /stop, /reset)
                                      |
                                      v
                    Staff confirm actual quantity on Crop vision page
                           POST /api/harvests (manual | robot_pick)
                                      |
                                      v
                       Inventory stock + monthly harvest report
```

Only the PHP control plane can command the arm. The Python service never talks to the arm directly; it sends validated decisions to the PHP device endpoint. There is no MQTT broker or extra infrastructure — direct HTTP JSON over the local Wi-Fi/LAN.

### Endpoints

| Endpoint | Auth | Purpose |
| --- | --- | --- |
| `POST /api/device/heartbeat` | `X-Robot-Token` (CSRF-exempt) | Camera/vision heartbeat (`camera_connected`, `source`). |
| `POST /api/device/decision` | `X-Robot-Token` (fail closed when token empty) | Submit a vision decision for independent re-validation and dispatch. |
| `POST /api/robot/emergency-stop` | Admin or Farmer/Staff session | Latch operator stop locally; in hardware mode also `POST /stop` to the arm. |
| `POST /api/robot/reset-stop` | Admin session | Clear the stop only after the arm confirms `/reset` in hardware mode. |
| `POST /api/robot/simulate` | Admin or Farmer/Staff session | Run one mock detection through the real validation/dispatch path in simulation mode. |
| `POST /api/harvests` | Admin or Farmer/Staff session | Confirm picked crop quantity (`product_id`, `quantity`, `source: manual|robot_pick`, optional `decision_id`). |
| `GET /crop-vision` | Admin or Farmer/Staff session | Robot controls, status, latest decision, audit log, and harvest confirmation. |

Device endpoints use `X-Robot-Token` for the legacy robot bridge and compare it with `hash_equals` against `robot.deviceToken`. An empty configured token rejects every request. New IoT devices use their own per-device `X-Device-Token` (see **IoT devices** below), and legacy `X-Robot-Token` is not accepted on the new telemetry/command endpoints. `Config\Filters` exempts `api/device/*` from browser CSRF only; all other API routes remain session/CSRF protected.

### Validation before actuation

Both the Python service (locally) and the PHP control plane re-validate every decision. An arm command is not sent unless all checks pass:

- Decision id format and uniqueness (duplicate ids rejected)
- Crop class allowed by configured class→product map (hardware mode requires explicit map)
- Matched product exists, is active, and is not archived
- Confidence is finite and at least `robot.minConfidence`
- Capture timestamp is valid, fresh (`maxDecisionAgeSeconds`), and not in the future beyond `maxClockSkewSeconds`
- Normalised image coordinates are finite and inside `robot.workspace`
- Pick pose exists for the class and every servo angle is within `robot.servoLimits`
- Emergency stop is clear and no other pick is being dispatched
- Hardware mode requires non-empty token, non-empty arm base URL, and `robot.calibrated = true`

Invalid, stale, unknown-class, low-confidence, out-of-workspace, duplicate, stopped, or uncalibrated decisions are logged as rejected and never reach the arm. In hardware mode, a timeout or network failure during `/pick` records a failed decision and locks the robot out (latches emergency stop) until an administrator performs `/reset` and the arm confirms it.

## Configuration and secrets

Never commit real credentials. Copy `.env` template settings into a local `.env` (git-ignored), and copy example configs before editing.

### PHP app (`app/Config/Robot.php` or `.env` with `robot.` prefix)

Defaults are fail-safe and simulation-only:

| Setting | Default | Notes |
| --- | --- | --- |
| `mode` | `simulation` | `simulation` never contacts physical hardware; `hardware` dispatches to `armBaseUrl`. |
| `deviceToken` | empty | Shared secret for legacy robot/vision endpoints, arm requests, and vision service. Empty disables those routes. |
| `armBaseUrl` | empty | ESP32 arm base URL, e.g. `http://<arm-ip>`. Never a public internet endpoint. |
| `httpTimeoutSeconds` | `3` | Timeout for arm HTTP calls. |
| `minConfidence` | `0.70` | Minimum accepted YOLO/OpenCV confidence (0..1). |
| `maxDecisionAgeSeconds` | `10` | Max capture age before decision is stale. |
| `maxClockSkewSeconds` | `2` | Allowed future clock skew for `captured_at`. |
| `recentDecisionLimit` | `100` | Number of processed decision ids retained for duplicate detection. |
| `allowedClassMap` | empty | JSON map detector class → existing product id, e.g. `{"<detector-class>":"<product-id>"}`. Must match real YOLO class names and real inventory ids. |
| `workspace` | `{min_x:0.0,max_x:1.0,min_y:0.0,max_y:1.0}` | Normalised camera-frame box the arm can safely reach. Calibrate this; do not assume the full frame. Override with `robot.workspace.min_x = ...` etc. |
| `servoLimits` | base/shoulder/elbow 0–180, gripper 0–90 | Hard software limits in degrees. Tighten to the mechanically safe range of the real arm; override via `robot.servoLimits.<servo>.min/max`. |
| `pickPosesJson` | empty | JSON map class → calibrated servo angles `{"<class>":{"base":..,"shoulder":..,"elbow":..,"gripper":..}}`. Required for hardware mode. |
| `simulationPoseJson` | placeholder `default` pose | Used only in simulation mode when no calibrated pose is configured; does not describe real hardware. |
| `calibrated` | `false` | Set `true` only after physical calibration; otherwise hardware mode refuses every pick. |

Example `.env` overrides (use your own values, never commit this file):

```ini
robot.mode = hardware
robot.deviceToken = "<shared-random-secret>"
robot.armBaseUrl = http://<arm-ip>
robot.minConfidence = 0.75
robot.allowedClassMap = '{"<yolo-class>":"<product-id>"}'
robot.pickPosesJson = '{"<yolo-class>":{"base":<deg>,"shoulder":<deg>,"elbow":<deg>,"gripper":<deg>}}'
robot.workspace.min_x = <0..1>
robot.workspace.max_x = <0..1>
robot.workspace.min_y = <0..1>
robot.workspace.max_y = <0..1>
robot.calibrated = true
```

The admin Settings page shows a read-only summary (mode, whether token/endpoint are configured, calibration flag, allowed class names) without revealing secrets.

### Python vision service (`vision_service/`)

Copy `vision_service/config.example.json` to `vision_service/config.json` (git-ignored) and fill in real values. Prefer `VISION_DEVICE_TOKEN` in the environment instead of storing the token in the JSON file.

- `control_plane_url` / `VISION_CONTROL_PLANE_URL` — FarmConnect base URL.
- `device_token` / `VISION_DEVICE_TOKEN` — must equal `robot.deviceToken`.
- `camera_snapshot_url` / `VISION_CAMERA_SNAPSHOT_URL` — ESP32-CAM `/capture` URL (deployment-specific; no camera location is assumed).
- `allowed_classes` — real class names produced by your trained YOLO model; must align with `robot.allowedClassMap`.
- `workspace` — normalised reachable box; align with `robot.workspace`.
- `min_confidence` — align with `robot.minConfidence`.
- `max_decision_age_seconds`, `max_clock_skew_seconds` — align with PHP config.
- `mock_mode` — `true` returns one configured synthetic detection without camera/model; `false` fetches the snapshot and runs Ultralytics YOLO + OpenCV.
- `model_path` — local `.pt` model path (required when `mock_mode` is false).
- `mock_class`, `mock_confidence`, `mock_coordinates` — synthetic detection values for local simulation; the example uses obvious placeholders until you fill them in.

### Firmware configs

- `firmware/esp32_cam/config.example.h` → copy to `firmware/esp32_cam/config.h` (git-ignored): Wi-Fi SSID/password, control plane URL, device token, camera pins for your exact module.
- `firmware/esp32_arm/config.example.h` → copy to `firmware/esp32_arm/config.h` (git-ignored): Wi-Fi, device token, servo pins/limits, optional physical e-stop pin, calibration flag.
- `firmware/esp32_sensor_node/config.example.h` → copy to `firmware/esp32_sensor_node/config.h` (git-ignored): Wi-Fi, control plane URL, per-device token, module/metric, moisture sensor pin/calibration, optional fail-off relay pin.

### IoT device settings (`Config\Devices` or `.env` with `devices.` prefix)

Defaults are fail-safe and reject out-of-range input instead of clamping:

| Setting | Default | Notes |
| --- | --- | --- |
| `modules` | flood/irrigation/environment metrics | Allowed module/metric pairs and generic engineering bounds (0..100% moisture, 0..100 water level, -10..60 °C, 0..100% humidity, 0..10000 L). |
| `deviceTypes` | sensor_node, actuator, camera, vision_bridge, arm | Device types accepted by admin provisioning. |
| `defaultMaxSilenceSeconds` | `300` | Default staleness threshold for hardware-mode modules/devices. |
| `minMaxSilenceSeconds` / `maxMaxSilenceSeconds` | `30` / `3600` | Accepted range for `settings.max_silence_seconds`; values outside are rejected (422). |
| `maxClockSkewSeconds` | `30` | Maximum allowed `device_time` skew before telemetry is rejected. |
| `readingRetentionDays` | `30` | Raw `sensor_readings` older than this are pruned during ingest, at most once per hour. Override with `devices.readingRetentionDays = 14` in `.env`. |

## Simulation vs hardware

**Simulation mode (default):** no network calls are made to a physical arm or camera. Admin/Farmer-Staff can press **Simulate AI detection** to run one mock detection through the same validation and audit path; it is recorded as `simulated` and never moves hardware. Staff can still record harvest quantities manually. Use this for local development and UI checks.

**Hardware mode (after configuration + calibration):** validated decisions are sent to the ESP32 arm `/pick`; operator stop sends `/stop`; admin reset sends `/reset`. Until token, arm URL, sample class map, calibrated pick poses and `calibrated = true` are all present, decisions are rejected and the arm remains idle.

## Calibration procedure (documented, not done in code)

No real crop classes, camera location, workspace bounds, pick poses, servo positions, or pin maps are invented in this repository. Calibrate on the physical farm hardware before enabling `mode = hardware`:

1. **Camera placement & calibration:** mount the ESP32-CAM, verify the field of view and focus, and choose normalised image coordinates (`0..1`) for the reachable pick area. Record matching `workspace` bounds in both `app/Config/Robot.php` (or `.env`) and `vision_service/config.json`.
2. **YOLO model:** train/obtain a model for your actual crops, note the exact class names it emits, and map each allowed class to an existing product id in `robot.allowedClassMap` and `vision_service` `allowed_classes`. Do not allow classes that are not real crops/stock.
3. **Servo safe limits:** with the linkage slack or on a current-limited bench supply, home each joint and determine the mechanical min/max angles. Tighten `robot.servoLimits` and `firmware/esp32_arm/config.h` limits accordingly.
4. **Pick poses:** move the arm by hand/jog (using a separate safe bench procedure) to each crop's pick position, record the four servo angles, and put them in `robot.pickPosesJson` and the matching firmware limits. Do not use the placeholder simulation pose on real hardware.
5. **Emergency stop:** verify the operator stop button detaches servos/latches stop and that the software stop locks out further decisions. If wiring a physical e-stop, verify the configured `ESTOP_PIN` latches stop when pressed and cannot be reset while pressed.
6. **Dry run:** with the arm powered but not picking (servos disconnected/current-limited), run the vision service against the camera and observe rejected/accepted decisions in the audit log and arm `/health`. Fix any workspace/class/confidence mismatches.
7. **Enable hardware:** set `robot.calibrated = true`, `robot.mode = hardware`, arm `CALIBRATED 1`, flash both sketches, restart the app and vision service, then test `/reset`, `/stop`, and one carefully supervised pick. Keep a physical emergency stop accessible.

## Safety behavior summary

- Fail-closed defaults: simulation mode, empty token, empty class map/poses, `calibrated = false`.
- Arm boots latched in stop and requires `/reset`; firmware independently re-checks token, calibration, limits, duplicate ids and e-stop.
- Device API rejects every request when the configured token is empty; token comparison uses constant-time equality.
- Invalid/stale/low-confidence/unknown/out-of-workspace/duplicate decisions never reach the arm.
- Operator emergency stop works from Admin/Farmer-Staff; admin reset only succeeds after the arm confirms `/reset` in hardware mode, and hardware stop stays latched if the arm is unreachable.
- Pick failures/timeouts/Wi-Fi loss latch a fault/emergency stop locally and require admin reset; the firmware treats Wi-Fi loss as no new commands.
- Physical e-stop input (when wired) and servo hardware behavior must be verified on the real devices; software checks are not a substitute for a physical safety-rated stop.

## IoT devices (per-device tokens, telemetry, commands)

FarmConnect manages generic IoT devices (sensor nodes, actuators, cameras, vision bridges, arms) through the admin **Devices** page (`/devices`).

### Provisioning and token lifecycle

1. Sign in as admin and open **Devices** (or call the admin-only `POST /api/devices` with the session cookie and CSRF token). Choose a type, bind it to a module (`flood`, `irrigation`, `environment`, or `robot`), and optionally set a location and display order.
2. The generated 32-byte token is shown **once** in the response/UI. Only its SHA-256 hash is stored in `devices.token_hash`; it is never returned by state, list, detail, or readings responses.
3. Devices send that token in `X-Device-Token`. Requests with a missing, unknown, rotated-away, or deactivated token are rejected with `401` using constant-time `hash_equals` comparison.
4. Admins can deactivate/re-activate a device (`POST /api/devices/{id}/status`) or rotate its token (`POST /api/devices/{id}/rotate-token`), which invalidates the old token immediately. Each device is bound to one module, and telemetry for another module is rejected.

### Device endpoints (`X-Device-Token`, CSRF-exempt)

| Endpoint | Purpose |
| --- | --- |
| `POST /api/device/telemetry` | Ingest readings. Body: `{"device_time":"<ISO-8601>","readings":[{"module":"irrigation","metric":"moisture","value":42.5}],"meta":{"firmware":"...","metadata":{...}}}`. Updates `last_seen_at`/`last_ip`/`firmware`/`metadata`, module state/history, and pending commands. Returns `202` when at least one reading is accepted (partial acceptance reports `accepted` + `rejected`), `422` when no reading is accepted (including empty/malformed reading lists or every reading being rejected). Pending commands are piggybacked in `commands` and marked `delivered`. |
| `GET /api/device/commands` | Poll pending (undelivered, unexpired) commands for the authenticated device. |
| `POST /api/device/commands/{id}/ack` | Acknowledge a delivered/pending command: `{"status":"acked"|"failed","result":...}`. Invalid, foreign-device, or already-finalized commands return `422`. `acked` applies the physical effect (for `pump_on`/`pump_off`) to module state. |

Example device calls (replace placeholders and use your own token; never commit it):

```powershell
curl.exe -X POST "http://<control-plane>/api/device/telemetry" `
  -H "Content-Type: application/json" -H "X-Device-Token: <device-token>" `
  -d '{"readings":[{"module":"irrigation","metric":"moisture","value":42.5}]}'
curl.exe "http://<control-plane>/api/device/commands" -H "X-Device-Token: <device-token>"
curl.exe -X POST "http://<control-plane>/api/device/commands/<command-id>/ack" `
  -H "Content-Type: application/json" -H "X-Device-Token: <device-token>" `
  -d '{"status":"acked","result":{"relay":"on"}}'
```

Admin-only management endpoints (session + CSRF): `POST /api/devices`, `POST /api/devices/{id}/status`, `POST /api/devices/{id}/rotate-token`, `POST /api/devices/{id}/command`, and `GET /api/devices/{id}/readings` (returns device metadata, filtered/downsampled readings, and the 10 most recent commands for the detail modal/chart). The legacy `X-Robot-Token` shared secret still works only for `/api/device/heartbeat` and `/api/device/decision`; it is rejected on the new telemetry/command endpoints.

### Validation, modes, health and retention

- **Numeric validation:** each reading `value` must pass `is_numeric`, `is_finite`, and the `Config\Devices` module/metric bounds. Out-of-range, non-numeric, non-finite, unknown-metric, or wrong-module readings are rejected with an explicit reason and never clamped or stored. Payloads over 64 KB return `413`; excessive `device_time` clock skew (>30 s by default) rejects the request.
- **Module modes:** admin **Settings** chooses `simulation` or `hardware` per module (`flood`, `irrigation`, `environment`). Hardware mode ignores simulated values for that module. Pausing global simulation (`simulation_enabled = false`) does not disable device staleness detection, expiry sweeping, or hardware auto-pilot — silent hardware devices still become stale and expired commands are still swept while simulation is paused.
- **Staleness:** `settings.max_silence_seconds` accepts integers from 30 to 3600; values outside that range (or non-integers) are rejected with `422`. A hardware-mode module with no recent reading (or a device with no recent heartbeat) is marked stale/offline; `/api/state` exposes a compact `deviceHealth` summary used for the **DEVICES ONLINE** dashboard metric and Online/Stale/Never badges on `/devices`. Transition to stale emits one notification (no repeats until recovery).
- **Retention and pruning:** `sensor_readings` older than `devices.readingRetentionDays` (default 30 days) are deleted opportunistically during telemetry ingest, throttled to at most once per hour. Finalized commands (`acked`/`failed`/`expired`) are pruned to the newest 200 per device while all `pending`/`delivered` commands are kept; pruning is silent and runs on state persistence and command transitions.

### ESP32 sensor node example

`firmware/esp32_sensor_node/esp32_sensor_node.ino` is an example ESP32 sensor node (requires ArduinoJson v7). Copy `config.example.h` to `config.h`, set Wi-Fi, control-plane URL, the per-device token from provisioning, module/metric, and your sensor pin/raw ADC calibration. It sends telemetry on an interval, drains commands piggybacked on telemetry responses or polled from `/api/device/commands`, and acknowledges them. It fails closed: an empty URL/token or invalid calibration sends nothing, readings outside 0..100% are skipped rather than clamped, and without a configured relay (`IRRIGATION_RELAY_PIN -1` default) actuator commands are acknowledged `failed` and no relay is switched.

If devices or the control plane are exposed beyond an isolated farm LAN, terminate HTTPS at a reverse proxy and keep device tokens secret; never port-forward HTTP `/api/device/*` directly to the internet. There is no MQTT broker.

## Local data, database and schema

Shared farm records and demo accounts are stored in local MySQL `smartcity_db`. The authoritative schema is `app/Database/Schema/smartcity_db.sql` (11 tables, including the additive IoT tables `devices`, `sensor_readings`, and `device_commands` created with `CREATE TABLE IF NOT EXISTS`). Robot runtime state (emergency stop, arm state, camera heartbeat, recent decisions/processed ids) and module chart windows (40-point rolling history for flood, irrigation, environment) are stored as JSON in the existing `system_settings` rows with keys `robot`, `flood`, `irrigation`, `environment`. Device management persists state into `system_settings` plus the IoT tables.

Legacy waste (`waste_bins`, `waste_collection_history`) and crop-readiness (`crop_readiness`) tables have been fully removed from the schema. Harvest entries include `source` (`manual`/`robot_pick`) and optional `decision_id` in the application state/log only because the authoritative `harvests` table has no such columns. Activity feed and notifications are application-layer JSON files under `writable/state/` (capped at 80 and 100 entries respectively); the database schema must never contain a `notifications` or `alerts` table. The ESP32-CAM snapshot server is unauthenticated on the device LAN; keep the camera/arm network isolated.

## Repository layout

- `app/Views/admin/`, `app/Views/farmer-staff/`, `app/Views/customer/` — role pages.
- `app/Config/Robot.php`, `app/Services/RobotArmService.php`, `app/Controllers/Device.php` — robot configuration, validation/control plane, device endpoints.
- `app/Config/Devices.php`, `app/Services/DeviceAuthService.php`, `DeviceTelemetryService.php`, `DeviceCommandService.php`, `DeviceHealthService.php` — per-device tokens, telemetry validation/retention, command queue/pruning, health summary.
- `app/Views/admin/devices.php` — device registry UI with health badges, readings chart, and command history detail modal.
- `app/Views/partials/robot-controls.php`, `app/Views/admin/crop-vision.php`, `app/Views/farmer-staff/crop-vision.php` — shared control panel/page.
- `public/assets/farm-connect.js` — shared front-end interactions including `robotVision()`.
- `vision_service/` — Python YOLO/OpenCV bridge, mock detector, unit tests, config example.
- `firmware/esp32_cam/`, `firmware/esp32_arm/`, `firmware/esp32_sensor_node/` — example sketches and config templates (not hardware-tested in this repo).
- `tests/smoke/device_http_smoke.php` — end-to-end HTTP smoke test on a throwaway database and isolated writable directory.

## Verification status and hardware gaps

Checked locally where tooling is available: PHP syntax lint (`php -l`) on all changed app/test PHP files, PHPUnit unit tests (46 tests / 190 assertions) for `RobotArmService`, `DeviceAuthService`, `DeviceTelemetryService`, `DeviceCommandService`, and `HealthTest` (defaults, validation, token hashing/rotation/activation, telemetry bounds/clock skew, command lifecycle/pruning, hardware fail-closed and unreachable-arm lockout), Python unit tests and mock dry-run, JavaScript syntax checks (`node --check`), route inspection (`php spark routes`), and the end-to-end HTTP smoke test (`tests/smoke/device_http_smoke.php`, 127 assertions) against a temporary seeded database with isolated writable state (login/CSRF, device provisioning, token rejection/rotation/deactivation, numeric/range/module/clock-skew rejections, readings retention + hourly throttle, command enqueue→poll→ack→effect and duplicate/foreign ack rejection, persistence across requests, finalized-command pruning to 200/device, stale detection and expiry sweep/auto-pilot while simulation is paused, detail API/page markup, token_hash never exposed, and role restrictions).

Useful test commands:

```powershell
php vendor\bin\phpunit --configuration phpunit.dist.xml --filter "DeviceAuthServiceTest|DeviceTelemetryTest|DeviceCommandTest|RobotArmServiceTest|HealthTest"
php tests\smoke\device_http_smoke.php
python -m unittest discover -s vision_service -p "test_*.py" -v
python vision_service/service.py --config vision_service/config.example.json --once --dry-run
```

The smoke test requires local MySQL (`root`/no password by default, override with `SMOKE_DB_HOST`, `SMOKE_DB_PORT`, `SMOKE_DB_USER`, `SMOKE_DB_PASS`), creates and drops its own `smartcity_smoke_*` database, passes app settings through process environment variables (no repo `.env` is written), and uses a temporary writable path (`SMARTCITY_WRITABLE_PATH`) so live `writable/` state is untouched.

Hardware behavior has **not** been verified on real ESP32-CAM, ESP32 sensor node, ESP32 servo arm, Wi-Fi network, or trained YOLO model; the firmware sketches have not been compiled/flashed with a real board/Arduino toolchain in this environment. Before field use, complete the calibration procedure, verify physical e-stop/relay wiring, compile/flash with the matching board libraries (`ESP32Servo`, `ArduinoJson` v7), and run supervised dry/trial picks.
