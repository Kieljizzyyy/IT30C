
<?php
// ==========================================================
// AGRICOOP - ADMIN EQUIPMENT MANAGEMENT
// Database: agri_rental_v2 -> equipment (one row per unit)
// ==========================================================

require_once __DIR__ . '/auth.php';
require_role('admin');

$user_id   = (int)($_SESSION['user_id'] ?? 0);
$adminName = $_SESSION['name'] ?? 'Administrator';

// ==========================================================
// HELPER FUNCTIONS
// ==========================================================

function equipment_e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function scalar_int(mysqli $conn, string $sql): int {
    $row = $conn->query($sql)->fetch_row();
    return (int)($row[0] ?? 0);
}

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

// ==========================================================
// INITIALIZE MESSAGES
// ==========================================================

$successMessage = '';
$errorMessage = '';

$validConditions = ['good', 'maintenance', 'retired'];

// ==========================================================
// HANDLE FORM SUBMISSIONS (ADD / UPDATE / DELETE)
// ==========================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    csrf_check();

    $action = $_POST['action'] ?? '';

    // ------------------------------------------------------
    // ADD EQUIPMENT
    // ------------------------------------------------------

    if ($action === 'add_equipment') {

        $code        = strtoupper(trim($_POST['equipment_code'] ?? ''));
        $name        = trim($_POST['equipment_name'] ?? '');
        $category    = trim($_POST['category'] ?? '');
        $type        = trim($_POST['equipment_type'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $dailyRate   = (float)($_POST['daily_rate'] ?? 0);

        if ($code === '' || $name === '' || $category === '' || $type === '') {

            $errorMessage = "Code, Name, Category, and Type are required fields.";

        } elseif (strlen($code) > 15) {

            $errorMessage = "Equipment code must be 15 characters or fewer.";

        } elseif ($dailyRate <= 0) {

            $errorMessage = "Daily rate must be greater than zero.";

        } else {

            try {

                $stmt = $conn->prepare("
                    INSERT INTO equipment
                        (
                            equipment_code,
                            equipment_name,
                            category,
                            equipment_type,
                            description,
                            daily_rate,
                            condition_status
                        )
                    VALUES (?, ?, ?, ?, ?, ?, 'good')
                ");

                $stmt->bind_param(
                    'sssssd',
                    $code,
                    $name,
                    $category,
                    $type,
                    $description,
                    $dailyRate
                );

                $stmt->execute();
                $stmt->close();

                $successMessage = "Equipment '{$name}' ({$code}) added successfully!";

            } catch (mysqli_sql_exception $e) {

                error_log('Add equipment error: ' . $e->getMessage());

                $errorMessage = ((int)$e->getCode() === 1062)
                    ? "Equipment code {$code} already exists."
                    : "Unable to add equipment. Please check the details and try again.";
            }
        }

    // ------------------------------------------------------
    // UPDATE CONDITION STATUS
    // ------------------------------------------------------

    } elseif ($action === 'update_status') {

        $code      = trim($_POST['equipment_code'] ?? '');
        $newStatus = $_POST['condition_status'] ?? '';

        if (!in_array($newStatus, $validConditions, true)) {

            $errorMessage = "Invalid equipment condition.";

        } else {

            try {

                $stmt = $conn->prepare("
                    UPDATE equipment
                    SET condition_status = ?
                    WHERE equipment_code = ?
                ");

                $stmt->bind_param('ss', $newStatus, $code);
                $stmt->execute();

                if ($stmt->affected_rows >= 0) {
                    $successMessage = "Equipment status updated successfully.";
                }

                $stmt->close();

            } catch (mysqli_sql_exception $e) {

                error_log('Equipment status error: ' . $e->getMessage());
                $errorMessage = "Error updating equipment status.";
            }
        }

    // ------------------------------------------------------
    // DELETE EQUIPMENT
    // ------------------------------------------------------

    } elseif ($action === 'delete_equipment') {

        $code = trim($_POST['equipment_code'] ?? '');

        try {

            $stmt = $conn->prepare("
                DELETE FROM equipment
                WHERE equipment_code = ?
            ");

            $stmt->bind_param('s', $code);
            $stmt->execute();

            $deleted = $stmt->affected_rows;
            $stmt->close();

            if ($deleted > 0) {
                $successMessage = "Equipment removed from catalog.";
            } else {
                $errorMessage = "Equipment not found.";
            }

        } catch (mysqli_sql_exception $e) {

            error_log('Delete equipment error: ' . $e->getMessage());

            $errorMessage = "Cannot delete equipment that has rental records. Set it to Retired instead.";
        }
    }
}

// ==========================================================
// CATEGORIES
// ==========================================================

$categories = q_all($conn, "
    SELECT DISTINCT category
    FROM equipment
    ORDER BY category ASC
");

// ==========================================================
// SEARCH AND FILTER PARAMETERS
// ==========================================================

$selectedCategory = $_GET['category'] ?? 'all';
$selectedStatus   = $_GET['status'] ?? 'all';
$searchQuery      = trim($_GET['search'] ?? '');

if (!in_array($selectedStatus, ['all', 'available', 'maintenance', 'retired'], true)) {
    $selectedStatus = 'all';
}

// ==========================================================
// EQUIPMENT CATALOG QUERY
// ==========================================================

$sql = "
    SELECT
        equipment_code,
        equipment_name,
        category,
        equipment_type,
        description,
        daily_rate,
        condition_status
    FROM equipment
    WHERE 1=1
";

$types = '';
$params = [];

if ($selectedCategory !== 'all' && $selectedCategory !== '') {

    $sql .= " AND category = ?";
    $types .= 's';
    $params[] = $selectedCategory;
}

if ($selectedStatus === 'available') {

    $sql .= " AND condition_status = 'good'";

} elseif ($selectedStatus !== 'all') {

    $sql .= " AND condition_status = ?";
    $types .= 's';
    $params[] = $selectedStatus;
}

if ($searchQuery !== '') {

    $sql .= "
        AND (
            equipment_name LIKE ?
            OR equipment_code LIKE ?
            OR equipment_type LIKE ?
        )
    ";

    $like = '%' . $searchQuery . '%';

    $types .= 'sss';

    array_push($params, $like, $like, $like);
}

$sql .= " ORDER BY equipment_code ASC";

$equipmentList = q_all($conn, $sql, $types, $params);

// ==========================================================
// INVENTORY METRICS
// ==========================================================

$totalUnitsCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM equipment WHERE condition_status != 'retired'"
);

$availableUnitsCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM equipment WHERE condition_status = 'good'"
);

$maintenanceUnitsCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM equipment WHERE condition_status = 'maintenance'"
);

$reservedUnitsCount = scalar_int(
    $conn,
    "
        SELECT COUNT(DISTINCT equipment_code)
        FROM rental_items
        WHERE item_status = 'reserved'
    "
);

?>


<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>AgriCoop Admin - Manage Equipment</title>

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

.equipment-table tbody tr {
    transition: background-color .2s ease;
}

.equipment-table tbody tr:hover {
    background-color: #f2f4f2;
}

.modal-overlay {
    transition: opacity .2s ease;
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

            <!-- DASHBOARD -->

            <a href="Admin_Dashboard.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">
                    dashboard
                </span>

                <span>Dashboard</span>

            </a>


            <!-- EQUIPMENT ACTIVE -->

            <a href="Admin_Equipment.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg bg-surface-container text-primary text-sm font-semibold border-l-4 border-primary">

                <span class="material-symbols-outlined" style="font-variation-settings: 'FILL' 1;">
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

        <!-- ADMIN PROFILE -->

        <div class="flex items-center px-3 py-2 rounded-lg bg-surface-container-low">

            <div class="flex items-center gap-2 overflow-hidden">

                <span class="material-symbols-outlined text-primary">
                    badge
                </span>

                <div class="flex flex-col overflow-hidden">

                    <span class="text-xs font-semibold text-on-surface truncate">
                        <?= equipment_e($adminName) ?>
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
                        <?= equipment_e($adminName) ?>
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

        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4">

            <div>

                <span class="text-xs text-primary font-semibold tracking-wider uppercase">
                    Equipment Management
                </span>

                <h1 class="text-2xl font-bold text-primary tracking-tight mt-1">
                    Manage Equipment
                </h1>

                <p class="text-sm text-on-surface-variant mt-1">
                    Catalog, update status, and manage agricultural machinery and hand tools.
                </p>

            </div>

        </div>



        <!-- =================================================
             SUCCESS NOTIFICATION
        ================================================== -->

        <?php if ($successMessage !== ''): ?>

            <div class="p-4 bg-primary-fixed text-on-primary-fixed rounded-xl border border-primary/20 flex items-center gap-3">

                <span class="material-symbols-outlined">
                    check_circle
                </span>

                <div class="text-sm font-medium">
                    <?= equipment_e($successMessage) ?>
                </div>

            </div>

        <?php endif; ?>



        <!-- =================================================
             ERROR NOTIFICATION
        ================================================== -->

        <?php if ($errorMessage !== ''): ?>

            <div class="p-4 bg-error-container text-on-error-container rounded-xl border border-error/20 flex items-center gap-3">

                <span class="material-symbols-outlined">
                    error
                </span>

                <div class="text-sm font-medium">
                    <?= equipment_e($errorMessage) ?>
                </div>

            </div>

        <?php endif; ?>



        <!-- =================================================
             INVENTORY METRICS
        ================================================== -->

        <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-5">


            <!-- TOTAL INVENTORY -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Total Inventory
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                            <span class="material-symbols-outlined">
                                precision_manufacturing
                            </span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-primary">
                        <?= number_format($totalUnitsCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Registered equipment units
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <span class="text-sm font-semibold text-primary">
                        Total registered units
                    </span>

                </div>

            </div>



            <!-- RESERVED -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Active in Field
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-secondary-fixed flex items-center justify-center text-secondary">

                            <span class="material-symbols-outlined">
                                event_note
                            </span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-secondary">
                        <?= number_format($reservedUnitsCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Reserved equipment units
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <a href="Admin_Reservation.php"
                       class="text-sm font-semibold text-primary hover:underline inline-flex items-center gap-1">

                        View Reservations

                        <span class="material-symbols-outlined text-base">
                            arrow_forward
                        </span>

                    </a>

                </div>

            </div>



            <!-- AVAILABLE -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            In Yard / Ready
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-primary-fixed flex items-center justify-center text-primary">

                            <span class="material-symbols-outlined">
                                warehouse
                            </span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-primary">
                        <?= number_format($availableUnitsCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Functional equipment units
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <span class="text-sm font-semibold text-primary">
                        Available for reservation
                    </span>

                </div>

            </div>



            <!-- MAINTENANCE -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Needs Maintenance
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-error-container flex items-center justify-center text-error">

                            <span class="material-symbols-outlined">
                                build
                            </span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-error">
                        <?= number_format($maintenanceUnitsCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Units under maintenance
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <span class="text-sm font-semibold text-error">
                        Currently unavailable
                    </span>

                </div>

            </div>

        </section>



        <!-- =================================================
             EQUIPMENT CATALOG AND FILTERS
        ================================================== -->

        <section class="bg-surface-container-lowest rounded-xl border border-outline-variant overflow-hidden">


            <!-- SECTION HEADER -->

            <div class="p-6 border-b border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">

                <div class="flex items-center gap-3">

                    <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                        <span class="material-symbols-outlined">
                            inventory_2
                        </span>

                    </div>

                    <div>

                        <h2 class="text-lg font-semibold text-primary">
                            Equipment Catalog
                        </h2>

                        <p class="text-sm text-on-surface-variant mt-0.5">
                            View and manage registered cooperative equipment.
                        </p>

                    </div>

                </div>


                <!-- ADD EQUIPMENT BUTTON -->

                <button
                    type="button"
                    onclick="openEquipmentModal()"
                    class="flex items-center justify-center gap-2 px-4 py-2.5 bg-primary text-on-primary text-sm font-semibold rounded-lg hover:bg-primary-container transition-colors shadow-sm">

                    <span class="material-symbols-outlined text-lg">
                        add
                    </span>

                    Add New Equipment

                </button>

            </div>



            <!-- SEARCH AND FILTER -->

            <div class="p-6">


                <form method="GET" action="Admin_Equipment.php" class="flex flex-col lg:flex-row lg:items-center gap-4">

                    <input
                        type="hidden"
                        name="category"
                        value="<?= equipment_e($selectedCategory) ?>"
                    >


                    <!-- SEARCH INPUT -->

                    <div class="relative flex-1">

                        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-on-surface-variant">

                            <span class="material-symbols-outlined text-xl">
                                search
                            </span>

                        </span>

                        <input
                            name="search"
                            type="text"
                            value="<?= equipment_e($searchQuery) ?>"
                            placeholder="Search by equipment name or code..."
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

                            <option value="available" <?= $selectedStatus === 'available' ? 'selected' : '' ?>>
                                Available
                            </option>

                            <option value="maintenance" <?= $selectedStatus === 'maintenance' ? 'selected' : '' ?>>
                                Maintenance
                            </option>
                            <option value="retired" <?= $selectedStatus === 'retired' ? 'selected' : '' ?>>
                                Retired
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



                <!-- CATEGORY FILTER -->

                <div class="flex items-center gap-2 pt-5 mt-5 border-t border-outline-variant overflow-x-auto pb-1">

                    <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold mr-1 shrink-0">
                        Category:
                    </span>


                    <!-- ALL CATEGORY -->

                    <a
                        href="Admin_Equipment.php?category=all&status=<?= urlencode($selectedStatus) ?>&search=<?= urlencode($searchQuery) ?>"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold shrink-0 transition-colors <?= $selectedCategory === 'all' ? 'bg-primary text-on-primary' : 'bg-surface-container-low text-on-surface border border-outline-variant hover:bg-surface-container' ?>">

                        All

                    </a>


                    <!-- DYNAMIC CATEGORIES -->

                    <?php foreach ($categories as $cat): ?>

                        <a
                            href="Admin_Equipment.php?category=<?= urlencode($cat['category']) ?>&status=<?= urlencode($selectedStatus) ?>&search=<?= urlencode($searchQuery) ?>"
                            class="px-3 py-1.5 rounded-lg text-xs font-semibold shrink-0 transition-colors <?= $selectedCategory === $cat['category'] ? 'bg-primary text-on-primary' : 'bg-surface-container-low text-on-surface border border-outline-variant hover:bg-surface-container' ?>">

                            <?= equipment_e($cat['category']) ?>

                        </a>

                    <?php endforeach; ?>

                </div>

            </div>

        </section>



        <!-- =================================================
             REGISTERED EQUIPMENT TABLE
        ================================================== -->

        <section class="bg-surface-container-lowest rounded-xl border border-outline-variant overflow-hidden">


            <!-- TABLE HEADER -->

            <div class="p-6 border-b border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">

                <div class="flex items-center gap-3">

                    <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                        <span class="material-symbols-outlined">
                            list_alt
                        </span>

                    </div>

                    <div>

                        <h2 class="text-lg font-semibold text-primary">
                            Registered Equipment
                        </h2>

                        <p class="text-sm text-on-surface-variant mt-0.5">
                            Equipment inventory and current condition status.
                        </p>

                    </div>

                </div>


                <span class="text-xs text-on-surface-variant bg-surface-container-low px-3 py-2 rounded-lg border border-outline-variant">

                    Showing <?= count($equipmentList) ?> entries

                </span>

            </div>



            <!-- TABLE -->

            <div class="overflow-x-auto w-full">

                <table class="equipment-table w-full text-left border-collapse min-w-[950px]">

                    <thead>

                        <tr class="border-b border-outline-variant text-on-surface-variant text-xs uppercase tracking-wider bg-surface-container-low">

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">
                                Equipment Code
                            </th>

                            <th class="py-4 px-4 font-semibold">
                                Equipment Name
                            </th>

                            <th class="py-4 px-4 font-semibold">
                                Category
                            </th>

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">
                                Daily Rate
                            </th>

                            <th class="py-4 px-4 font-semibold">
                                Status Overview
                            </th>

                            <th class="py-4 px-4 font-semibold text-center">
                                Equipment Type
                            </th>

                            <th class="py-4 px-4 font-semibold text-center">
                                Actions
                            </th>

                        </tr>

                    </thead>



                    <tbody class="divide-y divide-outline-variant text-sm">


                        <?php if (empty($equipmentList)): ?>

                            <tr>

                                <td colspan="7" class="py-10 text-center text-sm text-on-surface-variant">

                                    <div class="flex flex-col items-center gap-2">

                                        <span class="material-symbols-outlined text-4xl text-outline">
                                            inventory_2
                                        </span>

                                        No equipment found matching your filter criteria.

                                    </div>

                                </td>

                            </tr>


                        <?php else: ?>


                            <?php foreach ($equipmentList as $item): ?>

                                <tr class="hover:bg-surface-container-low transition-colors">


                                    <!-- EQUIPMENT CODE -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <span class="text-xs font-semibold text-primary">
                                            <?= equipment_e($item['equipment_code']) ?>
                                        </span>

                                    </td>



                                    <!-- EQUIPMENT NAME -->

                                    <td class="py-4 px-4">

                                        <div class="flex items-center gap-3">

                                            <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary shrink-0">

                                                <span class="material-symbols-outlined">
                                                    <?= equipment_e(equipment_icon($item['category'], $item['equipment_type'])) ?>
                                                </span>

                                            </div>

                                            <div>

                                                <p class="text-sm font-semibold text-on-surface">
                                                    <?= equipment_e($item['equipment_name']) ?>
                                                </p>

                                                <p class="text-xs text-on-surface-variant mt-0.5">
                                                    <?= equipment_e(($item['description'] ?? '') !== '' ? mb_strimwidth($item['description'], 0, 60, '…') : 'Agricultural Equipment') ?>
                                                </p>

                                            </div>

                                        </div>

                                    </td>



                                    <!-- CATEGORY -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <span class="inline-flex items-center px-3 py-1 rounded-full bg-surface-container text-on-surface-variant text-xs font-medium">

                                            <?= equipment_e($item['category']) ?>

                                        </span>

                                    </td>



                                    <!-- DAILY RATE -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <span class="text-sm font-semibold text-on-surface">
                                            ₱<?= number_format((float)$item['daily_rate'], 2) ?>
                                        </span>

                                        <span class="text-xs text-on-surface-variant">
                                            /day
                                        </span>

                                    </td>



                                    <!-- STATUS OVERVIEW -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <?php if ($item['condition_status'] === 'maintenance'): ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-error-container text-on-error-container text-xs font-medium">
                                                <span class="w-1.5 h-1.5 rounded-full bg-error"></span>
                                                Maintenance
                                            </span>

                                        <?php elseif ($item['condition_status'] === 'retired'): ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-surface-container text-on-surface-variant border border-outline-variant text-xs font-medium">
                                                <span class="w-1.5 h-1.5 rounded-full bg-outline"></span>
                                                Retired
                                            </span>

                                        <?php else: ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-primary-fixed text-on-primary-fixed text-xs font-medium">
                                                <span class="w-1.5 h-1.5 rounded-full bg-primary"></span>
                                                Available
                                            </span>

                                        <?php endif; ?>

                                    </td>



                                    <!-- TOTAL UNITS -->

                                    <td class="py-4 px-4 text-center whitespace-nowrap">

                                        <span class="text-sm text-on-surface">
                                            <?= equipment_e($item['equipment_type']) ?>
                                        </span>

                                    </td>



                                    <!-- ACTIONS -->

                                    <td class="py-4 px-4">

                                        <div class="flex items-center justify-center gap-2">


                                            <!-- TOGGLE STATUS -->

                                            <form method="POST" action="">
<?= csrf_field() ?>

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="update_status"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="equipment_code"
                                                    value="<?= equipment_e($item['equipment_code']) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="condition_status"
                                                    value="<?= $item['condition_status'] === 'good' ? 'maintenance' : 'good' ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    title="Toggle Maintenance Status"
                                                    class="w-9 h-9 rounded-lg flex items-center justify-center text-on-surface-variant hover:bg-surface-container hover:text-primary transition-colors">

                                                    <span class="material-symbols-outlined text-xl">
                                                        sync_alt
                                                    </span>

                                                </button>

                                            </form>



                                            <!-- DELETE EQUIPMENT -->

                                            <form
                                                method="POST"
                                                action=""
                                                onsubmit="return confirm('Are you sure you want to delete this equipment? Equipment with rental history cannot be deleted.');">
<?= csrf_field() ?>

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="delete_equipment"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="equipment_code"
                                                    value="<?= equipment_e($item['equipment_code']) ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    title="Delete Equipment"
                                                    class="w-9 h-9 rounded-lg flex items-center justify-center text-on-surface-variant hover:bg-error-container hover:text-error transition-colors">

                                                    <span class="material-symbols-outlined text-xl">
                                                        delete
                                                    </span>

                                                </button>

                                            </form>

                                        </div>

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

                    Showing <?= count($equipmentList) ?> equipment entries

                </span>

                <span class="text-xs text-on-surface-variant">

                    AgriCoop Equipment Inventory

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
                        Cooperative Equipment Management
                    </span>

                    <span class="text-sm text-on-surface-variant">
                        Manage equipment records, availability, and maintenance status.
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



<!-- =====================================================
     ADD EQUIPMENT MODAL
====================================================== -->

<div
    id="add-equipment-modal"
    class="fixed inset-0 bg-[#191c1b]/50 backdrop-blur-sm z-50 hidden items-center justify-center p-4">


    <div class="bg-surface-container-lowest max-w-lg w-full rounded-xl border border-outline-variant shadow-xl overflow-hidden max-h-[90vh] overflow-y-auto">


        <!-- MODAL HEADER -->

        <div class="p-5 border-b border-outline-variant flex items-center justify-between sticky top-0 bg-white z-10">

            <div class="flex items-center gap-3">

                <div class="w-10 h-10 rounded-lg bg-primary-container text-on-primary flex items-center justify-center">

                    <span class="material-symbols-outlined">
                        add
                    </span>

                </div>

                <div>

                    <h3 class="text-lg font-bold text-primary">
                        Add New Equipment
                    </h3>

                    <p class="text-xs text-on-surface-variant">
                        Register a new equipment type.
                    </p>

                </div>

            </div>


            <button
                type="button"
                onclick="closeEquipmentModal()"
                class="w-9 h-9 rounded-lg hover:bg-surface-container flex items-center justify-center text-on-surface-variant transition-colors">

                <span class="material-symbols-outlined">
                    close
                </span>

            </button>

        </div>



        <!-- MODAL FORM -->

        <form method="POST" action="" class="p-6 space-y-4">
<?= csrf_field() ?>

            <input type="hidden" name="action" value="add_equipment">


            <!-- TYPE CODE -->

            <div>

                <label class="block text-sm font-semibold text-on-surface mb-1.5">
                    Equipment Code
                </label>

                <input
                    type="text"
                    name="equipment_code"
                    maxlength="15"
                    required
                    class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                    placeholder="e.g., EQ-09"
                >

            </div>



            <!-- EQUIPMENT NAME -->

            <div>

                <label class="block text-sm font-semibold text-on-surface mb-1.5">
                    Equipment Name
                </label>

                <input
                    type="text"
                    name="equipment_name"
                    required
                    class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                    placeholder="e.g., Rotary Tiller"
                >

            </div>



            <!-- CATEGORY AND DAILY RATE -->

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">


                <!-- CATEGORY -->

                <div>

                    <label class="block text-sm font-semibold text-on-surface mb-1.5">
                        Category
                    </label>

                    <input
                        type="text"
                        name="category"
                        list="category-options"
                        required
                        class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                        placeholder="e.g., Powered Machinery"
                    >
                    <datalist id="category-options">
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= equipment_e($cat['category']) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>

                </div>



                <!-- DAILY RATE -->

                <div>

                    <label class="block text-sm font-semibold text-on-surface mb-1.5">
                        Daily Rate (₱)
                    </label>

                    <input
                        type="number"
                        step="0.01"
                        min="0.01"
                        name="daily_rate"
                        required
                        class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                        placeholder="350.00"
                    >

                </div>

            </div>



            <!-- EQUIPMENT TYPE -->
            <div>
                <label class="block text-sm font-semibold text-on-surface mb-1.5">
                    Equipment Type
                </label>
                <input
                    type="text"
                    name="equipment_type"
                    required
                    class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                    placeholder="e.g., Agricultural Tractor"
                >
            </div>

            <!-- DESCRIPTION -->

            <div>

                <label class="block text-sm font-semibold text-on-surface mb-1.5">
                    Description
                </label>

                <textarea
                    name="description"
                    rows="3"
                    class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                    placeholder="Enter equipment specifications or description..."
                ></textarea>

            </div>



            <!-- INFORMATION -->

            <div class="p-3 rounded-lg bg-surface-container-low border border-outline-variant">

                <div class="flex items-start gap-2">

                    <span class="material-symbols-outlined text-primary text-xl">
                        info
                    </span>

                    <p class="text-xs text-on-surface-variant leading-relaxed">

                        Each equipment record is one physical unit. New equipment starts as Available and can be set to Maintenance or Retired later.

                    </p>

                </div>

            </div>



            <!-- MODAL FOOTER -->

            <div class="pt-4 border-t border-outline-variant flex justify-end gap-3">

                <button
                    type="button"
                    onclick="closeEquipmentModal()"
                    class="px-4 py-2.5 border border-outline-variant rounded-lg text-sm font-semibold text-on-surface hover:bg-surface-container-low transition-colors">

                    Cancel

                </button>


                <button
                    type="submit"
                    class="px-5 py-2.5 bg-primary text-on-primary rounded-lg text-sm font-semibold hover:bg-primary-container transition-colors shadow-sm">

                    Save Equipment

                </button>

            </div>

        </form>

    </div>

</div>



<!-- =====================================================
     MODAL SCRIPT
====================================================== -->

<script>

const equipmentModal = document.getElementById('add-equipment-modal');

function openEquipmentModal() {

    equipmentModal.classList.remove('hidden');
    equipmentModal.classList.add('flex');

}

function closeEquipmentModal() {

    equipmentModal.classList.add('hidden');
    equipmentModal.classList.remove('flex');

}


// Close when clicking outside the modal

equipmentModal.addEventListener('click', function(event) {

    if (event.target === equipmentModal) {
        closeEquipmentModal();
    }

});


// Close when pressing Escape

document.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {
        closeEquipmentModal();
    }

});

</script>

</body>
</html>