
<?php
// ==========================================================
// AGRICOOP - ADMIN ISSUE & RETURNS
// Database: agri_rental_v2
// Tables: users / equipment / rentals / rental_items
// ==========================================================

require_once __DIR__ . '/auth.php';
require_role('admin');

$adminName = $_SESSION['name'] ?? 'Administrator';

// ==========================================================
// HELPER FUNCTIONS
// ==========================================================

function returns_e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function scalar_int(mysqli $conn, string $sql): int {
    $row = $conn->query($sql)->fetch_row();
    return (int)($row[0] ?? 0);
}

// ==========================================================
// FILTERS
// ==========================================================

$allowedTabs = ['approved', 'issued', 'returned', 'all'];

$tab = $_GET['status'] ?? 'approved';

if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'approved';
}

$searchQuery = trim($_GET['search'] ?? '');

// ==========================================================
// HANDLE ISSUE / RETURN
// ==========================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    csrf_check();

    $action = $_POST['action'] ?? '';
    $ref = trim($_POST['rental_ref'] ?? '');

    $back = in_array($_POST['back'] ?? '', $allowedTabs, true)
        ? $_POST['back']
        : 'approved';

    try {

        if ($ref === '') {
            throw new InvalidArgumentException('Missing rental reference.');
        }

        // ISSUE EQUIPMENT

        if ($action === 'issue') {

            $stmt = $conn->prepare("CALL sp_issue_rental(?)");

            $stmt->bind_param('s', $ref);
            $stmt->execute();

            while ($stmt->more_results()) {
                $stmt->next_result();
            }

            $stmt->close();

            flash('ok', "{$ref} has been issued to the member.");

        }

        // RETURN EQUIPMENT

        elseif ($action === 'return') {

            $returnDate = trim($_POST['return_date'] ?? '');

            $dt = DateTime::createFromFormat('!Y-m-d', $returnDate);

            if (!$dt || $dt->format('Y-m-d') !== $returnDate) {
                throw new InvalidArgumentException('Please enter a valid return date.');
            }


            $stmt = $conn->prepare("CALL sp_return_rental(?, ?)");

            $stmt->bind_param('ss', $ref, $returnDate);
            $stmt->execute();

            $res = $stmt->get_result();

            $summary = $res ? $res->fetch_assoc() : null;

            if ($res) {
                $res->free();
            }

            while ($stmt->more_results()) {
                $stmt->next_result();
            }

            $stmt->close();

            $total = $summary
                ? number_format((float)$summary['total_amount'], 2)
                : null;

            flash(
                'ok',
                "{$ref} marked as returned." .
                ($total !== null
                    ? " Final total: ₱{$total} (late fees included)."
                    : '')
            );

        }

        else {
            throw new InvalidArgumentException('Invalid action.');
        }

    } catch (InvalidArgumentException $e) {

        flash('err', $e->getMessage());

    } catch (mysqli_sql_exception $e) {

        if ((int)$e->getCode() === 1644) {

            flash('err', $e->getMessage());

        } else {

            error_log('Issue/Return error: ' . $e->getMessage());

            flash(
                'err',
                'Unable to process this request. Make sure agri_rental_routines.sql has been imported.'
            );
        }
    }

    header('Location: Admin_Returns.php?status=' . urlencode($back));
    exit();
}

// ==========================================================
// SUMMARY COUNTS
// ==========================================================

$readyCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM rentals WHERE rental_status = 'approved'"
);

$issuedCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM rentals WHERE rental_status = 'issued'"
);

$returnedCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM rentals WHERE rental_status = 'returned'"
);

$overdueCount = scalar_int(
    $conn,
    "SELECT COUNT(*) FROM rentals
     WHERE rental_status = 'issued'
     AND due_date < CURDATE()"
);

// ==========================================================
// RENTAL LIST
// ==========================================================

$sql = "
    SELECT
        r.rental_ref,
        r.pickup_date,
        r.due_date,
        r.rental_status,

        u.full_name AS member_name,
        u.member_id,

        GROUP_CONCAT(
            DISTINCT e.equipment_name
            ORDER BY e.equipment_name
            SEPARATOR ', '
        ) AS equipment_list,

        COUNT(ri.rental_item_id) AS item_count,

        COALESCE(SUM(ri.late_fee), 0) AS late_fees,

        fn_rental_total(r.rental_ref) AS total_amount

    FROM rentals r

    JOIN users u
        ON u.user_id = r.user_id

    JOIN rental_items ri
        ON ri.rental_ref = r.rental_ref

    JOIN equipment e
        ON e.equipment_code = ri.equipment_code

    WHERE r.rental_status IN ('approved', 'issued', 'returned')
