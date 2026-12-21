#!/usr/bin/env python3
"""FarmConnect crop vision bridge.

Workflow:
  ESP32-CAM snapshot -> Python YOLO/OpenCV detection -> local validation ->
  POST /api/device/decision on the FarmConnect control plane.

The PHP control plane re-validates every field (allowed class, confidence,
capture freshness, workspace bounds, servo limits, emergency stop, duplicate
decision id) before anything can be sent to the ESP32 robotic arm. This module
therefore never talks to the arm directly and never holds arm credentials.

Modes:
  mock_mode = true   Returns one synthetic detection from config. Useful for
                     integration tests without a camera, model, or hardware.
  mock_mode = false  Fetches a camera snapshot (or accepts an uploaded image)
                     and runs the configured Ultralytics YOLO model on it.

Run:
  python service.py --config config.json
  python service.py --config config.json --once --dry-run

Standard library only for the HTTP server and control-plane delivery. Real
detection requires the optional packages listed in requirements.txt.
"""

from __future__ import annotations

import argparse
import base64
import copy
import json
import logging
import math
import os
import re
import sys
import threading
import time
import urllib.error
import urllib.request
import uuid
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any

LOG = logging.getLogger("vision_service")
ID_PATTERN = re.compile(r"^[A-Za-z0-9._:-]{4,80}$")
CLASS_PATTERN = re.compile(r"^[a-z0-9][a-z0-9_-]{0,39}$")

DEFAULTS: dict[str, Any] = {
    "control_plane_url": "http://localhost:8080",
    "device_token": "",
    "camera_snapshot_url": "",
    "allowed_classes": [],
    "min_confidence": 0.70,
    "max_decision_age_seconds": 10,
    "max_clock_skew_seconds": 2,
    "workspace": {"min_x": 0.0, "max_x": 1.0, "min_y": 0.0, "max_y": 1.0},
    "mock_mode": True,
    "mock_class": "",
    "mock_confidence": 0.90,
    "mock_coordinates": {"x": 0.5, "y": 0.5},
    "model_path": "",
    "model_confidence": 0.25,
    "listen_host": "127.0.0.1",
    "listen_port": 8090,
    "request_timeout_seconds": 5,
    "dry_run": False,
}


def utc_now_iso() -> str:
    return datetime.now(timezone.utc).isoformat(timespec="seconds").replace("+00:00", "Z")


def parse_iso_timestamp(value: str) -> float | None:
    text = str(value or "").strip()
    if not text:
        return None
    if text.endswith("Z"):
        text = text[:-1] + "+00:00"
    try:
        parsed = datetime.fromisoformat(text)
    except ValueError:
        return None
    if parsed.tzinfo is None:
        return None
    return parsed.timestamp()


