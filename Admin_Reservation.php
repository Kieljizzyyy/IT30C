<?php
require_once __DIR__ . '/auth.php';
require_role('admin');

$user_id   = (int)($_SESSION['user_id'] ?? 0);
$adminName = $_SESSION['name'] ?? 'Administrator';

// HELPER FUNCTIONS

function scalar_int(mysqli $conn, string $sql): int {
    $row = $conn->query($sql)->fetch_row();
    return (int)($row[0] ?? 0);
}

function reservation_e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Equipment icon based on category and equipment type
function equipment_icon(string $category, string $type): string {

    $value = strtolower($category . ' ' . $type);

    if (strpos($value, 'tractor') !== false) {
        return 'agriculture';
    }

    if (strpos($value, 'pump') !== false || strpos($value, 'irrigation') !== false) {
        return 'water';
    }

    if (strpos($value, 'harvester') !== false) {
        return 'precision_manufacturing';
    }

    if (strpos($value, 'plow') !== false || strpos($value, 'harrow') !== false) {
        return 'agriculture';
    }

    if (strpos($value, 'sprayer') !== false) {
        return 'water_drop';
    }

    if (strpos($value, 'tool') !== false || strpos($value, 'machete') !== false) {
        return 'construction';
    }

    return 'precision_manufacturing';
}

// INITIALIZE MESSAGES
$successMessage = '';
$errorMessage = '';

// HANDLE APPROVE / REJECT ACTIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    csrf_check();

    $action = $_POST['action'] ?? '';
    $rentalRef = trim($_POST['rental_ref'] ?? '');

    if (in_array($action, ['approve', 'reject'], true) && $rentalRef !== '') {

        $newStatus = ($action === 'approve') ? 'approved' : 'rejected';

        try {

            $conn->begin_transaction();

            // Update only pending reservations
            $stmtUpdate = $conn->prepare("
                UPDATE rentals
                SET rental_status = ?, approved_by = ?
                WHERE rental_ref = ?
                  AND rental_status = 'pending'
            ");

            $stmtUpdate->bind_param(
                'sis',
                $newStatus,
                $user_id,
                $rentalRef
            );

            $stmtUpdate->execute();

            $changed = $stmtUpdate->affected_rows;

            $stmtUpdate->close();

            if ($changed > 0) {

                // If rejected, release the reserved equipment items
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

                $successMessage = "Reservation {$rentalRef} has been successfully {$newStatus}.";

            } else {

                $conn->rollback();

                $errorMessage = "This reservation could not be updated. It may have already been processed.";
            }

        } catch (Throwable $e) {

            try {
                $conn->rollback();
            } catch (Throwable $ignored) {
                // Ignore rollback errors
            }

            error_log('Admin reservation error: ' . $e->getMessage());

            $errorMessage = "Unable to update the reservation. Please try again.";
        }

    } else {

        $errorMessage = "Invalid reservation action.";
    }
}

// ==========================================================
// SEARCH AND FILTER PARAMETERS
// ==========================================================

$allowedStatuses = [
    'all',
    'pending',
    'approved',
    'issued',
    'returned',
    'rejected',
    'cancelled'
];

$selectedStatus = $_GET['status'] ?? 'all';

if (!in_array($selectedStatus, $allowedStatuses, true)) {
    $selectedStatus = 'all';
}

$searchQuery = trim($_GET['search'] ?? '');

// ==========================================================
// RESERVATION RECORDS
// One row per rented equipment item
// ==========================================================

$sql = "
    SELECT
        r.rental_ref,
        r.pickup_date,
        r.due_date,
        r.rental_status,

        u.full_name AS member_name,
        u.member_id AS member_code,

        e.equipment_name AS type_name,
        e.equipment_code AS type_code,
        e.category,
        e.equipment_type

    FROM rentals r

    INNER JOIN users u
        ON u.user_id = r.user_id

    INNER JOIN rental_items ri
        ON ri.rental_ref = r.rental_ref

    INNER JOIN equipment e
        ON e.equipment_code = ri.equipment_code

    WHERE 1=1
";

$types = '';
$params = [];

// STATUS FILTER
if ($selectedStatus !== 'all') {

    $sql .= " AND r.rental_status = ?";

    $types .= 's';
    $params[] = $selectedStatus;
}

