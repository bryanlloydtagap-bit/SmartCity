import unittest
from datetime import datetime, timedelta, timezone

import service


def base_config():
    return service.load_config(None) | {
        "allowed_classes": ["crop_a", "crop_b"],
        "min_confidence": 0.7,
        "max_decision_age_seconds": 10,
        "max_clock_skew_seconds": 2,
        "workspace": {"min_x": 0.1, "max_x": 0.9, "min_y": 0.1, "max_y": 0.9},
        "mock_mode": True,
        "mock_class": "crop_a",
        "mock_confidence": 0.91,
        "mock_coordinates": {"x": 0.5, "y": 0.5},
        "device_token": "",
    }


class DetectionValidationTests(unittest.TestCase):
    def test_mock_detection_dry_run_is_valid(self):
        config = base_config()
        detector = service.make_detector(config)
        status, body = service.run_detection_cycle(config, detector, dry_run=True)
        self.assertEqual(status, 200)
        self.assertTrue(body["dry_run"])
        self.assertEqual(body["decision"]["crop_class"], "crop_a")
        self.assertTrue(body["decision"]["id"].startswith("vision-"))

    def test_low_confidence_is_rejected_locally(self):
        config = base_config()
        config["mock_confidence"] = 0.4
        detector = service.make_detector(config)
        status, body = service.run_detection_cycle(config, detector, dry_run=True)
        self.assertEqual(status, 422)
        self.assertIn("below minimum", body["error"])

    def test_unknown_class_is_rejected_local(self):
        config = base_config()
        payload = service.build_decision(config, "unknown_crop", 0.95, 0.5, 0.5)
        valid, error = service.validate_decision(config, payload)
        self.assertFalse(valid)
        self.assertIn("allowed_classes", error)

    def test_outside_workspace_is_rejected(self):
        config = base_config()
        config["mock_coordinates"] = {"x": 0.98, "y": 0.5}
        detector = service.make_detector(config)
        status, body = service.run_detection_cycle(config, detector, dry_run=True)
        self.assertEqual(status, 422)
        self.assertIn("workspace", body["error"])

    def test_stale_capture_is_rejected(self):
        config = base_config()
        stale = (datetime.now(timezone.utc) - timedelta(seconds=30)).isoformat().replace("+00:00", "Z")
        payload = service.build_decision(config, "crop_a", 0.9, 0.5, 0.5, captured_at=stale)
        valid, error = service.validate_decision(config, payload)
        self.assertFalse(valid)
        self.assertIn("stale", error)

    def test_future_capture_beyond_skew_is_rejected(self):
        config = base_config()
        future = (datetime.now(timezone.utc) + timedelta(seconds=10)).isoformat().replace("+00:00", "Z")
        payload = service.build_decision(config, "crop_a", 0.9, 0.5, 0.5, captured_at=future)
        valid, error = service.validate_decision(config, payload)
        self.assertFalse(valid)
        self.assertIn("future", error)

    def test_missing_token_fails_closed_when_delivering(self):
        config = base_config()
        detector = service.make_detector(config)
        status, body = service.run_detection_cycle(config, detector, dry_run=False)
        self.assertEqual(status, 503)
        self.assertIn("device_token", body["error"])

    def test_non_finite_and_bool_values_rejected(self):
        config = base_config()
        payload = service.build_decision(config, "crop_a", 0.9, 0.5, 0.5)
        payload["coordinates"] = {"x": True, "y": 0.5}
        valid, _ = service.validate_decision(config, payload)
        self.assertFalse(valid)
        payload["coordinates"] = {"x": float("nan"), "y": 0.5}
        valid, _ = service.validate_decision(config, payload)
        self.assertFalse(valid)
        payload["coordinates"] = {"x": 0.5, "y": 0.5}
        payload["confidence"] = float("nan")
        valid, _ = service.validate_decision(config, payload)
        self.assertFalse(valid)
        payload["confidence"] = float("inf")
        valid, _ = service.validate_decision(config, payload)
        self.assertFalse(valid)


if __name__ == "__main__":
    unittest.main()