def load_config(path: str | None) -> dict[str, Any]:
    config = copy.deepcopy(DEFAULTS)
    if path:
        with open(path, "r", encoding="utf-8") as handle:
            loaded = json.load(handle)
        if not isinstance(loaded, dict):
            raise ValueError("Config file must contain a JSON object.")
        config.update(loaded)

    # Environment overrides keep secrets out of version-controlled files.
    env_map = {
        "VISION_CONTROL_PLANE_URL": ("control_plane_url", str),
        "VISION_DEVICE_TOKEN": ("device_token", str),
        "VISION_CAMERA_SNAPSHOT_URL": ("camera_snapshot_url", str),
        "VISION_MODEL_PATH": ("model_path", str),
        "VISION_MOCK_CLASS": ("mock_class", str),
    }
    for env_name, (key, caster) in env_map.items():
        if env_name in os.environ:
            config[key] = caster(os.environ[env_name])
    if "VISION_MOCK_MODE" in os.environ:
        config["mock_mode"] = os.environ["VISION_MOCK_MODE"].strip().lower() in ("1", "true", "yes", "on")
    if "VISION_DRY_RUN" in os.environ:
        config["dry_run"] = os.environ["VISION_DRY_RUN"].strip().lower() in ("1", "true", "yes", "on")

    config["allowed_classes"] = [
        str(item).strip().lower()
        for item in config.get("allowed_classes", [])
        if isinstance(item, str) and str(item).strip()
    ]
    for item in config["allowed_classes"]:
        if not CLASS_PATTERN.match(item):
            raise ValueError(f"allowed_classes contains an invalid detector class name: {item!r}")
    workspace = config.get("workspace") if isinstance(config.get("workspace"), dict) else {}
    try:
        workspace_box = {
            "min_x": float(workspace.get("min_x", 0.0)),
            "max_x": float(workspace.get("max_x", 1.0)),
            "min_y": float(workspace.get("min_y", 0.0)),
            "max_y": float(workspace.get("max_y", 1.0)),
        }
    except (TypeError, ValueError) as error:
        raise ValueError("workspace bounds must be finite numbers.") from error
    if any(isinstance(workspace.get(key), bool) for key in ("min_x", "max_x", "min_y", "max_y")):
        raise ValueError("workspace bounds must be numbers, not booleans.")
    if any(not math.isfinite(value) for value in workspace_box.values()):
        raise ValueError("workspace bounds must be finite numbers.")
    if workspace_box["min_x"] > workspace_box["max_x"] or workspace_box["min_y"] > workspace_box["max_y"]:
        raise ValueError("workspace minimum bounds cannot exceed maximum bounds.")
    config["workspace"] = workspace_box
    for numeric_key in ("min_confidence", "mock_confidence", "model_confidence", "max_decision_age_seconds", "max_clock_skew_seconds", "request_timeout_seconds"):
        raw_value = config.get(numeric_key)
        if isinstance(raw_value, bool) or not isinstance(raw_value, (int, float)) or not math.isfinite(float(raw_value)):
            raise ValueError(f"{numeric_key} must be a finite number.")
    if not 0.0 <= float(config["min_confidence"]) <= 1.0:
        raise ValueError("min_confidence must be between 0 and 1.")
    return config


def validate_decision(config: dict[str, Any], payload: dict[str, Any], now: float | None = None) -> tuple[bool, str | None]:
    """Validate a detection before it leaves the vision service.

    The control plane repeats and extends these checks; this edge validation
    avoids sending obviously unsafe or malformed decisions over the network.
    """
    now = time.time() if now is None else now

    decision_id = str(payload.get("id", "")).strip()
    if not ID_PATTERN.match(decision_id):
        return False, "Decision id must be 4-80 characters of letters, numbers, . _ : -."

    crop_class = str(payload.get("crop_class", "")).strip().lower()
    if not CLASS_PATTERN.match(crop_class):
        return False, "crop_class must be a simple lowercase detector class name."
    allowed = config.get("allowed_classes") or []
    if allowed and crop_class not in allowed:
        return False, f"Crop class '{crop_class}' is not in allowed_classes."

    confidence = payload.get("confidence")
    if isinstance(confidence, bool) or not isinstance(confidence, (int, float)) or not math.isfinite(float(confidence)):
        return False, "confidence must be a finite number between 0 and 1."
    confidence = float(confidence)
    if confidence < 0.0 or confidence > 1.0:
        return False, "confidence must be between 0 and 1."
    min_confidence = float(config.get("min_confidence", 0.70))
    if confidence < min_confidence:
        return False, f"Confidence {confidence:.3f} is below minimum {min_confidence:.3f}."

    captured_ts = parse_iso_timestamp(str(payload.get("captured_at", "")))
    if captured_ts is None:
        return False, "captured_at must be a timezone-aware ISO-8601 timestamp."
    age = now - captured_ts
    max_skew = max(0.0, float(config.get("max_clock_skew_seconds", 2)))
    if age < -max_skew:
        return False, "captured_at is in the future beyond the allowed clock skew."
    if age > max(1.0, float(config.get("max_decision_age_seconds", 10))):
        return False, "Decision is stale; the capture is older than max_decision_age_seconds."

    coordinates = payload.get("coordinates")
    if not isinstance(coordinates, dict):
        return False, "coordinates must contain x and y."
    x, y = coordinates.get("x"), coordinates.get("y")
    if (
        isinstance(x, bool)
        or isinstance(y, bool)
        or not isinstance(x, (int, float))
        or not isinstance(y, (int, float))
        or not math.isfinite(float(x))
        or not math.isfinite(float(y))
    ):
        return False, "coordinates x and y must be finite numeric values."
    workspace = config.get("workspace") or DEFAULTS["workspace"]
    if not (float(workspace.get("min_x", 0.0)) <= float(x) <= float(workspace.get("max_x", 1.0))):
        return False, "Detection x coordinate is outside the configured workspace."
    if not (float(workspace.get("min_y", 0.0)) <= float(y) <= float(workspace.get("max_y", 1.0))):
        return False, "Detection y coordinate is outside the configured workspace."

    return True, None