";

$types = '';
$params = [];

if ($tab !== 'all') {

    $sql .= " AND r.rental_status = ?";

    $types .= 's';

    $params[] = $tab;
}

if ($searchQuery !== '') {

    $sql .= "
        AND (
            r.rental_ref LIKE ?
            OR u.full_name LIKE ?
            OR u.member_id LIKE ?
            OR e.equipment_name LIKE ?
        )
    ";

    $like = '%' . $searchQuery . '%';

    $types .= 'ssss';

    array_push(
        $params,
        $like,
        $like,
        $like,
        $like
    );
}

$sql .= "
    GROUP BY
        r.rental_ref,
        r.pickup_date,
        r.due_date,
        r.rental_status,
        u.full_name,
        u.member_id

    ORDER BY
        FIELD(r.rental_status, 'issued', 'approved', 'returned'),
        r.due_date ASC,
        r.rental_ref ASC
";

$rentals = q_all($conn, $sql, $types, $params);

$today = date('Y-m-d');

// ==========================================================
// TAB LABELS
// ==========================================================

$tabLabels = [
    'approved' => 'Ready to Issue',
    'issued'   => 'Currently Issued',
    'returned' => 'Returned',
    'all'      => 'All'
];

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>AgriCoop Admin - Issue &amp; Returns</title>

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

html {
    overflow-y: scroll;
    scrollbar-gutter: stable;
}