// SEARCH FILTER
if ($searchQuery !== '') {

    $sql .= "
        AND (
            r.rental_ref LIKE ?
            OR u.full_name LIKE ?
            OR u.member_id LIKE ?
            OR e.equipment_name LIKE ?
            OR e.equipment_code LIKE ?
        )
    ";

    $like = '%' . $searchQuery . '%';

    $types .= 'sssss';

    array_push(
        $params,
        $like,
        $like,
        $like,
        $like,
        $like
    );
}

// ORDER BY LATEST RESERVATION
$sql .= " ORDER BY r.created_at DESC, r.rental_ref DESC";

// EXECUTE QUERY
$reservationsList = q_all(
    $conn,
    $sql,
    $types,
    $params
);

// ==========================================================
// RESERVATION METRICS
// ==========================================================

$totalReservationsCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM rentals"
);

$pendingReservationsCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM rentals WHERE rental_status = 'pending'"
);

$returnedReservationsCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM rentals WHERE rental_status = 'returned'"
);

?>


<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>AgriCoop Admin - Manage Reservations</title>

<!-- GOOGLE FONTS -->

<link href="https://fonts.googleapis.com" rel="preconnect">
<link crossorigin href="https://fonts.gstatic.com" rel="preconnect">

<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&family=Work+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

<!-- MATERIAL SYMBOLS -->

<link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet">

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

};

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

.reservation-table tbody tr {
    transition: background-color .2s ease;
}

.reservation-table tbody tr:hover {
    background-color: #f2f4f2;
}

</style>

</head>