def build_decision(config: dict[str, Any], crop_class: str, confidence: float, x: float, y: float, captured_at: str | None = None, source: str = "esp32cam") -> dict[str, Any]:
    crop_class = str(crop_class).strip().lower()
    return {
        "id": "vision-" + time.strftime("%Y%m%d%H%M%S", time.gmtime()) + "-" + uuid.uuid4().hex[:8],
        "crop_class": crop_class,
        "confidence": round(float(confidence), 4),
        "captured_at": captured_at or utc_now_iso(),
        "coordinates": {"x": round(float(x), 4), "y": round(float(y), 4)},
        "source": source,
    }


class DetectionError(RuntimeError):
    pass


class MockDetector:
    def __init__(self, config: dict[str, Any]):
        self.config = config

    def detect(self, image_bytes: bytes | None = None) -> dict[str, Any]:
        crop_class = str(self.config.get("mock_class") or "").strip().lower()
        allowed = self.config.get("allowed_classes") or []
        if not crop_class:
            crop_class = allowed[0] if allowed else ""
        if not crop_class:
            raise DetectionError("mock_class is not configured and allowed_classes is empty.")
        if allowed and crop_class not in allowed:
            raise DetectionError(f"mock_class '{crop_class}' is not in allowed_classes.")
        coordinates = self.config.get("mock_coordinates") or {"x": 0.5, "y": 0.5}
        return {
            "crop_class": crop_class,
            "confidence": float(self.config.get("mock_confidence", 0.90)),
            "x": float(coordinates.get("x", 0.5)),
            "y": float(coordinates.get("y", 0.5)),
        }


class YoloDetector:
    """Ultralytics YOLO detector with OpenCV image decoding.

    No crop classes, model paths, or geometry are assumed here: the model
    supplies class names and the configured allowed_classes/workspace filter
    the detections.
    """

    def __init__(self, config: dict[str, Any]):
        model_path = str(config.get("model_path") or "").strip()
        if not model_path:
            raise DetectionError("model_path is required when mock_mode is false.")
        try:
            import cv2  # type: ignore
            import numpy as np  # type: ignore
            from ultralytics import YOLO  # type: ignore
        except Exception as error:  # pragma: no cover - optional hardware deps
            raise DetectionError("Real detection requires ultralytics, opencv-python-headless and numpy.") from error
        self.cv2 = cv2
        self.np = np
        self.model = YOLO(model_path)
        self.allowed_classes = [str(item).lower() for item in config.get("allowed_classes", [])]
        if not self.allowed_classes:
            raise DetectionError("allowed_classes must list the trained detector crop classes in real detection mode.")
        self.min_confidence = float(config.get("min_confidence", 0.70))
        self.model_confidence = float(config.get("model_confidence", 0.25))
        self.workspace = config.get("workspace") or DEFAULTS["workspace"]

    def detect(self, image_bytes: bytes | None = None) -> dict[str, Any]:
        if not image_bytes:
            raise DetectionError("No image supplied to the detector.")
        frame = self.cv2.imdecode(self.np.frombuffer(image_bytes, dtype=self.np.uint8), self.cv2.IMREAD_COLOR)
        if frame is None:
            raise DetectionError("Camera image could not be decoded.")
        height, width = frame.shape[:2]
        if height <= 0 or width <= 0:
            raise DetectionError("Camera image has invalid dimensions.")
        results = self.model.predict(frame, conf=self.model_confidence, verbose=False)
        best: dict[str, Any] | None = None
        for result in results:
            names = getattr(result, "names", {}) or {}
            boxes = getattr(result, "boxes", None)
            if boxes is None:
                continue
            xyxy = boxes.xyxy.cpu().numpy() if hasattr(boxes.xyxy, "cpu") else boxes.xyxy
            confs = boxes.conf.cpu().numpy() if hasattr(boxes.conf, "cpu") else boxes.conf
            classes = boxes.cls.cpu().numpy() if hasattr(boxes.cls, "cpu") else boxes.cls
            for index in range(len(xyxy)):
                class_name = str(names.get(int(classes[index]), "")).strip().lower()
                confidence = float(confs[index])
                if not math.isfinite(confidence):
                    continue
                if self.allowed_classes and class_name not in self.allowed_classes:
                    continue
                if confidence < self.min_confidence:
                    continue
                x1, y1, x2, y2 = [float(value) for value in xyxy[index][:4]]
                x = ((x1 + x2) / 2.0) / width
                y = ((y1 + y2) / 2.0) / height
                if not (math.isfinite(x) and math.isfinite(y)):
                    continue
                if not (float(self.workspace["min_x"]) <= x <= float(self.workspace["max_x"])):
                    continue
                if not (float(self.workspace["min_y"]) <= y <= float(self.workspace["max_y"])):
                    continue
                if best is None or confidence > best["confidence"]:
                    best = {"crop_class": class_name, "confidence": confidence, "x": x, "y": y}
        if best is None:
            raise DetectionError("No allowed crop detection above the confidence threshold inside the workspace.")
        return best


