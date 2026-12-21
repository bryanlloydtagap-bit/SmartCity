<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Pages::home');
$routes->get('about', 'Pages::about');
$routes->get('farm-community', 'Pages::farmCommunity');
$routes->get('vegetables', 'Pages::catalog');
$routes->get('my-orders', 'Pages::customerOrders', ['filter' => 'role:resident']);
$routes->get('notifications', 'Pages::notifications', ['filter' => 'role:admin,personnel,resident']);
$routes->match(['get', 'post'], 'login', 'Auth::login');
$routes->match(['get', 'post'], 'register', 'Auth::register');
$routes->post('logout', 'Auth::logout', ['filter' => 'role:admin,personnel,resident']);

$routes->group('', ['filter' => 'role:admin,personnel'], static function (RouteCollection $routes): void {
    $routes->get('dashboard', 'Pages::dashboard');
    $routes->get('crop-vision', 'Pages::cropVision');
    $routes->get('crop-vision/decisions', 'Pages::cropVision/decisions');
    $routes->get('crop-vision/harvest', 'Pages::cropVision/harvest');
});

$routes->group('', ['filter' => 'role:admin'], static function (RouteCollection $routes): void {
    $routes->get('facilities/(:segment)', 'Pages::facility/$1');
    $routes->get('users', 'Pages::users');
    $routes->get('orders', 'Pages::orders');
    $routes->get('inventory', 'Pages::inventory');
    $routes->get('harvesting-reports', 'Pages::harvestReports');
    $routes->get('monthly-report', 'Pages::harvestReports');
    $routes->get('reports', 'Pages::reports');
    $routes->get('settings', 'Pages::settings');
    $routes->get('devices', 'Pages::devices');
});
$routes->get('staff/orders', 'Pages::staffOrders', ['filter' => 'role:personnel']);
$routes->get('staff/inventory', 'Pages::staffInventory', ['filter' => 'role:personnel']);

$routes->group('api', static function (RouteCollection $routes): void {
    $routes->group('', ['filter' => 'role:admin,personnel'], static function (RouteCollection $routes): void {
        $routes->get('state', 'Api::state');
        $routes->post('tick', 'Api::tick');
        $routes->post('harvests', 'Api::recordHarvest');
        $routes->post('robot/emergency-stop', 'Api::robotEmergencyStop');
        $routes->post('robot/simulate', 'Api::robotSimulate');
    });

    $routes->group('', ['filter' => 'role:admin'], static function (RouteCollection $routes): void {
        $routes->post('module/(:segment)/command', 'Api::command/$1');
        $routes->post('settings', 'Api::saveSettings');
        $routes->post('inventory/(:segment)', 'Api::updateInventory/$1');
        $routes->post('products/(:segment)/details', 'Api::updateProductDetails/$1');
        $routes->post('products/(:segment)/archive', 'Api::archiveProduct/$1');
        $routes->post('products', 'Api::createProduct');
        $routes->post('users', 'Api::createUser');
        $routes->post('users/(:segment)/status', 'Api::userStatus/$1');
        $routes->post('robot/reset-stop', 'Api::robotResetStop');
        // Device management
        $routes->post('devices', 'Api::createDevice');
        $routes->post('devices/(:segment)/status', 'Api::deviceStatus/$1');
        $routes->post('devices/(:segment)/rotate-token', 'Api::rotateDeviceToken/$1');
        $routes->post('devices/(:segment)/command', 'Api::deviceCommand/$1');
        $routes->get('devices/(:segment)/readings', 'Api::deviceReadings/$1');
    });

    $routes->group('', ['filter' => 'role:personnel'], static function (RouteCollection $routes): void {
        $routes->post('orders/(:segment)/status', 'Api::orderStatus/$1');
    });

    $routes->group('', ['filter' => 'role:resident'], static function (RouteCollection $routes): void {
        $routes->post('orders', 'Api::placeOrder');
        $routes->post('subscriptions', 'Api::subscription');
    });

    $routes->group('', ['filter' => 'role:admin,personnel,resident'], static function (RouteCollection $routes): void {
        $routes->post('orders/(:segment)/payment', 'Api::orderPayment/$1');
        $routes->post('notifications/(:segment)/read', 'Api::readNotification/$1');
    });
});

// Device/vision endpoints use X-Robot-Token authentication instead of a
// browser session and are excluded from CSRF in Config\Filters.
$routes->group('api/device', static function (RouteCollection $routes): void {
    $routes->post('heartbeat', 'Device::heartbeat');
    $routes->post('decision', 'Device::decision');
    // New IoT device endpoints (X-Device-Token auth)
    $routes->post('telemetry', 'Device::telemetry');
    $routes->get('commands', 'Device::getCommands');
    $routes->post('commands/(:segment)/ack', 'Device::acknowledgeCommand/$1');
});