body {
    overflow-x: hidden;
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

            <a href="Admin_Dashboard.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">dashboard</span>
                <span>Dashboard</span>

            </a>

            <a href="Admin_Equipment.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">agriculture</span>
                <span>Manage Equipment</span>

            </a>

            <a href="Admin_Reservation.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">event_note</span>
                <span>Manage Reservations</span>

            </a>

            <!-- ACTIVE: ISSUE & RETURNS -->

            <a href="Admin_Returns.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg bg-surface-container text-primary text-sm font-semibold border-l-4 border-primary">

                <span class="material-symbols-outlined" style="font-variation-settings: 'FILL' 1;">
                    assignment_return
                </span>

                <span>Issue &amp; Returns</span>

            </a>

            <a href="Admin_Members.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">group</span>
                <span>Manage Members</span>

            </a>

        </nav>

    </div>

    <!-- SIDEBAR BOTTOM -->

    <div class="flex flex-col gap-2 pt-4 border-t border-outline-variant">

        <div class="flex items-center px-3 py-2 rounded-lg bg-surface-container-low">

            <div class="flex items-center gap-2 overflow-hidden">

                <span class="material-symbols-outlined text-primary">badge</span>

                <div class="flex flex-col overflow-hidden">

                    <span class="text-xs font-semibold text-on-surface truncate">
                        <?= returns_e($adminName) ?>
                    </span>

                    <span class="text-[11px] text-outline truncate">
                        System Administrator
                    </span>

                </div>

            </div>

        </div>

        <a href="logout.php"
           class="w-full flex items-center gap-3 px-3 py-2 rounded-lg text-error text-sm hover:bg-error-container/40 transition-colors">

            <span class="material-symbols-outlined">logout</span>
            <span>Logout</span>

        </a>

    </div>

</aside>

<!-- =====================================================
     MAIN CONTENT
====================================================== -->

<div class="flex-1 min-w-0 md:ml-64 flex flex-col min-h-screen">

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
                        <?= returns_e($adminName) ?>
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
                    Equipment Handover
                </span>

                <h1 class="text-2xl font-bold text-primary tracking-tight mt-1">
                    Issue &amp; Returns
                </h1>

                <p class="text-sm text-on-surface-variant mt-1">
                    Hand approved equipment to members and record returns. Late fees are calculated automatically.
                </p>

            </div>

        </div>

        <!-- FLASH MESSAGES -->

        <?= flash_html() ?>

        <!-- SUMMARY CARDS -->

        <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-5">

            <?php
            $cards = [
                [
                    'Ready to Issue',
                    $readyCount,
                    'outbox',
                    'bg-surface-container',
                    'text-primary',
                    'Approved rentals waiting for handover'
                ],
                [
                    'Currently Issued',
                    $issuedCount,
                    'agriculture',
                    'bg-primary-fixed',
                    'text-primary',
                    'Equipment currently with members'
                ],
                [
                    'Overdue',
                    $overdueCount,
                    'warning',
                    'bg-error-container',
                    'text-error',
                    'Issued rentals past their due date'
                ],
                [
                    'Returned',
                    $returnedCount,
                    'assignment_turned_in',
                    'bg-primary-fixed',
                    'text-primary',
                    'Completed equipment returns'
                ]
            ];

            foreach ($cards as [$label, $value, $icon, $iconBg, $color, $description]):
            ?>

                <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                    <div>

                        <div class="flex items-center justify-between mb-4">

                            <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                                <?= returns_e($label) ?>
                            </span>

                            <div class="w-10 h-10 rounded-lg <?= $iconBg ?> flex items-center justify-center <?= $color ?>">

                                <span class="material-symbols-outlined">
                                    <?= returns_e($icon) ?>
                                </span>

                            </div>

                        </div>

                        <div class="text-3xl font-bold <?= $color ?>">
                            <?= number_format((int)$value) ?>
                        </div>

                        <p class="text-sm text-on-surface-variant mt-1">
                            <?= returns_e($description) ?>
                        </p>

                    </div>

                    <div class="mt-6 pt-4 border-t border-outline-variant">

                        <span class="text-sm font-semibold <?= $color ?>">
                            <?= returns_e($label) ?> records
                        </span>

                    </div>

                </div>

            <?php endforeach; ?>

        </section>

        <!-- SEARCH AND FILTERS -->

        <section class="bg-surface-container-lowest rounded-xl border border-outline-variant overflow-hidden">

            <div class="p-6 border-b border-outline-variant flex items-center gap-3">

                <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                    <span class="material-symbols-outlined">filter_list</span>

                </div>

                <div>

                    <h2 class="text-lg font-semibold text-primary">
                        Rental Records
                    </h2>

                    <p class="text-sm text-on-surface-variant mt-0.5">
                        Search and filter equipment handovers and returns.
                    </p>

                </div>

            </div>

            <div class="p-6 space-y-4">

                <!-- SEARCH FORM -->

                <form method="GET" action="Admin_Returns.php"
                      class="flex flex-col lg:flex-row lg:items-center gap-4">

                    <input type="hidden" name="status" value="<?= returns_e($tab) ?>">

                    <div class="relative flex-1">

                        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-on-surface-variant">

                            <span class="material-symbols-outlined text-xl">search</span>

                        </span>

                        <input
                            type="text"
                            name="search"
                            value="<?= returns_e($searchQuery) ?>"
                            placeholder="Search reference, member, or equipment..."
                            class="w-full pl-10 pr-4 py-2.5 bg-background text-on-surface border border-outline-variant rounded-lg focus:border-primary focus:ring-2 focus:ring-primary/20 text-sm"
                        >

                    </div>

                    <button
                        type="submit"
                        class="px-5 py-2.5 bg-surface-container text-primary rounded-lg border border-outline-variant text-sm font-semibold hover:bg-surface-container-high transition-colors">

                        Search

                    </button>

                    <?php if ($searchQuery !== ''): ?>

                        <a href="Admin_Returns.php?status=<?= urlencode($tab) ?>"
                           class="px-5 py-2.5 text-on-surface-variant text-sm font-semibold hover:bg-surface-container-low rounded-lg text-center">

                            Clear Search

                        </a>

                    <?php endif; ?>

                </form>

                <!-- STATUS FILTERS -->

                <div class="flex items-center gap-2 overflow-x-auto">

                    <?php foreach ($tabLabels as $value => $label): ?>

                        <a
                            href="Admin_Returns.php?status=<?= urlencode($value) ?>&search=<?= urlencode($searchQuery) ?>"
                            class="px-3 py-2 rounded-lg text-xs font-semibold whitespace-nowrap transition-colors <?= $tab === $value ? 'bg-primary text-on-primary' : 'bg-surface-container-low text-on-surface border border-outline-variant hover:bg-surface-container' ?>">

                            <?= returns_e($label) ?>

                        </a>

                    <?php endforeach; ?>

                </div>

            </div>

        </section>

        <!-- RENTAL TABLE -->

        <section class="bg-surface-container-lowest rounded-xl border border-outline-variant overflow-hidden">

            <!-- TABLE HEADER -->

            <div class="p-6 border-b border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">

                <div class="flex items-center gap-3">

                    <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                        <span class="material-symbols-outlined">
                            assignment
                        </span>

                    </div>

                    <div>

                        <h2 class="text-lg font-semibold text-primary">
                            <?= returns_e($tabLabels[$tab]) ?>
                        </h2>

                        <p class="text-sm text-on-surface-variant mt-0.5">
                            Equipment issue and return transaction records.
                        </p>

                    </div>

                </div>

                <span class="text-xs text-on-surface-variant bg-surface-container-low px-3 py-2 rounded-lg border border-outline-variant">

                    Showing <?= count($rentals) ?> entries

                </span>

            </div>

            <!-- TABLE CONTENT -->

            <div class="overflow-x-auto w-full">

                <table class="reservation-table w-full text-left border-collapse min-w-[1000px]">

                    <thead>

                        <tr class="border-b border-outline-variant text-on-surface-variant text-xs uppercase tracking-wider bg-surface-container-low">

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">
                                Reference #
                            </th>

                            <th class="py-4 px-4 font-semibold">
                                Member
                            </th>

                            <th class="py-4 px-4 font-semibold">
                                Equipment
                            </th>

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">
                                Pickup
                            </th>

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">
                                Due
                            </th>

                            <th class="py-4 px-4 font-semibold">
                                Status
                            </th>

                            <th class="py-4 px-4 font-semibold text-right whitespace-nowrap">
                                Total
                            </th>

                            <th class="py-4 px-4 font-semibold text-center">
                                Action
                            </th>

                        </tr>

                    </thead>

                    <tbody class="divide-y divide-outline-variant text-sm">

                    <?php if (empty($rentals)): ?>

                        <tr>

                            <td colspan="8" class="py-10 text-center text-sm text-on-surface-variant">

                                <div class="flex flex-col items-center gap-2">

                                    <span class="material-symbols-outlined text-4xl text-outline">
                                        inventory_2
                                    </span>

                                    Nothing to show here.

                                </div>

                            </td>

                        </tr>

                    <?php else: ?>

                        <?php foreach ($rentals as $row):

                            $isOverdue =
                                $row['rental_status'] === 'issued'
                                && $row['due_date'] < $today;

                            $daysLate = $isOverdue
                                ? (int)((strtotime($today) - strtotime($row['due_date'])) / 86400)
                                : 0;

                        ?>

                        <tr class="hover:bg-surface-container-low transition-colors">

                            <!-- REFERENCE -->

                            <td class="py-4 px-4 whitespace-nowrap">

                                <span class="text-xs font-semibold text-primary">
                                    <?= returns_e($row['rental_ref']) ?>
                                </span>

                            </td>

                            <!-- MEMBER -->

                            <td class="py-4 px-4">

                                <p class="text-sm font-semibold text-on-surface">
                                    <?= returns_e($row['member_name']) ?>
                                </p>

                                <p class="text-xs text-on-surface-variant mt-0.5">
                                    <?= returns_e($row['member_id']) ?>
                                </p>

                            </td>

                            <!-- EQUIPMENT -->

                            <td class="py-4 px-4">

                                <p class="text-sm text-on-surface">
                                    <?= returns_e($row['equipment_list']) ?>
                                </p>

                                <p class="text-xs text-on-surface-variant mt-0.5">
                                    <?= (int)$row['item_count'] ?> item(s)
                                </p>

                            </td>

                            <!-- PICKUP DATE -->

                            <td class="py-4 px-4 whitespace-nowrap text-on-surface">

                                <?= returns_e($row['pickup_date']) ?>

                            </td>

                            <!-- DUE DATE -->

                            <td class="py-4 px-4 whitespace-nowrap">

                                <span class="<?= $isOverdue ? 'text-error font-semibold' : 'text-on-surface' ?>">

                                    <?= returns_e($row['due_date']) ?>

                                </span>

                                <?php if ($isOverdue): ?>

                                    <p class="text-xs text-error mt-0.5">
                                        <?= $daysLate ?> day(s) overdue
                                    </p>

                                <?php endif; ?>

                            </td>

                            <!-- STATUS -->

                            <td class="py-4 px-4 whitespace-nowrap">

                                <?php if ($row['rental_status'] === 'approved'): ?>

                                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-primary-fixed text-on-primary-fixed text-xs font-medium">

                                        <span class="w-1.5 h-1.5 rounded-full bg-primary"></span>
                                        Approved

                                    </span>

                                <?php elseif ($row['rental_status'] === 'issued'): ?>

                                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-secondary-fixed text-on-secondary-fixed text-xs font-medium">

                                        <span class="w-1.5 h-1.5 rounded-full bg-secondary"></span>
                                        Checked Out

                                    </span>

                                <?php else: ?>

                                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-surface-container text-primary border border-outline-variant text-xs font-medium">

                                        <span class="w-1.5 h-1.5 rounded-full bg-primary-container"></span>
                                        Returned

                                    </span>

                                <?php endif; ?>

                            </td>

                            <!-- TOTAL -->

                            <td class="py-4 px-4 text-right whitespace-nowrap">

                                <span class="text-sm font-semibold text-on-surface">

                                    ₱<?= number_format((float)$row['total_amount'], 2) ?>

                                </span>

                                <?php if ((float)$row['late_fees'] > 0): ?>

                                    <p class="text-xs text-error mt-0.5">

                                        incl. ₱<?= number_format((float)$row['late_fees'], 2) ?> late fee

                                    </p>

                                <?php endif; ?>

                            </td>

                            <!-- ACTIONS -->

                            <td class="py-4 px-4">

                                <div class="flex items-center justify-center">

                                <?php if ($row['rental_status'] === 'approved'): ?>

                                    <!-- ISSUE BUTTON -->

                                    <form
                                        method="POST"
                                        action="Admin_Returns.php"
                                        onsubmit="return confirm('Issue this equipment to the member?');"
                                    >

                                        <?= csrf_field() ?>

                                        <input type="hidden" name="action" value="issue">

                                        <input
                                            type="hidden"
                                            name="rental_ref"
                                            value="<?= returns_e($row['rental_ref']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="back"
                                            value="<?= returns_e($tab) ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="px-3 py-2 bg-primary text-on-primary rounded-lg text-xs font-semibold hover:bg-primary-container transition-colors flex items-center gap-1.5"
                                        >

                                            <span class="material-symbols-outlined text-base">
                                                outbox
                                            </span>

                                            Issue

                                        </button>

                                    </form>

                                <?php elseif ($row['rental_status'] === 'issued'): ?>

                                    <!-- RETURN FORM -->

                                    <form
                                        method="POST"
                                        action="Admin_Returns.php"
                                        class="flex items-center gap-2"
                                        onsubmit="return confirm('Record this return? Late fees will be calculated.');"
                                    >

                                        <?= csrf_field() ?>

                                        <input type="hidden" name="action" value="return">

                                        <input
                                            type="hidden"
                                            name="rental_ref"
                                            value="<?= returns_e($row['rental_ref']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="back"
                                            value="<?= returns_e($tab) ?>"
                                        >

                                        <input
                                            type="date"
                                            name="return_date"
                                            required
                                            value="<?= returns_e($today) ?>"
                                            min="<?= returns_e($row['pickup_date']) ?>"
                                            class="px-2 py-1.5 bg-background border border-outline-variant rounded-lg text-xs"
                                        >

                                        <button
                                            type="submit"
                                            class="px-3 py-2 bg-secondary text-white rounded-lg text-xs font-semibold hover:opacity-90 transition-opacity flex items-center gap-1.5"
                                        >

                                            <span class="material-symbols-outlined text-base">
                                                assignment_return
                                            </span>

                                            Return

                                        </button>

                                    </form>

                                <?php else: ?>

                                    <span class="text-xs text-on-surface-variant">
                                        Completed
                                    </span>

                                <?php endif; ?>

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
                    Showing <?= count($rentals) ?> rental entries
                </span>

                <span class="text-xs text-on-surface-variant">
                    AgriCoop Equipment Handover Records
                </span>

            </div>

        </section>

        <!-- SYSTEM INFORMATION -->

        <section class="p-4 rounded-xl bg-surface-container-low border border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">

            <div class="flex items-center gap-3">

                <div class="w-9 h-9 rounded-lg bg-surface-container flex items-center justify-center text-primary flex-shrink-0">

                    <span class="material-symbols-outlined text-lg">
                        admin_panel_settings
                    </span>

                </div>

                <div>

                    <span class="text-sm font-semibold text-primary block">
                        Equipment Handover Management
                    </span>

                    <span class="text-sm text-on-surface-variant">
                        Monitor equipment issuance, returns, and automatically calculated late fees.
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