def make_detector(config: dict[str, Any]) -> MockDetector | YoloDetector:
    return MockDetector(config) if bool(config.get("mock_mode", True)) else YoloDetector(config)


def fetch_camera_snapshot(config: dict[str, Any]) -> bytes:
    url = str(config.get("camera_snapshot_url") or "").strip()
    if not re.match(r"^https?://", url, re.IGNORECASE):
        raise DetectionError("camera_snapshot_url is not configured.")
    request = urllib.request.Request(url, method="GET", headers={"Accept": "image/jpeg,image/png,*/*"})
    timeout = max(1.0, float(config.get("request_timeout_seconds", 5)))
    try:
        with urllib.request.urlopen(request, timeout=timeout) as response:
            return response.read()
    except (urllib.error.URLError, TimeoutError, OSError) as error:
        raise DetectionError(f"Unable to capture ESP32-CAM snapshot: {error}") from error


def post_json(config: dict[str, Any], path: str, payload: dict[str, Any]) -> tuple[int, dict[str, Any]]:
    base = str(config.get("control_plane_url") or "").strip().rstrip("/")
    if not re.match(r"^https?://", base, re.IGNORECASE):
        raise DetectionError("control_plane_url is not configured.")
    token = str(config.get("device_token") or "").strip()
    if not token:
        raise DetectionError("device_token is not configured; refusing to send device requests.")
    body = json.dumps(payload, separators=(",", ":")).encode("utf-8")
    request = urllib.request.Request(
        base + path,
        data=body,
        method="POST",
        headers={
            "Content-Type": "application/json",
            "Accept": "application/json",
            "X-Robot-Token": token,
        },
    )
    timeout = max(1.0, float(config.get("request_timeout_seconds", 5)))
    try:
        with urllib.request.urlopen(request, timeout=timeout) as response:
            status = response.getcode()
            raw = response.read().decode("utf-8", errors="replace")
    except urllib.error.HTTPError as error:
        status = error.code
        raw = error.read().decode("utf-8", errors="replace")
    except (urllib.error.URLError, TimeoutError, OSError) as error:
        raise DetectionError(f"Control plane request failed: {error}") from error
    try:
        decoded = json.loads(raw) if raw else {}
    except json.JSONDecodeError:
        decoded = {"raw": raw}
    return status, decoded if isinstance(decoded, dict) else {"data": decoded}


