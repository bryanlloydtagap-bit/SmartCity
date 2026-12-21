# FarmConnect vision service (ESP32-CAM → Python → control plane)

This service bridges the ESP32-CAM to the FarmConnect PHP control plane:

1. Receives an uploaded image on `POST /detect` (JSON `image_base64` or raw `image/*`) **or** fetches `camera_snapshot_url` from the ESP32-CAM.
2. Detects crops with Ultralytics YOLO on an OpenCV-decoded frame (real mode) or produces one configured synthetic detection (mock mode).
3. Validates class, confidence, capture freshness, clock skew, finite values and workspace bounds locally.
4. Posts the decision to `POST /api/device/decision` on the FarmConnect control plane with the `X-Robot-Token` header.

The PHP control plane (`App\Services\RobotArmService`) re-validates the decision and is the only component that forwards `/pick`, `/stop` or `/reset` to the ESP32 robotic arm. This service never contacts the arm directly and never holds arm credentials.

## Files

- `service.py` — HTTP service, detector adapters, local validation, delivery.
- `config.example.json` — placeholder configuration. Copy to `config.json` (git-ignored) or pass `--config`. The example has `dry_run: true` so it cannot accidentally command hardware until you configure it.
- `requirements.txt` — optional packages needed only when `mock_mode` is `false`.
- `test_service.py` — unit tests for mock mode and validation rules.

## Run in mock mode (no hardware or model required)

```powershell
python vision_service/service.py --config vision_service/config.example.json --once --dry-run
```

Expected: exit code `0` and JSON containing `"dry_run": true` and a `decision` object. Nothing is sent to the control plane and no database rows change. The example class is an obvious placeholder (`replace_with_your_detector_class`); replace it with a real detector class from your trained model before delivering decisions to the control plane.

To serve HTTP locally in mock mode:

```powershell
python vision_service/service.py --config vision_service/config.example.json --listen-host 127.0.0.1 --listen-port 8090
curl -X POST http://127.0.0.1:8090/detect -H "Content-Type: application/json" -d "{}"
```

Run unit tests:

```powershell
python -m unittest discover -s vision_service -p "test_*.py" -v
```

## Configuration and secrets

Copy `config.example.json` to `config.json` and fill in real values only on the deployment machine. `config.json` is ignored by Git. `device_token` must match `robot.deviceToken` in the app `.env`; prefer setting it via the `VISION_DEVICE_TOKEN` environment variable so it is not written to disk.

Environment overrides: `VISION_CONTROL_PLANE_URL`, `VISION_DEVICE_TOKEN`, `VISION_CAMERA_SNAPSHOT_URL`, `VISION_MODEL_PATH`, `VISION_MOCK_CLASS`, `VISION_MOCK_MODE`, `VISION_DRY_RUN`.

- `allowed_classes` must match the detector's real class names (or be translated by the YOLO model output) and the crop classes allowed in `app/Config/Robot.php` (`allowedClassMap`). Do not guess classes: use the names emitted by your trained model and real product ids from inventory.
- `workspace` is the normalised camera-frame reachable area (0..1 on both axes) — calibrate it for the physical camera/arm and keep it consistent with `robot.workspace` in the app config.
- `mock_class` is a placeholder in the example; set it to a class you intentionally want to simulate locally.

## Real detection mode

1. Train/obtain a YOLO model whose class names correspond to your actual crop classes.
2. Set `mock_mode: false`, `model_path` (local `.pt` file), `model_confidence` (model pre-filter) and `allowed_classes`.
3. Set `min_confidence` to the safety threshold accepted by `robot.minConfidence` in the app config.
4. Install `requirements.txt` in a Python environment (Python 3.10+). Mock mode and the HTTP bridge use the Python standard library only.
5. Set `camera_snapshot_url` to the ESP32-CAM `/capture` endpoint or send images to `POST /detect`. If the camera fetch fails, the service sends a `camera_connected: false` heartbeat and does not send a pick decision.

## Safety notes

- No decision is delivered if `device_token` is empty (fail closed), if `dry_run` is true, or if the control plane rejects it.
- The service does not clamp or repair invalid angles/detections; it reports the error and leaves the arm idle.
- Low-confidence, unknown-class, non-finite, stale, future-skewed and out-of-workspace detections are rejected locally and again by the PHP control plane.
- The PHP control plane independently enforces class maps, workspace, servo limits, emergency stop, duplicate ids, calibration and dispatch lockout.
- This code has not been tested with a real ESP32-CAM, YOLO model, or robotic arm. Verify end-to-end on hardware with the arm powered down / current-limited first.
