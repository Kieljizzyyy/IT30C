<?php
// ==========================================================
// AGRICOOP - ADMIN DASHBOARD
// Matching the AgriCoop Member Dashboard Design
// Database: agri_rental_v2 (users / equipment / rentals / rental_items)
// ==========================================================
require_once __DIR__ . '/auth.php';
require_role('admin');

$user_id   = (int)($_SESSION['user_id'] ?? 0);
$adminName = $_SESSION['name'] ?? 'Administrator';

/** Run a "SELECT COUNT(*)" style query and return the integer. */
function scalar_int(mysqli $conn, string $sql): int {
    $row = $conn->query($sql)->fetch_row();
    return (int)($row[0] ?? 0);
}

// ==========================================================
// HELPER FUNCTIONS
// ==========================================================
function admin_e($value): string {
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function admin_date($date): string {
    if (empty($date)) {
        return '—';
    }

    $timestamp = strtotime($date);

    return $timestamp
        ? date('M j, Y', $timestamp)
        : '—';
}

function admin_badge(string $status): string {

    $map = [
        'pending' => [
            'Pending',
            'bg-secondary-fixed text-on-secondary-fixed',
            'bg-secondary'
        ],

        'approved' => [
            'Approved',
            'bg-primary-fixed text-on-primary-fixed',
            'bg-primary'
        ],

        'issued' => [
            'Checked Out',
            'bg-secondary-fixed text-on-secondary-fixed',
            'bg-secondary'
        ],

        'returned' => [
            'Returned',
            'bg-surface-container text-primary border border-outline-variant',
            'bg-primary-container'
        ],

        'rejected' => [
            'Rejected',
            'bg-error-container text-on-error-container',
            'bg-error'
        ],

        'cancelled' => [
            'Cancelled',
            'bg-surface-container text-on-surface-variant border border-outline-variant',
            'bg-outline'
        ],
    ];

    $data = $map[$status] ?? [
        ucfirst($status),
        'bg-surface-container text-on-surface-variant border border-outline-variant',
        'bg-outline'
    ];

    [$label, $classes, $dot] = $data;

    return '<span class="px-3 py-1 rounded-full ' . $classes .
        ' text-xs font-medium inline-flex items-center gap-1.5 whitespace-nowrap">' .
        '<span class="w-1.5 h-1.5 rounded-full ' . $dot . '"></span>' .
        admin_e($label) .
        '</span>';
}

// ==========================================================
// CSRF + NOTIFICATIONS
// ==========================================================
$csrfToken = csrf_token();

$successMessage = '';
$errorMessage = '';

// ==========================================================
// HANDLE APPROVAL / REJECTION ACTIONS
// ==========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';
    $rentalRef = trim($_POST['rental_ref'] ?? '');
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {

        $errorMessage = "Invalid request. Please refresh the page and try again.";

    } elseif (!in_array($action, ['approve', 'reject'], true) || $rentalRef === '') {

        $errorMessage = "Invalid reservation action.";

    } else {

        $newStatus = ($action === 'approve') ? 'approved' : 'rejected';

        try {
            $conn->begin_transaction();

            // Only pending reservations can be processed.
            $stmtUpdate = $conn->prepare("
                UPDATE rentals
                SET rental_status = ?,
                    approved_by = ?
                WHERE rental_ref = ?
                  AND rental_status = 'pending'
            ");
            $stmtUpdate->bind_param('sis', $newStatus, $user_id, $rentalRef);
            $stmtUpdate->execute();
            $changed = $stmtUpdate->affected_rows;
            $stmtUpdate->close();

            if ($changed === 0) {

                $conn->rollback();
                $errorMessage = "This reservation has already been processed or no longer exists.";

            } else {

                // Rejected requests release their equipment.
                if ($newStatus === 'rejected') {
                    $stmtItems = $conn->prepare("
                        UPDATE rental_items
                        SET item_status = 'cancelled'
                        WHERE rental_ref = ?
                          AND item_status = 'reserved'
                    ");
                    $stmtItems->bind_param('s', $rentalRef);
                    $stmtItems->execute();
                    $stmtItems->close();
                }

                $conn->commit();
                $successMessage = "Rental request {$rentalRef} has been successfully {$newStatus}.";
            }

        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('Admin approve/reject error: ' . $e->getMessage());
            $errorMessage = "Unable to update the reservation. Please try again.";
        }
    }
}

// ==========================================================
// 1. INVENTORY METRICS  (equipment table, one row per unit)
// ==========================================================
$totalUnits       = scalar_int($conn, "SELECT COUNT(*) FROM equipment WHERE condition_status != 'retired'");
$functionalUnits  = scalar_int($conn, "SELECT COUNT(*) FROM equipment WHERE condition_status = 'good'");
$maintenanceUnits = scalar_int($conn, "SELECT COUNT(*) FROM equipment WHERE condition_status = 'maintenance'");

// ==========================================================
// 2. RESERVATION METRICS
// ==========================================================
$totalRentals    = scalar_int($conn, "SELECT COUNT(*) FROM rentals");
$pendingRentals  = scalar_int($conn, "SELECT COUNT(*) FROM rentals WHERE rental_status = 'pending'");
$approvedRentals = scalar_int($conn, "SELECT COUNT(*) FROM rentals WHERE rental_status = 'approved'");

// ==========================================================
// 3. RECENT RESERVATIONS (one row per rental)
// ==========================================================
$recentRentals = q_all($conn, "
    SELECT
        r.rental_ref,
        r.pickup_date,
        r.due_date,
        r.rental_status,
        r.created_at,
        u.full_name AS member_name,
        GROUP_CONCAT(
            DISTINCT CONCAT(e.equipment_code, ' — ', e.equipment_name)
            ORDER BY e.equipment_name
            SEPARATOR ', '
        ) AS equipment_requested
    FROM rentals r
    INNER JOIN users u
        ON u.user_id = r.user_id
    LEFT JOIN rental_items ri
        ON ri.rental_ref = r.rental_ref
    LEFT JOIN equipment e
        ON e.equipment_code = ri.equipment_code
    GROUP BY
        r.rental_ref,
        r.pickup_date,
        r.due_date,
        r.rental_status,
        r.created_at,
        u.full_name
    ORDER BY r.created_at DESC, r.rental_ref DESC
    LIMIT 10
");
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>AgriCoop Admin - Dashboard</title>

<!-- MATERIAL SYMBOLS -->

<link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet">

<!-- GOOGLE FONTS -->

<link href="https://fonts.googleapis.com" rel="preconnect">
<link crossorigin href="https://fonts.gstatic.com" rel="preconnect">

<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&family=Work+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

<!-- TAILWIND -->

<script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>

<script>
tailwind.config = {
    darkMode: "class",

    theme: {
        extend: {

            colors: {
                "primary": "#023616",
                "primary-container": "#1e4d2b",
                "on-primary": "#ffffff",

                "background": "#f8faf8",

                "surface-container-lowest": "#ffffff",
                "surface-container-low": "#f2f4f2",
                "surface-container": "#eceeec",
                "surface-container-high": "#e6e9e7",

                "on-surface": "#191c1b",
                "on-surface-variant": "#414941",

                "outline": "#717970",
                "outline-variant": "#c1c9be",

                "error": "#ba1a1a",
                "error-container": "#ffdad6",
                "on-error-container": "#93000a",

                "primary-fixed": "#bbefc1",
                "on-primary-fixed": "#00210b",

                "secondary": "#904d00",
                "secondary-fixed": "#ffdcc3",
                "on-secondary-fixed": "#2f1500"
            },

            fontFamily: {
                "body-md": ["Work Sans"],
                "headline-lg": ["Work Sans"],
                "headline-sm": ["Work Sans"],
                "label-sm": ["JetBrains Mono"]
            }
        }
    }
}
</script>

<style>

.material-symbols-outlined {
    font-variation-settings:
        'FILL' 0,
        'wght' 400,
        'GRAD' 0,
        'opsz' 24;

    display: inline-block;
    vertical-align: middle;
    line-height: 1;
}

body {
    font-family: 'Work Sans', sans-serif;
}

</style>

</head>

<body class="bg-background text-on-surface font-body-md antialiased min-h-screen flex">

<div class="flex min-h-screen w-full">

<!-- =====================================================
     SIDEBAR
====================================================== -->

<aside class="hidden md:flex w-64 h-screen flex-col justify-between p-4 flex-shrink-0 bg-surface-container-lowest border-r border-outline-variant fixed left-0 top-0 z-30">

    <div class="flex flex-col gap-6">

        <!-- BRAND -->

        <div class="flex items-center gap-3 px-2 py-1">

            <div class="w-10 h-10 rounded-lg bg-primary-container flex items-center justify-center text-on-primary">

                <span class="material-symbols-outlined" style="font-variation-settings: 'FILL' 1;">
                    agriculture
                </span>

            </div>

            <div class="flex flex-col overflow-hidden">

                <span class="text-base font-bold text-primary leading-tight">
                    AgriCoop Admin
                </span>

                <span class="text-xs text-on-surface-variant truncate">
                    Valley Basin Co-op Yard
                </span>

            </div>

        </div>

        <!-- NAVIGATION -->

        <nav aria-label="Main Navigation" class="flex flex-col gap-1.5">

            <!-- DASHBOARD ACTIVE -->

            <a href="Admin_Dashboard.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg bg-surface-container text-primary text-sm font-semibold border-l-4 border-primary">

                <span class="material-symbols-outlined" style="font-variation-settings: 'FILL' 1;">
                    dashboard
                </span>

                <span>Dashboard</span>

            </a>

            <!-- EQUIPMENT -->

            <a href="Admin_Equipment.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">
                    agriculture
                </span>

                <span>Manage Equipment</span>

            </a>

            <!-- RESERVATIONS -->

            <a href="Admin_Reservation.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">
                    event_note
                </span>

                <span>Manage Reservations</span>

            </a>

            <a href="Admin_Returns.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">
                <span class="material-symbols-outlined">
                    assignment_return
                </span>
                <span>Issue &amp; Returns</span>
            </a>


            <!-- MEMBERS -->

            <a href="Admin_Members.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">
                    group
                </span>

                <span>Manage Members</span>

            </a>

        </nav>

    </div>

    <!-- SIDEBAR BOTTOM -->

    <div class="flex flex-col gap-2 pt-4 border-t border-outline-variant">

        <div class="flex items-center px-3 py-2 rounded-lg bg-surface-container-low">

            <div class="flex items-center gap-2 overflow-hidden">

                <span class="material-symbols-outlined text-primary">
                    badge
                </span>

                <div class="flex flex-col overflow-hidden">

                    <span class="text-xs font-semibold text-on-surface truncate">
                        <?= admin_e($adminName) ?>
                    </span>

                    <span class="text-[11px] text-outline truncate">
                        System Administrator
                    </span>

                </div>

            </div>

        </div>

        <!-- LOGOUT -->

        <a href="logout.php"
           class="w-full flex items-center gap-3 px-3 py-2 rounded-lg text-error text-sm hover:bg-error-container/40 transition-colors">

            <span class="material-symbols-outlined">
                logout
            </span>

            <span>Logout</span>

        </a>

    </div>

</aside>


<!-- =====================================================
     MAIN CONTENT
====================================================== -->

<div class="flex-1 md:ml-64 flex flex-col min-h-screen">

    <!-- HEADER -->

    <header class="flex justify-between items-center h-16 px-6 w-full bg-surface-container-lowest border-b border-outline-variant sticky top-0 z-20">

        <div class="flex items-center gap-4">

            <div>

                <span class="text-xs font-semibold uppercase tracking-wider text-primary">
                    AgriCoop Administration
                </span>

            </div>

        </div>

        <!-- ADMIN PROFILE -->

        <div class="flex items-center gap-3">

            <div class="flex items-center gap-2.5 px-3 py-1.5 rounded-lg bg-surface-container-low border border-outline-variant">

                <div class="w-8 h-8 rounded-full bg-primary-container text-on-primary flex items-center justify-center">

                    <span class="material-symbols-outlined text-[20px]">
                        person
                    </span>

                </div>

                <div class="flex flex-col text-left">

                    <span class="text-sm font-semibold text-on-surface leading-tight">
                        <?= admin_e($adminName) ?>
                    </span>

                    <span class="text-[11px] text-on-surface-variant">
                        Administrator
                    </span>

                </div>

            </div>

        </div>

    </header>


    <!-- =================================================
         PAGE CONTENT
    ================================================== -->

    <main class="flex-1 p-6 md:p-8 space-y-8 max-w-7xl w-full mx-auto">

        <!-- WELCOME SECTION -->

        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4">

            <div>

                <span class="text-xs text-primary font-semibold tracking-wider uppercase">
                    Admin Dashboard
                </span>

                <h1 class="text-2xl font-bold text-primary tracking-tight mt-1">
                    Welcome back, <?= admin_e($adminName) ?>
                </h1>

                <p class="text-sm text-on-surface-variant mt-1">
                    Monitor cooperative equipment inventory and manage member rental reservations.
                </p>

            </div>

        </div>


        <!-- =================================================
             NOTIFICATIONS
        ================================================== -->

        <?php if ($successMessage !== ''): ?>

            <div class="p-4 bg-primary-fixed text-on-primary-fixed rounded-xl border border-primary/20 flex items-center gap-3">

                <span class="material-symbols-outlined">
                    check_circle
                </span>

                <div class="text-sm font-medium">
                    <?= admin_e($successMessage) ?>
                </div>

            </div>

        <?php endif; ?>


        <?php if ($errorMessage !== ''): ?>

            <div class="p-4 bg-error-container text-on-error-container rounded-xl border border-error/20 flex items-center gap-3">

                <span class="material-symbols-outlined">
                    error
                </span>

                <div class="text-sm font-medium">
                    <?= admin_e($errorMessage) ?>
                </div>

            </div>

        <?php endif; ?>


        <!-- =================================================
             SUMMARY CARDS
        ================================================== -->

        <section class="grid grid-cols-1 md:grid-cols-2 gap-6">

            <!-- INVENTORY METRICS -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Inventory Metrics
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                            <span class="material-symbols-outlined">
                                agriculture
                            </span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-primary">
                        <?= number_format($totalUnits) ?>
                        <?= $totalUnits === 1 ? 'Unit' : 'Units' ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Total equipment units registered in the system
                    </p>

                    <div class="mt-4 flex flex-wrap items-center gap-4 text-xs text-on-surface-variant">

                        <span class="flex items-center gap-1.5">

                            <span class="w-2 h-2 rounded-full bg-primary"></span>

                            <?= number_format($functionalUnits) ?> Functional

                        </span>

                        <span class="flex items-center gap-1.5">

                            <span class="w-2 h-2 rounded-full bg-secondary"></span>

                            <?= number_format($maintenanceUnits) ?> Maintenance

                        </span>

                    </div>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <a href="Admin_Equipment.php"
                       class="text-sm font-semibold text-primary hover:underline inline-flex items-center gap-1">

                        Manage Equipment

                        <span class="material-symbols-outlined text-base">
                            arrow_forward
                        </span>

                    </a>

                </div>

            </div>


            <!-- RESERVATION METRICS -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Booking Activity
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-secondary-fixed flex items-center justify-center text-secondary">

                            <span class="material-symbols-outlined">
                                event_note
                            </span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-primary">
                        <?= number_format($totalRentals) ?>
                        <?= $totalRentals === 1 ? 'Reservation' : 'Reservations' ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Total rental requests recorded
                    </p>

                    <div class="mt-4 flex flex-wrap items-center gap-2 text-xs">

                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-secondary-fixed text-on-secondary-fixed">

                            <span class="w-1.5 h-1.5 rounded-full bg-secondary"></span>

                            <?= number_format($pendingRentals) ?> Pending

                        </span>

                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-primary-fixed text-on-primary-fixed">

                            <span class="w-1.5 h-1.5 rounded-full bg-primary"></span>

                            <?= number_format($approvedRentals) ?> Approved

                        </span>

                    </div>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <a href="Admin_Reservation.php"
                       class="text-sm font-semibold text-primary hover:underline inline-flex items-center gap-1">

                        Manage Reservations

                        <span class="material-symbols-outlined text-base">
                            arrow_forward
                        </span>

                    </a>

                </div>

            </div>

        </section>


        <!-- =================================================
             QUICK ADMIN ACTIONS
        ================================================== -->

        <section class="bg-surface-container-low border border-outline-variant rounded-xl p-5">

            <div class="flex items-center justify-between mb-4">

                <div>

                    <h2 class="text-base font-semibold text-primary">
                        Quick Actions
                    </h2>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Access the main administration sections.
                    </p>

                </div>

                <span class="material-symbols-outlined text-primary">
                    bolt
                </span>

            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">

                <a href="Admin_Equipment.php"
                   class="flex items-center justify-center gap-2 px-4 py-3 rounded-lg bg-primary text-on-primary text-sm font-semibold hover:bg-primary-container transition-colors shadow-sm">

                    <span class="material-symbols-outlined text-lg">
                        agriculture
                    </span>

                    Manage Equipment

                </a>

                <a href="Admin_Reservation.php"
                   class="flex items-center justify-center gap-2 px-4 py-3 rounded-lg bg-surface-container-lowest text-primary border border-outline-variant text-sm font-semibold hover:bg-surface-container transition-colors">

                    <span class="material-symbols-outlined text-lg">
                        event_note
                    </span>

                    Manage Reservations

                </a>

                <a href="Admin_Members.php"
                   class="flex items-center justify-center gap-2 px-4 py-3 rounded-lg bg-surface-container-lowest text-primary border border-outline-variant text-sm font-semibold hover:bg-surface-container transition-colors">

                    <span class="material-symbols-outlined text-lg">
                        group
                    </span>

                    Manage Members

                </a>

            </div>

        </section>


        <!-- =================================================
             RECENT RESERVATIONS
        ================================================== -->

        <section class="space-y-6">

            <div class="bg-surface-container-lowest rounded-xl border border-outline-variant p-6">

                <!-- SECTION HEADER -->

                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-4 border-b border-outline-variant">

                    <div>

                        <h3 class="text-lg font-semibold text-primary">
                            Recent Reservations
                        </h3>

                        <p class="text-sm text-on-surface-variant mt-0.5">
                            Latest member rental requests and their approval status.
                        </p>

                    </div>

                    <a href="Admin_Reservation.php"
                       class="text-sm font-semibold text-primary hover:underline inline-flex items-center gap-1">

                        View All

                        <span class="material-symbols-outlined text-base">
                            arrow_forward
                        </span>

                    </a>

                </div>


                <!-- RESERVATION TABLE -->

                <div class="overflow-x-auto w-full mt-2">

                    <table class="w-full text-left border-collapse min-w-[900px]">

                        <thead>

                            <tr class="border-b border-outline-variant text-on-surface-variant text-xs uppercase tracking-wider">

                                <th class="py-4 px-3 font-semibold">
                                    Reference
                                </th>

                                <th class="py-4 px-3 font-semibold">
                                    Member
                                </th>

                                <th class="py-4 px-3 font-semibold">
                                    Equipment Requested
                                </th>

                                <th class="py-4 px-3 font-semibold">
                                    Pickup Date
                                </th>

                                <th class="py-4 px-3 font-semibold">
                                    Due Date
                                </th>

                                <th class="py-4 px-3 font-semibold">
                                    Status
                                </th>

                                <th class="py-4 px-3 font-semibold text-center">
                                    Actions
                                </th>

                            </tr>

                        </thead>


                        <tbody class="divide-y divide-outline-variant">

                            <?php if (!$recentRentals): ?>

                                <tr>

                                    <td colspan="7" class="py-8 text-center text-sm text-on-surface-variant">

                                        <div class="flex flex-col items-center gap-2">

                                            <span class="material-symbols-outlined text-3xl text-outline">
                                                event_busy
                                            </span>

                                            No rental reservations found in the database.

                                        </div>

                                    </td>

                                </tr>

                            <?php else: ?>

                                <?php foreach ($recentRentals as $row): ?>

                                    <tr class="hover:bg-surface-container-low transition-colors">

                                        <!-- REFERENCE -->

                                        <td class="py-4 px-3">

                                            <span class="text-sm font-semibold text-primary">
                                                <?= admin_e($row['rental_ref']) ?>
                                            </span>

                                        </td>


                                        <!-- MEMBER -->

                                        <td class="py-4 px-3">

                                            <span class="text-sm font-medium text-on-surface">
                                                <?= admin_e($row['member_name']) ?>
                                            </span>

                                        </td>


                                        <!-- EQUIPMENT -->

                                        <td class="py-4 px-3">

                                            <span class="text-sm text-on-surface-variant">
                                                <?= admin_e($row['equipment_requested'] ?: 'No equipment listed') ?>
                                            </span>

                                        </td>


                                        <!-- PICKUP DATE -->

                                        <td class="py-4 px-3">

                                            <span class="text-xs text-on-surface-variant">
                                                <?= admin_e(admin_date($row['pickup_date'])) ?>
                                            </span>

                                        </td>


                                        <!-- DUE DATE -->

                                        <td class="py-4 px-3">

                                            <span class="text-xs text-on-surface-variant">
                                                <?= admin_e(admin_date($row['due_date'])) ?>
                                            </span>

                                        </td>


                                        <!-- STATUS -->

                                        <td class="py-4 px-3">

                                            <?= admin_badge($row['rental_status']) ?>

                                        </td>


                                        <!-- ACTIONS -->

                                        <td class="py-4 px-3 text-center">

                                            <?php if ($row['rental_status'] === 'pending'): ?>

                                                <div class="inline-flex items-center gap-2 justify-center">

                                                    <!-- APPROVE -->

                                                    <form method="POST" action="">

                                                        <input
                                                            type="hidden"
                                                            name="csrf_token"
                                                            value="<?= admin_e($csrfToken) ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="rental_ref"
                                                            value="<?= admin_e($row['rental_ref']) ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="action"
                                                            value="approve"
                                                        >

                                                        <button
                                                            class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-primary text-on-primary text-xs font-semibold hover:bg-primary-container transition-colors shadow-sm"
                                                            type="submit"
                                                        >

                                                            <span class="material-symbols-outlined text-base">
                                                                check
                                                            </span>

                                                            Approve

                                                        </button>

                                                    </form>


                                                    <!-- REJECT -->

                                                    <form method="POST" action="">

                                                        <input
                                                            type="hidden"
                                                            name="csrf_token"
                                                            value="<?= admin_e($csrfToken) ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="rental_ref"
                                                            value="<?= admin_e($row['rental_ref']) ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="action"
                                                            value="reject"
                                                        >

                                                        <button
                                                            class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-error text-error text-xs font-medium hover:bg-error-container transition-colors"
                                                            type="submit"
                                                        >

                                                            <span class="material-symbols-outlined text-base">
                                                                close
                                                            </span>

                                                            Reject

                                                        </button>

                                                    </form>

                                                </div>

                                            <?php else: ?>

                                                <span class="text-xs text-on-surface-variant italic">
                                                    Processed
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

                <!-- TABLE FOOTER -->

                <div class="mt-4 pt-4 border-t border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-2">

                    <span class="text-xs text-on-surface-variant">

                        Showing <?= count($recentRentals) ?> recent reservations

                    </span>

                    <a href="Admin_Reservation.php"
                       class="text-sm font-semibold text-primary hover:underline">

                        Go to Reservation Management

                    </a>

                </div>

            </div>


            <!-- =================================================
                 SYSTEM INFORMATION
            ================================================== -->

            <div class="p-4 rounded-xl bg-surface-container-low border border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">

                <div class="flex items-center gap-3">

                    <div class="w-9 h-9 rounded-lg bg-surface-container flex items-center justify-center text-primary flex-shrink-0">

                        <span class="material-symbols-outlined text-lg">
                            admin_panel_settings
                        </span>

                    </div>

                    <div>

                        <span class="text-sm font-semibold text-primary block">
                            Cooperative Administration
                        </span>

                        <span class="text-sm text-on-surface-variant">
                            Equipment inventory and member reservations management system.
                        </span>

                    </div>

                </div>

                <div class="flex items-center gap-2 self-start sm:self-center text-sm">

                    <span class="w-2 h-2 rounded-full bg-primary"></span>

                    <span class="text-primary font-semibold">
                        Admin Access

                    </span>

                </div>

            </div>

        </section>

    </main>

</div>

</div>

</body>
</html>