def send_heartbeat(config: dict[str, Any], connected: bool) -> bool:
    if bool(config.get("dry_run", False)):
        return False
    try:
        status, _ = post_json(config, "/api/device/heartbeat", {"camera_connected": connected, "source": "esp32cam"})
        return 200 <= status < 300
    except DetectionError as error:
        LOG.warning("Heartbeat not delivered: %s", error)
        return False


def run_detection_cycle(config: dict[str, Any], detector: MockDetector | YoloDetector, image_bytes: bytes | None = None, dry_run: bool | None = None) -> tuple[int, dict[str, Any]]:
    """Capture/detect -> validate -> deliver. Returns (HTTP-like status, body)."""
    dry_run = bool(config.get("dry_run", False)) if dry_run is None else bool(dry_run)
    try:
        if not bool(config.get("mock_mode", True)) and image_bytes is None:
            try:
                image_bytes = fetch_camera_snapshot(config)
            except DetectionError:
                send_heartbeat(config, False)
                raise
        captured_at = utc_now_iso()
        raw = detector.detect(image_bytes)
        if not bool(config.get("mock_mode", True)):
            send_heartbeat(config, True)
        decision = build_decision(
            config,
            raw["crop_class"],
            raw["confidence"],
            raw["x"],
            raw["y"],
            captured_at=captured_at,
            source="mock" if bool(config.get("mock_mode", True)) else "esp32cam",
        )
    except DetectionError as error:
        LOG.warning("Detection rejected: %s", error)
        return 422, {"ok": False, "error": str(error)}

    # Validate immediately before delivery so the freshness check is meaningful.
    valid, error = validate_decision(config, decision)
    if not valid:
        LOG.warning("Decision rejected locally: %s", error)
        return 422, {"ok": False, "error": error, "decision": decision}

    if dry_run:
        return 200, {"ok": True, "dry_run": True, "decision": decision}

    try:
        status, response = post_json(config, "/api/device/decision", decision)
    except DetectionError as error:
        return 503, {"ok": False, "error": str(error), "decision": decision}

    if 200 <= status < 300:
        return 200, {"ok": True, "decision": decision, "control_plane": response}
    return (status if 400 <= status < 600 else 502), {
        "ok": False,
        "error": response.get("error") if isinstance(response, dict) else f"Control plane returned HTTP {status}.",
        "decision": decision,
        "control_plane": response,
    }


def load_uploaded_image(headers: Any, body: bytes) -> tuple[bytes | None, str | None]:
    content_type = str(headers.get("Content-Type", "")).split(";")[0].strip().lower()
    if not body:
        return None, None
    if content_type.startswith("image/"):
        if len(body) > 8 * 1024 * 1024:
            return None, "Image upload is too large."
        return body, None
    try:
        payload = json.loads(body.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError):
        return None, "Request body must be JSON or image bytes."
    if not isinstance(payload, dict):
        return None, "Request body must be a JSON object."
    encoded = payload.get("image_base64")
    if not isinstance(encoded, str) or not encoded.strip():
        return None, None
    if len(encoded) > 12 * 1024 * 1024:
        return None, "Image payload is too large."
    if "," in encoded and encoded.strip().startswith("data:"):
        encoded = encoded.split(",", 1)[1]
    try:
        return base64.b64decode(encoded, validate=True), None
    except (ValueError, TypeError):
        return None, "image_base64 is not valid base64."
    except Exception:
        return None, "image_base64 could not be decoded."


