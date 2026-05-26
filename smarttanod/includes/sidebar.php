<?php
/**
 * SmartTanod - Sidebar Navigation
 */
$currentPage = basename($_SERVER['PHP_SELF'], '.php');
$currentDir = basename(dirname($_SERVER['PHP_SELF']));

// Barangay logo path for display
$brgyLogoUrl = '';
if (!empty($_SESSION['barangay_logo'])) {
    $brgyLogoUrl = APP_URL . '/uploads/logos/' . $_SESSION['barangay_logo'];
}
?>
<div class="flex min-h-screen">
    <!-- Sidebar -->
    <aside id="sidebar" class="w-64 bg-white border-r border-gray-200 fixed h-full z-[1000] transition-transform duration-300 lg:translate-x-0 -translate-x-full">
        <!-- Logo -->
        <div class="flex items-center gap-3 px-6 py-5 border-b border-gray-200">
            <?php if ($brgyLogoUrl): ?>
            <img src="<?= h($brgyLogoUrl) ?>" alt="Barangay Logo" class="w-10 h-10 rounded-xl object-cover shadow-md border border-gray-200">
            <?php else: ?>
            <img src="<?= APP_URL ?>/uploads/logos/smarttanod_logo.jpg" alt="SmartTanod Logo" class="w-10 h-10 rounded-xl object-cover shadow-md border border-gray-200">
            <?php endif; ?>
            <div>
                <h1 class="text-lg font-bold text-dark-900">SmartTanod</h1>
                <p class="text-xs text-dark-400"><?= !empty($_SESSION['barangay_name']) ? h($_SESSION['barangay_name']) : 'Incident Monitor' ?></p>
            </div>
        </div>

        <!-- Navigation -->
        <nav class="mt-4 px-3">
            <div class="mb-3 px-3">
                <p class="text-xs font-semibold text-dark-400 uppercase tracking-wider" data-i18n="nav.main_menu">Main Menu</p>
            </div>

            <a href="<?= APP_URL ?>/dashboard.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentPage === 'dashboard' ? 'active' : '' ?>" data-i18n="nav.dashboard">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"></path></svg>
                Dashboard
            </a>

            <a href="<?= APP_URL ?>/incidents/index.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'incidents' ? 'active' : '' ?>" data-i18n="nav.blotter_incident">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"></path></svg>
                Blotter & Incident
            </a>

            <a href="<?= APP_URL ?>/patrols/index.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'patrols' ? 'active' : '' ?>" data-i18n="nav.patrols">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                Patrols
            </a>

            <?php if (!isAdmin()): ?>
            <a href="<?= APP_URL ?>/tanods/manage.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'tanods' ? 'active' : '' ?>" data-i18n="nav.tanods">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                Tanods
            </a>
            <?php endif; ?>

            <a href="<?= APP_URL ?>/evidence/index.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'evidence' ? 'active' : '' ?>" data-i18n="nav.evidence">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"></path></svg>
                Evidence
            </a>

            <a href="<?= APP_URL ?>/reports/index.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'reports' ? 'active' : '' ?>" data-i18n="nav.reports">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path></svg>
                Reports
            </a>

            <?php if (isAdminLevel()): ?>
            <div class="mt-5 mb-3 px-3">
                <p class="text-xs font-semibold text-dark-400 uppercase tracking-wider" data-i18n="nav.management">Management</p>
            </div>

            <a href="<?= APP_URL ?>/tanods/index.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'tanods' ? 'active' : '' ?>" data-i18n="nav.tanods">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                Tanods
            </a>

            <a href="<?= APP_URL ?>/settings/index.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'settings' ? 'active' : '' ?>" data-i18n="nav.settings">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.066 2.573c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.573 1.066c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.066-2.573c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                Settings
            </a>

            <?php
            // Count pending approval requests for badge
            $pendingCount = 0;
            try {
                if (isSuperAdmin()) {
                    $pendingCount = (int)$pdo->query("SELECT COUNT(*) FROM approval_requests WHERE status = 'pending'")->fetchColumn();
                } elseif (isBarangayAdmin() && !empty($_SESSION['barangay_id'])) {
                    $pcStmt = $pdo->prepare("SELECT COUNT(*) FROM approval_requests WHERE status = 'pending' AND barangay_id = ?");
                    $pcStmt->execute([$_SESSION['barangay_id']]);
                    $pendingCount = (int)$pcStmt->fetchColumn();
                }
            } catch (Exception $e) {}
            ?>
            <a href="<?= APP_URL ?>/approvals/index.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'approvals' ? 'active' : '' ?>" data-i18n="nav.approvals">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                Approvals
                <?php if ($pendingCount > 0): ?>
                <span class="ml-auto inline-flex items-center justify-center w-5 h-5 text-[10px] font-bold text-white bg-red-500 rounded-full"><?= $pendingCount ?></span>
                <?php endif; ?>
            </a>

            <?php if (isSuperAdmin()): ?>
            <a href="<?= APP_URL ?>/users/index.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'users' ? 'active' : '' ?>" data-i18n="nav.users">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path></svg>
                Users
            </a>
            <?php elseif (isBarangayAdmin()): ?>
            <a href="<?= APP_URL ?>/barangay_users/index.php" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-dark-600 mb-1 <?= $currentDir === 'barangay_users' ? 'active' : '' ?>" data-i18n="nav.users">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path></svg>
                Users
            </a>
            <?php endif; ?>
            <?php endif; ?>
        </nav>

        <!-- Language Toggle -->
        <div class="absolute bottom-[72px] left-0 right-0 px-4 py-2 border-t border-gray-100">
            <button id="langToggleBtn" onclick="SmartTanodI18n.toggle()" class="w-full flex items-center justify-between gap-2 px-3 py-2 rounded-lg bg-gray-100 hover:bg-gray-200 transition-colors cursor-pointer" title="Switch Language">
                <div class="flex items-center gap-2">
                    <svg class="w-4 h-4 text-dark-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5h12M9 3v2m1.048 9.5A18.022 18.022 0 016.412 9m6.088 9h7M11 21l5-10 5 10M12.751 5C11.783 10.77 8.07 15.61 3 18.129"></path></svg>
                    <span class="text-xs text-dark-500 lang-en">EN</span>
                </div>
                <div class="relative w-10 h-5 bg-gray-300 rounded-full transition-colors">
                    <div class="lang-dot absolute top-0.5 left-0.5 w-4 h-4 bg-white rounded-full shadow-sm transition-transform duration-200"></div>
                </div>
                <span class="text-xs text-dark-500 lang-tl">TL</span>
            </button>
        </div>

        <!-- User Info -->
        <div class="absolute bottom-0 left-0 right-0 p-4 border-t border-gray-200 bg-gray-50">
            <div class="flex items-center gap-3">
                <?php if ($brgyLogoUrl): ?>
                <img src="<?= h($brgyLogoUrl) ?>" alt="Logo" class="w-9 h-9 rounded-full object-cover border border-gray-200">
                <?php else: ?>
                <img src="<?= APP_URL ?>/uploads/logos/smarttanod_logo.jpg" alt="SmartTanod" class="w-9 h-9 rounded-full object-cover border border-gray-200">
                <?php endif; ?>
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-medium text-dark-800 truncate"><?= h($_SESSION['name'] ?? 'User') ?></p>
                    <p class="text-xs text-dark-400"><?php
                        $roleDisplay = $_SESSION['role'] ?? 'clerk';
                        if ($roleDisplay === 'super_admin') echo 'Super Admin';
                        elseif ($roleDisplay === 'barangay_admin') echo 'Barangay Admin';
                        else echo 'Clerk';
                    ?></p>
                    <?php if (!empty($_SESSION['barangay_name'])): ?>
                    <p class="text-xs text-blue-500 truncate"><?= h($_SESSION['barangay_name']) ?></p>
                    <?php endif; ?>
                </div>
                <a href="<?= APP_URL ?>/auth/logout.php" class="p-1.5 text-dark-400 hover:text-red-500 hover:bg-red-50 rounded-lg transition-colors" title="Logout">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path></svg>
                </a>
            </div>
        </div>
    </aside>

    <!-- Mobile Overlay -->
    <div id="sidebarOverlay" class="fixed inset-0 bg-black bg-opacity-50 z-[999] hidden lg:hidden" onclick="toggleSidebar()"></div>

    <!-- Main Content -->
    <main class="flex-1 lg:ml-64 min-h-screen">
        <!-- Top Bar -->
        <header class="bg-white border-b border-gray-200 px-6 py-3 flex items-center justify-between sticky top-0 z-[998]">
            <div class="flex items-center gap-4">
                <button onclick="toggleSidebar()" class="lg:hidden p-2 text-dark-500 hover:bg-gray-100 rounded-lg">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
                </button>
                <?php if ($brgyLogoUrl): ?>
                <img src="<?= h($brgyLogoUrl) ?>" alt="Logo" class="w-8 h-8 rounded-lg object-cover border border-gray-200 hidden sm:block">
                <?php endif; ?>
                <h2 class="text-lg font-semibold text-dark-800"><?= h($pageTitle ?? 'Dashboard') ?></h2>
            </div>
            <div class="flex items-center gap-3">
                <div class="flex items-center gap-2 text-sm text-dark-400">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <span id="realTimeClock"><?= date('M d, Y · g:i:s A') ?></span>
                </div>
            </div>
        </header>

        <!-- Flash Messages -->
        <?php $flash = getFlash(); if ($flash): ?>
        <div class="mx-6 mt-4 fade-in">
            <div class="px-4 py-3 rounded-lg text-sm <?= $flash['type'] === 'success' ? 'bg-green-50 text-green-700 border border-green-200' : 'bg-red-50 text-red-700 border border-red-200' ?>">
                <?= h($flash['message']) ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Page Content -->
        <div class="p-6 fade-in">