<body class="bg-background text-on-surface font-body-md antialiased min-h-screen">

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

            <a href="Admin_Dashboard.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">
                    dashboard
                </span>

                <span>Dashboard</span>

            </a>

            <a href="Admin_Equipment.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">
                    agriculture
                </span>

                <span>Manage Equipment</span>

            </a>

            <!-- ACTIVE RESERVATIONS -->

            <a href="Admin_Reservation.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg bg-surface-container text-primary text-sm font-semibold border-l-4 border-primary">

                <span class="material-symbols-outlined" style="font-variation-settings: 'FILL' 1;">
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

        <!-- ADMIN PROFILE -->

        <div class="flex items-center px-3 py-2 rounded-lg bg-surface-container-low">

            <div class="flex items-center gap-2 overflow-hidden">

                <span class="material-symbols-outlined text-primary">
                    badge
                </span>

                <div class="flex flex-col overflow-hidden">

                    <span class="text-xs font-semibold text-on-surface truncate">
                        <?= reservation_e($adminName) ?>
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

        <div>

            <span class="text-xs font-semibold uppercase tracking-wider text-primary">
                AgriCoop Administration
            </span>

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
                        <?= reservation_e($adminName) ?>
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

        <!-- PAGE TITLE -->

        <div>

            <span class="text-xs text-primary font-semibold tracking-wider uppercase">
                Reservation Management
            </span>

            <h1 class="text-2xl font-bold text-primary tracking-tight mt-1">
                Manage Reservations
            </h1>

            <p class="text-sm text-on-surface-variant mt-1">
                Review member rental bookings, process approvals, and monitor equipment reservation schedules.
            </p>

        </div>

        <!-- SUCCESS MESSAGE -->

        <?php if ($successMessage !== ''): ?>

            <div class="p-4 bg-primary-fixed text-on-primary-fixed rounded-xl border border-primary/20 flex items-center gap-3">

                <span class="material-symbols-outlined">
                    check_circle
                </span>

                <div class="text-sm font-medium">
                    <?= reservation_e($successMessage) ?>
                </div>

            </div>

        <?php endif; ?>

        <!-- ERROR MESSAGE -->

        <?php if ($errorMessage !== ''): ?>

            <div class="p-4 bg-error-container text-on-error-container rounded-xl border border-error/20 flex items-center gap-3">

                <span class="material-symbols-outlined">
                    error
                </span>

                <div class="text-sm font-medium">
                    <?= reservation_e($errorMessage) ?>
                </div>

            </div>

        <?php endif; ?>

        <!-- =================================================
             RESERVATION METRICS
        ================================================== -->

        <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-5">

            <!-- TOTAL RESERVATIONS -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Total Reservations
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                            <span class="material-symbols-outlined">
                                book_online
                            </span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-primary">
                        <?= number_format($totalReservationsCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        All registered rental bookings
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <span class="text-sm font-semibold text-primary">
                        Total booking records
                    </span>

                </div>

            </div>

            <!-- PENDING RESERVATIONS -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Pending Approval
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-secondary-fixed flex items-center justify-center text-secondary">

                            <span class="material-symbols-outlined">
                                pending_actions
                            </span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-secondary">
                        <?= number_format($pendingReservationsCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Awaiting administrator review
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <a href="Admin_Reservation.php?status=pending"
                       class="text-sm font-semibold text-primary hover:underline inline-flex items-center gap-1">

                        Review Pending

                        <span class="material-symbols-outlined text-base">
                            arrow_forward
                        </span>

                    </a>

                </div>

            </div>

            <!-- RETURNED RESERVATIONS -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Completed / Returned
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-primary-fixed flex items-center justify-center text-primary">

                            <span class="material-symbols-outlined">
                                task_alt
                            </span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-primary">
                        <?= number_format($returnedReservationsCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Returned rental reservations
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <span class="text-sm font-semibold text-primary">
                        Completed rental records
                    </span>

                </div>

            </div>

        </section>

        <!-- =================================================
             SEARCH AND FILTER
        ================================================== -->

        <section class="bg-surface-container-lowest rounded-xl border border-outline-variant overflow-hidden">

            <div class="p-6">

                <div class="flex items-center gap-3 mb-5">

                    <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                        <span class="material-symbols-outlined">
                            filter_alt
                        </span>

                    </div>

                    <div>

                        <h2 class="text-lg font-semibold text-primary">
                            Reservation Records
                        </h2>

                        <p class="text-sm text-on-surface-variant mt-0.5">
                            Search and filter member reservations.
                        </p>

                    </div>

                </div>

                <form method="GET" action="Admin_Reservation.php" class="flex flex-col lg:flex-row lg:items-center gap-4">

                    <!-- SEARCH -->

                    <div class="relative flex-1">

                        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-on-surface-variant">

                            <span class="material-symbols-outlined text-xl">
                                search
                            </span>

                        </span>

                        <input
                            name="search"
                            type="text"
                            value="<?= reservation_e($searchQuery) ?>"
                            placeholder="Search by reservation reference, member, or equipment..."
                            class="w-full pl-10 pr-4 py-2.5 bg-background text-on-surface border border-outline-variant rounded-lg focus:border-primary focus:ring-2 focus:ring-primary/20 text-sm"
                        >

                    </div>

                    <!-- STATUS FILTER -->

                    <div class="flex items-center gap-2">

                        <label for="status-filter" class="text-sm text-on-surface-variant font-medium whitespace-nowrap">
                            Status:
                        </label>

                        <select
                            name="status"
                            id="status-filter"
                            onchange="this.form.submit()"
                            class="bg-background text-on-surface border border-outline-variant rounded-lg px-3 py-2.5 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20">

                            <option value="all" <?= $selectedStatus === 'all' ? 'selected' : '' ?>>
                                All Statuses
                            </option>

                            <option value="pending" <?= $selectedStatus === 'pending' ? 'selected' : '' ?>>
                                Pending
                            </option>

                            <option value="approved" <?= $selectedStatus === 'approved' ? 'selected' : '' ?>>
                                Approved
                            </option>

                            <option value="returned" <?= $selectedStatus === 'returned' ? 'selected' : '' ?>>
                                Returned
                            </option>

                            <option value="rejected" <?= $selectedStatus === 'rejected' ? 'selected' : '' ?>>
                                Rejected
                            </option>

                        </select>

                    </div>

                    <!-- SEARCH BUTTON -->

                    <button
                        type="submit"
                        class="px-5 py-2.5 bg-surface-container text-primary rounded-lg border border-outline-variant text-sm font-semibold hover:bg-surface-container-high transition-colors">

                        Search

                    </button>

                </form>

                <!-- QUICK STATUS FILTERS -->

                <div class="flex items-center gap-2 pt-5 mt-5 border-t border-outline-variant overflow-x-auto pb-1">

                    <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold mr-1 shrink-0">
                        Filter:
                    </span>

                    <?php
                    $statusFilters = [
                        'all' => 'All',
                        'pending' => 'Pending',
                        'approved' => 'Approved',
                        'returned' => 'Returned',
                        'rejected' => 'Rejected'
                    ];
                    ?>

                    <?php foreach ($statusFilters as $statusValue => $statusLabel): ?>

                        <a
                            href="Admin_Reservation.php?status=<?= urlencode($statusValue) ?>&search=<?= urlencode($searchQuery) ?>"
                            class="px-3 py-1.5 rounded-lg text-xs font-semibold shrink-0 transition-colors <?= $selectedStatus === $statusValue ? 'bg-primary text-on-primary' : 'bg-surface-container-low text-on-surface border border-outline-variant hover:bg-surface-container' ?>">

                            <?= reservation_e($statusLabel) ?>

                        </a>

                    <?php endforeach; ?>

                </div>

            </div>

        </section>

        <!-- =================================================
             RESERVATION TABLE
        ================================================== -->

        <section class="bg-surface-container-lowest rounded-xl border border-outline-variant overflow-hidden">

            <!-- TABLE HEADER -->

            <div class="p-6 border-b border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">

                <div class="flex items-center gap-3">

                    <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                        <span class="material-symbols-outlined">
                            event_note
                        </span>

                    </div>

                    <div>

                        <h2 class="text-lg font-semibold text-primary">
                            Registered Reservations
                        </h2>

                        <p class="text-sm text-on-surface-variant mt-0.5">
                            Review reservation details and process pending requests.
                        </p>

                    </div>

                </div>

                <span class="text-xs text-on-surface-variant bg-surface-container-low px-3 py-2 rounded-lg border border-outline-variant">

                    Showing <?= number_format(count($reservationsList)) ?> entries

                </span>

            </div>

            <!-- TABLE -->

            <div class="overflow-x-auto w-full">

                <table class="reservation-table w-full text-left border-collapse min-w-[1050px]">

                    <thead>

                        <tr class="border-b border-outline-variant text-on-surface-variant text-xs uppercase tracking-wider bg-surface-container-low">

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">
                                Reference #
                            </th>

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">
                                Member Name
                            </th>

                            <th class="py-4 px-4 font-semibold">
                                Equipment Requested
                            </th>

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">
                                Pickup Date
                            </th>

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">
                                Due Date
                            </th>

                            <th class="py-4 px-4 font-semibold">
                                Status
                            </th>

                            <th class="py-4 px-4 font-semibold text-center">
                                Actions
                            </th>

                        </tr>

                    </thead>

                    <tbody class="divide-y divide-outline-variant text-sm">

                        <?php if (empty($reservationsList)): ?>

                            <tr>

                                <td colspan="7" class="py-12 text-center text-sm text-on-surface-variant">

                                    <div class="flex flex-col items-center gap-2">

                                        <span class="material-symbols-outlined text-4xl text-outline">
                                            event_busy
                                        </span>

                                        No reservations found matching your criteria.

                                    </div>

                                </td>

                            </tr>

                        <?php else: ?>

                            <?php foreach ($reservationsList as $row): ?>

                                <tr class="hover:bg-surface-container-low transition-colors">

                                    <!-- REFERENCE -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <span class="text-xs font-semibold text-primary">
                                            <?= reservation_e($row['rental_ref']) ?>
                                        </span>

                                    </td>

                                    <!-- MEMBER -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <div class="flex items-center gap-2">

                                            <div class="w-9 h-9 rounded-full bg-surface-container flex items-center justify-center text-primary shrink-0">

                                                <span class="material-symbols-outlined">
                                                    person
                                                </span>

                                            </div>

                                            <span class="text-sm font-semibold text-on-surface">
                                                <?= reservation_e($row['member_name']) ?>
                                            </span>

                                        </div>

                                    </td>

                                    <!-- EQUIPMENT -->

                                    <td class="py-4 px-4">

                                        <div class="flex items-center gap-2">

                                            <div class="w-9 h-9 rounded-lg bg-surface-container flex items-center justify-center text-primary shrink-0">

                                                <span class="material-symbols-outlined">
                                                    <?= reservation_e(equipment_icon($row['category'], $row['equipment_type'])) ?>
                                                </span>

                                            </div>

                                            <div>

                                                <p class="text-sm font-semibold text-on-surface">
                                                    <?= reservation_e($row['type_name']) ?>
                                                </p>

                                                <p class="text-xs text-on-surface-variant mt-0.5">
                                                    <?= reservation_e($row['type_code']) ?>
                                                </p>

                                            </div>

                                        </div>

                                    </td>

                                    <!-- PICKUP DATE -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <span class="text-sm text-on-surface">
                                            <?= reservation_e($row['pickup_date']) ?>
                                        </span>

                                    </td>

                                    <!-- DUE DATE -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <span class="text-sm text-on-surface">
                                            <?= reservation_e($row['due_date']) ?>
                                        </span>

                                    </td>

                                    <!-- STATUS -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <?php if ($row['rental_status'] === 'pending'): ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-secondary-fixed text-on-secondary-fixed text-xs font-medium">

                                                <span class="w-1.5 h-1.5 rounded-full bg-secondary"></span>

                                                Pending

                                            </span>

                                        <?php elseif ($row['rental_status'] === 'approved'): ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-primary-fixed text-on-primary-fixed text-xs font-medium">

                                                <span class="w-1.5 h-1.5 rounded-full bg-primary"></span>

                                                Approved

                                            </span>

                                        <?php elseif ($row['rental_status'] === 'returned'): ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-surface-container text-on-surface-variant text-xs font-medium">

                                                <span class="w-1.5 h-1.5 rounded-full bg-outline"></span>

                                                Returned

                                            </span>

                                        <?php elseif ($row['rental_status'] === 'rejected'): ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-error-container text-on-error-container text-xs font-medium">

                                                <span class="w-1.5 h-1.5 rounded-full bg-error"></span>

                                                Rejected

                                            </span>

                                        <?php else: ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-surface-container text-on-surface-variant text-xs font-medium">

                                                <?= reservation_e(ucfirst($row['rental_status'])) ?>

                                            </span>

                                        <?php endif; ?>

                                    </td>

                                    <!-- ACTIONS -->

                                    <td class="py-4 px-4 text-center whitespace-nowrap">

                                        <?php if ($row['rental_status'] === 'pending'): ?>

                                            <div class="flex items-center justify-center gap-2">

                                                <!-- APPROVE -->

                                                <form method="POST" action="">
<?= csrf_field() ?>

                                                    <input
                                                        type="hidden"
                                                        name="rental_ref"
                                                        value="<?= reservation_e($row['rental_ref']) ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="action"
                                                        value="approve"
                                                    >

                                                    <button
                                                        type="submit"
                                                        onclick="return confirm('Are you sure you want to approve this reservation?');"
                                                        class="px-3 py-2 rounded-lg bg-primary text-on-primary text-xs font-semibold flex items-center gap-1 hover:bg-primary-container transition-colors">

                                                        <span class="material-symbols-outlined text-base">
                                                            check
                                                        </span>

                                                        Approve

                                                    </button>

                                                </form>

                                                <!-- REJECT -->

                                                <form method="POST" action="">
<?= csrf_field() ?>

                                                    <input
                                                        type="hidden"
                                                        name="rental_ref"
                                                        value="<?= reservation_e($row['rental_ref']) ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="action"
                                                        value="reject"
                                                    >

                                                    <button
                                                        type="submit"
                                                        onclick="return confirm('Are you sure you want to reject this reservation?');"
                                                        class="px-3 py-2 rounded-lg border border-error/30 text-error text-xs font-semibold flex items-center gap-1 hover:bg-error-container transition-colors">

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

            <div class="px-6 py-4 border-t border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-2">

                <span class="text-xs text-on-surface-variant">
                    Showing <?= number_format(count($reservationsList)) ?> reservation entries
                </span>

                <span class="text-xs text-on-surface-variant">
                    AgriCoop Reservation Management
                </span>

            </div>

        </section>

        <!-- =================================================
             SYSTEM INFORMATION
        ================================================== -->

        <section class="p-4 rounded-xl bg-surface-container-low border border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">

            <div class="flex items-center gap-3">

                <div class="w-9 h-9 rounded-lg bg-surface-container flex items-center justify-center text-primary flex-shrink-0">

                    <span class="material-symbols-outlined text-lg">
                        admin_panel_settings
                    </span>

                </div>

                <div>

                    <span class="text-sm font-semibold text-primary block">
                        Cooperative Reservation Management
                    </span>

                    <span class="text-sm text-on-surface-variant">
                        Review requests and manage member equipment reservations.
                    </span>

                </div>

            </div>

            <div class="flex items-center gap-2 self-start sm:self-center text-sm">

                <span class="w-2 h-2 rounded-full bg-primary"></span>

                <span class="text-primary font-semibold">
                    Admin Access
                </span>

            </div>

        </section>

    </main>

</div>

</div>

</body>
</html>