class VisionHandler(BaseHTTPRequestHandler):
    server_version = "FarmConnectVision/1.0"
    config: dict[str, Any] = {}
    detector: MockDetector | YoloDetector | None = None
    cycle_lock = threading.Lock()

    def log_message(self, format: str, *args: Any) -> None:  # noqa: A002
        LOG.info("%s - %s", self.address_string(), format % args)

    def send_json(self, status: int, payload: dict[str, Any]) -> None:
        encoded = json.dumps(payload, separators=(",", ":")).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(encoded)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(encoded)

    def do_GET(self) -> None:  # noqa: N802
        if self.path.split("?", 1)[0] == "/health":
            config = self.config
            self.send_json(200, {
                "ok": True,
                "mock_mode": bool(config.get("mock_mode", True)),
                "allowed_classes": list(config.get("allowed_classes") or []),
                "min_confidence": float(config.get("min_confidence", 0.70)),
                "control_plane_configured": bool(str(config.get("control_plane_url") or "").strip()),
                "device_token_configured": bool(str(config.get("device_token") or "").strip()),
                "camera_snapshot_configured": bool(str(config.get("camera_snapshot_url") or "").strip()),
            })
            return
        self.send_json(404, {"ok": False, "error": "Not found."})

    def do_POST(self) -> None:  # noqa: N802
        path = self.path.split("?", 1)[0]
        try:
            length = int(self.headers.get("Content-Length", "0") or 0)
        except ValueError:
            self.send_json(400, {"ok": False, "error": "Invalid Content-Length."})
            return
        if length < 0 or length > 12 * 1024 * 1024:
            self.send_json(413, {"ok": False, "error": "Request body is too large."})
            return
        body = self.rfile.read(length) if length > 0 else b""

        if path == "/detect":
            image_bytes, error = load_uploaded_image(self.headers, body)
            if error:
                self.send_json(400, {"ok": False, "error": error})
                return
            if self.detector is None:
                self.send_json(503, {"ok": False, "error": "Detector is not initialised."})
                return
            # Serialise detection cycles: the camera and model are shared
            # resources and commands should be processed one at a time.
            with self.cycle_lock:
                status, response = run_detection_cycle(self.config, self.detector, image_bytes)
            self.send_json(status, response)
            return

        if path == "/heartbeat":
            try:
                payload = json.loads(body.decode("utf-8")) if body else {}
            except (UnicodeDecodeError, json.JSONDecodeError):
                payload = {}
            connected = bool(payload.get("camera_connected", True)) if isinstance(payload, dict) else True
            delivered = send_heartbeat(self.config, connected)
            self.send_json(200, {"ok": True, "heartbeat_delivered": delivered, "camera_connected": connected})
            return

        self.send_json(404, {"ok": False, "error": "Not found."})


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="FarmConnect ESP32-CAM -> Python vision -> control plane bridge.")
    parser.add_argument("--config", default=None, help="Path to JSON config (see config.example.json).")
    parser.add_argument("--once", action="store_true", help="Run one detection cycle and exit instead of serving HTTP.")
    parser.add_argument("--dry-run", action="store_true", help="Validate and print a decision without sending it to the control plane.")
    parser.add_argument("--listen-host", default=None, help="Override listen_host.")
    parser.add_argument("--listen-port", type=int, default=None, help="Override listen_port.")
    parser.add_argument("--verbose", action="store_true", help="Enable debug logging.")
    args = parser.parse_args(argv)

    logging.basicConfig(level=logging.DEBUG if args.verbose else logging.INFO, format="%(asctime)s %(levelname)s %(name)s: %(message)s")
    config = load_config(args.config)
    if args.listen_host:
        config["listen_host"] = args.listen_host
    if args.listen_port:
        config["listen_port"] = args.listen_port
    if args.dry_run:
        config["dry_run"] = True

    if config.get("allowed_classes") == [] and not config.get("mock_mode", True):
        LOG.error("allowed_classes must list the trained detector crop classes before running real detection.")
        return 2

    try:
        detector = make_detector(config)
    except DetectionError as error:
        LOG.error("Detector not available: %s", error)
        return 2

    if args.once:
        status, response = run_detection_cycle(config, detector)
        print(json.dumps({"status": status, **response}, indent=2))
        return 0 if 200 <= status < 300 else 1

    VisionHandler.config = config
    VisionHandler.detector = detector
    server = ThreadingHTTPServer((str(config.get("listen_host", "127.0.0.1")), int(config.get("listen_port", 8090))), VisionHandler)
    LOG.info("Vision service listening on http://%s:%s (mock_mode=%s, dry_run=%s)", config["listen_host"], config["listen_port"], config.get("mock_mode"), config.get("dry_run"))
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        LOG.info("Shutting down vision service.")
    finally:
        server.server_close()
    return 0


if __name__ == "__main__":
    sys.exit(main())
