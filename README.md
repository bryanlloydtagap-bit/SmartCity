# FarmConnect, Smart Crop Harvest Readiness

A local CodeIgniter 4 prototype for farm monitoring, crop readiness, produce inventory, and customer orders or reservations.

## Run on this PC

1. Open this project folder in VS Code.
2. Choose **Terminal → Run Task → FarmConnect: serve**.
3. Open `http://localhost:8080` in a browser.

The project uses the PHP installation bundled with XAMPP. Composer dependencies are included in `vendor`.

## User roles and demo accounts

| Role | Username | Password |
| --- | --- | --- |
| Admin | `admin` | `admin123` |
| Farmer/Staff | `staff` | `staff123` |
| Customer | `resident` | `resident123` |

## Page and asset structure

- `app/Views/admin/` contains Admin pages, one PHP file per page.
- `app/Views/farmer-staff/` contains Farmer/Staff pages, one PHP file per page.
- `app/Views/customer/` contains Customer and public pages, one PHP file per page.
- `public/assets/admin/`, `public/assets/farmer-staff/`, and `public/assets/customer/` contain each role's separate CSS and JavaScript files. Authentication styles and scripts are separate files in `public/assets/customer/`.
- Shared layouts and navigation are in `app/Views/layouts/` and `app/Views/partials/`. `public/assets/farm-connect.js` contains interactions shared by the role pages.

## Farm applications

- Smart irrigation with soil moisture readings, pump thresholds, manual controls, and estimated water use.
- Soil and environmental monitoring with temperature and humidity readings.
- Smart water resource management with water-level monitoring, alerts, thresholds, and pump response.
- Farm waste management with fill-level alerts, staff assignments, and task status updates.
- Greenhouse monitoring with temperature, humidity, light, and fan response.
- Smart crop harvest readiness with maturity estimates, confirmed harvest records, inventory updates, and monthly reports grouped by Farmer/Staff member and vegetable.
- Customer produce catalog with stock availability, orders, reservations, and availability alerts.

## Local data and devices

Shared farm records and demo accounts are stored in the local MySQL database `smartcity_db`. The authoritative 12-table schema is `app/Database/Schema/smartcity_db.sql`; the database state store uses that file to initialize an empty database. The activity feed and notifications are kept in the app's writable state files rather than database tables. Passwords are hashed. The ESP32-CAM, optional RGB color sensor, other sensors, pumps, fan, and external notification services are not connected in this local prototype. Camera estimates and device readings are simulated. Harvest records update inventory, and customer orders reserve stock until staff completes or cancels them.

The demo accounts are for local development only. Do not expose this app to the internet with these credentials.
