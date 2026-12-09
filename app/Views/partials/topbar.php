<header class="topbar">
    <div class="topbar-left"><button class="menu-toggle" type="button" aria-label="Toggle navigation">☰</button><span class="eyebrow">SUSTAINABLE FARM COMMUNITY</span></div>
    <div class="topbar-right"><span class="sim-badge"><i></i> SIMULATED FARM DATA</span><a class="icon-link" href="/notifications" aria-label="Notifications">◌</a><div class="user-chip"><span class="avatar"><?= esc(strtoupper(substr((string) session('user'), 0, 1))) ?></span><span><?= esc(session('user')) ?><small><?= esc(['admin' => 'Admin', 'personnel' => 'Farmer/Staff', 'resident' => 'Customer'][session('role')] ?? 'Customer') ?></small></span></div><form method="post" action="/logout" class="m-0"><?= csrf_field() ?><button class="btn btn-sm btn-quiet">Log out</button></form></div>
</header>
