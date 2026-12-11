<?php

namespace App\Controllers;

use App\Services\NotificationService;
use App\Services\FarmProductService;
use App\Services\SimulationService;
use App\Services\UserService;

final class Pages extends BaseController
{
    private const FACILITIES = [
        'smart-irrigation' => ['irrigation', 'Smart Irrigation'],
        'soil-environment' => ['environment', 'Soil and Environmental Monitoring'],
        'water-resource' => ['flood', 'Smart Water Resource Management'],
        'farm-waste' => ['waste', 'Farm Waste Management'],
        'greenhouse' => ['greenhouse', 'Smart Greenhouse Monitoring'],
    ];

    public function home() {
        $alerts = (new NotificationService())->publicAlerts();
        // Guest visits root '/' -> show original landing page
        if (! session('role')) {
            return view('customer/landing', ['alerts' => $alerts]);
        }
        // Logged-in customer visits root '/' -> show shopping home page
        $service = new FarmProductService();
        $products = $service->all();
        $month = date('Y-m');
        $orders = array_values(array_filter($service->orders(), static fn ($order): bool => substr($order['placed_at'], 0, 7) === $month && $order['status'] === 'Completed'));
        $sales = [];
        foreach ($orders as $order) {
            $key = $order['product_id'] . '|' . $order['unit_price'];
            $sales[$key] ??= ['product_id' => $order['product_id'], 'product_name' => $order['product_name'], 'unit' => $order['unit'], 'unit_price' => $order['unit_price'], 'quantity' => 0, 'total' => 0.0];
            $sales[$key]['quantity'] += (int) $order['quantity'];
            $sales[$key]['total'] += (float) $order['total'];
        }
        if ($sales === []) {
            $sales = [
                ['product_id' => 'tomato', 'product_name' => 'Tomato', 'unit' => 'kg', 'unit_price' => 4.50, 'quantity' => 12, 'total' => 54.00],
                ['product_id' => 'pechay', 'product_name' => 'Pechay', 'unit' => 'kg', 'unit_price' => 3.00, 'quantity' => 8, 'total' => 24.00],
                ['product_id' => 'eggplant', 'product_name' => 'Eggplant', 'unit' => 'kg', 'unit_price' => 5.00, 'quantity' => 5, 'total' => 25.00],
            ];
        }
        usort($sales, static fn ($a, $b) => $b['quantity'] <=> $a['quantity']);
        $top3 = array_slice($sales, 0, 3);
        return view('customer/home', ['alerts' => $alerts, 'products' => $products, 'top3' => $top3]);
    }
    public function about() { return view('customer/about'); }
    public function farmCommunity() { return redirect()->to('/vegetables'); }

    public function dashboard()
    {
        $role = (string) session('role');
        $state = (new SimulationService())->state();
        unset($state['users']);
        return view(($role === 'personnel' ? 'farmer-staff' : 'admin') . '/overview', ['role' => $role, 'state' => $state]);
    }

    public function personnelWaste()
    {
        $state = (new SimulationService())->state();
        $id = (string) session('userId');
        $state['waste']['bins'] = array_filter($state['waste']['bins'], static fn ($bin): bool => $bin['assigned_to'] === $id);
        $state = ['waste' => $state['waste'], 'notifications' => array_values(array_filter($state['notifications'], static fn ($item): bool => in_array($item['category'], ['Farm Waste', 'Waste'], true))), 'activity' => array_values(array_filter($state['activity'], static fn ($event): bool => $event['category'] === 'waste'))];
        return view('farmer-staff/farm-waste', ['role' => 'personnel', 'state' => $state]);
    }

    public function facility(string $module)
    {
        if (! isset(self::FACILITIES[$module])) return $this->response->setStatusCode(404)->setBody('Farm application not found.');
        [$stateKey, $title] = self::FACILITIES[$module];
        $state = (new SimulationService())->state();
        unset($state['users']);
        $page = $module;
        $folder = session('role') === 'personnel' ? 'farmer-staff' : 'admin';
        return view($folder . '/' . $page, ['module' => $stateKey, 'title' => $title, 'state' => $state[$stateKey] ?? [], 'users' => (new UserService())->all()]);
    }

    /** The notifications page was replaced by the top-bar bell; keep old links/bookmarks working. */
    public function notifications()
    {
        $state = (new SimulationService())->state();
        $notifications = session('role') === 'resident' ? (new NotificationService())->forCustomer((string) session('userId')) : $state['notifications'];
        $folder = match (session('role')) { 'admin' => 'admin', 'personnel' => 'farmer-staff', default => 'customer' };
        return view($folder . '/notifications', ['notifications' => $notifications]);
    }

    public function users()
    {
        $users = (new UserService())->all() ?: [];
        $staff = array_filter($users, static fn ($u): bool => $u['role'] !== 'resident');
        $customers = array_filter($users, static fn ($u): bool => $u['role'] === 'resident');
        return view('admin/users', ['staff' => $staff, 'customers' => $customers]);
    }

    public function reports()
    {
        return redirect()->to('/monthly-report');
    }

    public function settings()
    {
        $state = (new SimulationService())->state(); unset($state['users']);
        return view('admin/settings', ['state' => $state]);
    }

    public function catalog()
    {
        return view('customer/vegetables', ['products' => (new FarmProductService())->all(), 'watched' => (new FarmProductService())->watched((string) session('userId'))]);
    }

    public function customerOrders()
    {
        return view('customer/orders', ['orders' => (new FarmProductService())->orders((string) session('userId'))]);
    }

    public function orders()
    {
        return view('admin/orders', ['orders' => (new FarmProductService())->orders()]);
    }

    public function staffOrders()
    {
        return view('farmer-staff/orders', ['orders' => (new FarmProductService())->orders()]);
    }

    public function inventory()
    {
        return view('admin/inventory', ['products' => (new FarmProductService())->all()]);
    }

    public function staffInventory()
    {
        return view('farmer-staff/inventory', ['products' => (new FarmProductService())->all()]);
    }

    public function cropHarvest()
    {
        $state = (new SimulationService())->state();
        $folder = session('role') === 'personnel' ? 'farmer-staff' : 'admin';
        return view($folder . '/crop-harvest', ['state' => $state['crop_harvest'], 'products' => array_values($state['products'])]);
    }

    public function harvestReports()
    {
        $month = (string) ($this->request->getGet('month') ?? date('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
        $report = (new FarmProductService())->monthlyReport($month);
        return view('admin/reports', ['month' => $month, 'report' => $report]);
    }
}
