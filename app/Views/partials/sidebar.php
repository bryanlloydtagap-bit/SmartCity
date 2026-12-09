<aside class="sidebar">
    <a class="brand" href="/dashboard"><span class="brand-mark">SF</span><span>Farm<span class="brand-light">Connect</span><small>FARM COMMUNITY SYSTEM</small></span></a>
    <div class="nav-label">WORKSPACE</div>
    <nav class="side-nav">
        <a href="/dashboard" class="<?= uri_string() === 'dashboard' ? 'active' : '' ?>"><span>⌂</span>Overview</a>
        <?php if (session('role') === 'admin'): ?>
            <div class="nav-label">FARM APPLICATIONS</div>
            <a href="/facilities/smart-irrigation"><span>⌁</span>Smart irrigation</a>
            <a href="/facilities/soil-environment"><span>◉</span>Soil & environment</a>
            <a href="/facilities/water-resource"><span>≈</span>Water resources</a>
            <a href="/facilities/farm-waste"><span>♧</span>Farm waste</a>
            <a href="/facilities/greenhouse"><span>♧</span>Greenhouse</a>
            <a href="/crop-harvest"><span>◉</span>Crop harvest readiness</a>
            <a href="/inventory"><span>▤</span>Vegetable inventory</a>
            <a href="/orders"><span>▣</span>Customer orders</a>
        <?php else: ?>
            <div class="nav-label">ASSIGNED</div>
            <a href="/farm-waste#tasks"><span>♧</span>Farm waste tasks</a>
            <a href="/crop-harvest"><span>◉</span>Harvest readiness</a>
            <a href="/staff/inventory"><span>▤</span>Vegetable inventory</a>
            <a href="/staff/orders"><span>▣</span>Process orders</a>
        <?php endif ?>
        <?php if (session('role') === 'admin'): ?>
            <div class="nav-label">FARM ACTIVITY</div>
            <a href="/users"><span>♙</span>User management</a>
            <a href="/harvesting-reports"><span>▤</span>Monthly harvest reports</a>
            <a href="/settings"><span>⚙</span>Settings</a>
        <?php endif ?>
    </nav>
    <div class="sidebar-bottom"><div class="live-dot"></div><span>Simulation online</span><small>LOCAL DEMO MODE</small></div>
</aside>
