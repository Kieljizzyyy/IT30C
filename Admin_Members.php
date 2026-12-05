
<?php
// ==========================================================
// AGRICOOP - ADMIN MEMBER MANAGEMENT
// Members are rows in `users` with role = member
// Database: agri_rental_v2
// Tables: users / equipment / rentals / rental_items
// ==========================================================

require_once __DIR__ . '/auth.php';
require_role('admin');

$user_id   = (int)($_SESSION['user_id'] ?? 0);
$adminName = $_SESSION['name'] ?? 'Administrator';

// ==========================================================
// HELPER FUNCTIONS
// ==========================================================

function member_scalar_int(mysqli $conn, string $sql): int {
    $row = $conn->query($sql)->fetch_row();
    return (int)($row[0] ?? 0);
}

function member_e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// ==========================================================
// SESSION MESSAGES
// ==========================================================

$successMessage = $_SESSION['member_success'] ?? '';
$errorMessage   = $_SESSION['member_error'] ?? '';

unset($_SESSION['member_success'], $_SESSION['member_error']);

// ==========================================================
// HANDLE POST ACTIONS
// ==========================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    csrf_check();

    $action = $_POST['action'] ?? '';

    // ------------------------------------------------------
    // ADD MEMBER
    // ------------------------------------------------------

    if ($action === 'add_member') {

        $memberId   = strtoupper(trim($_POST['member_id'] ?? ''));
        $memberName = trim($_POST['member_name'] ?? '');
        $contact    = trim($_POST['contact'] ?? '');
        $username   = trim($_POST['username'] ?? '');
        $password   = $_POST['password'] ?? '';

        if (
            $memberId === '' ||
            $memberName === '' ||
            $contact === '' ||
            $username === '' ||
            $password === ''
        ) {

            $errorMessage = "Please complete all required fields.";

        } elseif (strlen($memberId) > 15) {

            $errorMessage = "Member ID must be 15 characters or fewer.";

        } elseif (strlen($memberName) > 120) {

            $errorMessage = "Member name must be 120 characters or fewer.";

        } elseif (strlen($contact) > 25) {

            $errorMessage = "Contact number must be 25 characters or fewer.";

        } elseif (strlen($username) > 50) {

            $errorMessage = "Username must be 50 characters or fewer.";

        } elseif (strlen($password) < 8) {

            $errorMessage = "Password must contain at least 8 characters.";

        } else {

            try {

                $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $conn->prepare("
                    INSERT INTO users
                        (
                            member_id,
                            username,
                            password_hash,
                            role,
                            full_name,
                            contact,
                            status
                        )
                    VALUES
                        (?, ?, ?, 'member', ?, ?, 'active')
                ");

                $stmt->bind_param(
                    'sssss',
                    $memberId,
                    $username,
                    $passwordHash,
                    $memberName,
                    $contact
                );

                $stmt->execute();
                $stmt->close();

                $successMessage = "Member account created successfully!";

            } catch (mysqli_sql_exception $e) {

                error_log('Add member error: ' . $e->getMessage());

                $errorMessage = ((int)$e->getCode() === 1062)
                    ? "Member ID or username already exists."
                    : "Unable to register member. Please try again.";
            }
        }

    // ------------------------------------------------------
    // UPDATE MEMBER STATUS
    // ------------------------------------------------------

    } elseif ($action === 'update_status') {

        $memberId  = trim($_POST['member_id'] ?? '');
        $newStatus = $_POST['status'] ?? '';

        if ($memberId === '') {

            $errorMessage = "Invalid member ID.";

        } elseif (!in_array($newStatus, ['active', 'inactive'], true)) {

            $errorMessage = "Invalid account status.";

        } else {

            try {

                $stmt = $conn->prepare("
                    UPDATE users
                    SET status = ?
                    WHERE member_id = ?
                      AND role = 'member'
                ");

                $stmt->bind_param('ss', $newStatus, $memberId);
                $stmt->execute();

                $changed = $stmt->affected_rows;

                $stmt->close();

                if ($changed > 0) {

                    $successMessage = "Member status updated to " . ucfirst($newStatus) . ".";

                } else {

                    $successMessage = "No changes were needed or the member was not found.";
                }

            } catch (mysqli_sql_exception $e) {

                error_log('Member status error: ' . $e->getMessage());

                $errorMessage = "Unable to update member status.";
            }
        }

    // ------------------------------------------------------
    // DELETE MEMBER
    // Members with rental history cannot be deleted.
    // Deactivate those accounts instead.
    // ------------------------------------------------------

    } elseif ($action === 'delete_member') {

        $memberId = trim($_POST['member_id'] ?? '');

        if ($memberId === '') {

            $errorMessage = "Invalid member ID.";

        } else {

            try {

                $stmt = $conn->prepare("
                    DELETE FROM users
                    WHERE member_id = ?
                      AND role = 'member'
                      AND NOT EXISTS (
                          SELECT 1
                          FROM rentals
                          WHERE rentals.user_id = users.user_id
                      )
                ");

                $stmt->bind_param('s', $memberId);
                $stmt->execute();

                $deleted = $stmt->affected_rows;

                $stmt->close();

                if ($deleted > 0) {

                    $successMessage = "Member account deleted successfully.";

                } else {

                    $errorMessage = "Member not found or has existing rental records. Set the account to Inactive instead.";
                }

            } catch (mysqli_sql_exception $e) {

                error_log('Delete member error: ' . $e->getMessage());

                $errorMessage = "Unable to delete this member. Set the account to Inactive instead.";
            }
        }

    } else {

        $errorMessage = "Invalid action.";
    }

    // ------------------------------------------------------
    // POST-REDIRECT-GET
    // Prevents duplicate form submissions on refresh.
    // ------------------------------------------------------

    $_SESSION['member_success'] = $successMessage;
    $_SESSION['member_error']   = $errorMessage;

    header('Location: Admin_Members.php');
    exit();
}

// ==========================================================
// SEARCH MEMBERS
// ==========================================================

$searchQuery = trim($_GET['search'] ?? '');

$sql = "
    SELECT
        user_id,
        member_id,
        full_name AS member_name,
        contact,
        username,
        status
    FROM users
    WHERE role = 'member'
";

$types = '';
$params = [];

if ($searchQuery !== '') {

    $sql .= "
        AND (
            member_id LIKE ?
            OR full_name LIKE ?
            OR contact LIKE ?
            OR username LIKE ?
            OR email LIKE ?
        )
    ";

    $like = '%' . $searchQuery . '%';

    $types = 'sssss';
    $params = [$like, $like, $like, $like, $like];
}

$sql .= " ORDER BY member_id ASC";

$membersList = q_all($conn, $sql, $types, $params);

// ==========================================================
// MEMBER STATISTICS
// ==========================================================

$totalMembersCount = member_scalar_int(
    $conn,
    "SELECT COUNT(*) FROM users WHERE role = 'member'"
);

$activeMembersCount = member_scalar_int(
    $conn,
    "SELECT COUNT(*) FROM users WHERE role = 'member' AND status = 'active'"
);

$inactiveMembersCount = member_scalar_int(
    $conn,
    "SELECT COUNT(*) FROM users WHERE role = 'member' AND status = 'inactive'"
);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>AgriCoop Admin - Manage Members</title>

<link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet">

<link href="https://fonts.googleapis.com" rel="preconnect">
<link crossorigin href="https://fonts.gstatic.com" rel="preconnect">

<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&family=Work+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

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

.member-table tbody tr {
    transition: background-color .2s ease;
}

.member-table tbody tr:hover {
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

            <a href="Admin_Returns.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-on-surface-variant text-sm hover:bg-surface-container-low transition-colors">

                <span class="material-symbols-outlined">assignment_return</span>
                <span>Issue &amp; Returns</span>

            </a>

            <a href="Admin_Members.php"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg bg-surface-container text-primary text-sm font-semibold border-l-4 border-primary">

                <span class="material-symbols-outlined" style="font-variation-settings: 'FILL' 1;">
                    group
                </span>

                <span>Manage Members</span>

            </a>

        </nav>

    </div>

    <div class="flex flex-col gap-2 pt-4 border-t border-outline-variant">

        <div class="flex items-center px-3 py-2 rounded-lg bg-surface-container-low">

            <div class="flex items-center gap-2 overflow-hidden">

                <span class="material-symbols-outlined text-primary">badge</span>

                <div class="flex flex-col overflow-hidden">

                    <span class="text-xs font-semibold text-on-surface truncate">
                        <?= member_e($adminName) ?>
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

<div class="flex-1 md:ml-64 flex flex-col min-h-screen">

    <header class="flex justify-between items-center h-16 px-6 w-full bg-surface-container-lowest border-b border-outline-variant sticky top-0 z-20">

        <div class="flex items-center gap-4">

            <span class="text-xs font-semibold uppercase tracking-wider text-primary">
                AgriCoop Administration
            </span>

        </div>

        <div class="flex items-center gap-3">

            <div class="flex items-center gap-2.5 px-3 py-1.5 rounded-lg bg-surface-container-low border border-outline-variant">

                <div class="w-8 h-8 rounded-full bg-primary-container text-on-primary flex items-center justify-center">

                    <span class="material-symbols-outlined text-[20px]">person</span>

                </div>

                <div class="flex flex-col text-left">

                    <span class="text-sm font-semibold text-on-surface leading-tight">
                        <?= member_e($adminName) ?>
                    </span>

                    <span class="text-[11px] text-on-surface-variant">
                        Administrator
                    </span>

                </div>

            </div>

        </div>

    </header>

    <main class="flex-1 p-6 md:p-8 space-y-8 max-w-7xl w-full mx-auto">

        <!-- PAGE TITLE -->

        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4">

            <div>

                <span class="text-xs text-primary font-semibold tracking-wider uppercase">
                    Member Management
                </span>

                <h1 class="text-2xl font-bold text-primary tracking-tight mt-1">
                    Manage Members
                </h1>

                <p class="text-sm text-on-surface-variant mt-1">
                    Manage cooperative farmer accounts, member information, and account status.
                </p>

            </div>

        </div>

        <!-- SUCCESS MESSAGE -->

        <?php if ($successMessage !== ''): ?>

            <div class="p-4 bg-primary-fixed text-on-primary-fixed rounded-xl border border-primary/20 flex items-center gap-3">

                <span class="material-symbols-outlined">check_circle</span>

                <div class="text-sm font-medium">
                    <?= member_e($successMessage) ?>
                </div>

            </div>

        <?php endif; ?>

        <!-- ERROR MESSAGE -->

        <?php if ($errorMessage !== ''): ?>

            <div class="p-4 bg-error-container text-on-error-container rounded-xl border border-error/20 flex items-center gap-3">

                <span class="material-symbols-outlined">error</span>

                <div class="text-sm font-medium">
                    <?= member_e($errorMessage) ?>
                </div>

            </div>

        <?php endif; ?>

        <!-- MEMBER STATISTICS -->

        <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-5">

            <!-- TOTAL MEMBERS -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Total Members
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                            <span class="material-symbols-outlined">groups</span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-primary">
                        <?= number_format($totalMembersCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Registered cooperative members
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <span class="text-sm font-semibold text-primary">
                        Total registered accounts
                    </span>

                </div>

            </div>

            <!-- ACTIVE MEMBERS -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Active Members
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-primary-fixed flex items-center justify-center text-primary">

                            <span class="material-symbols-outlined">person_check</span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-primary">
                        <?= number_format($activeMembersCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Members with active accounts
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <span class="text-sm font-semibold text-primary">
                        Currently active
                    </span>

                </div>

            </div>

            <!-- INACTIVE MEMBERS -->

            <div class="bg-surface-container-lowest p-6 rounded-xl border border-outline-variant flex flex-col justify-between hover:border-primary transition-all">

                <div>

                    <div class="flex items-center justify-between mb-4">

                        <span class="text-xs text-on-surface-variant uppercase tracking-wider font-semibold">
                            Inactive Members
                        </span>

                        <div class="w-10 h-10 rounded-lg bg-error-container flex items-center justify-center text-error">

                            <span class="material-symbols-outlined">person_off</span>

                        </div>

                    </div>

                    <div class="text-3xl font-bold text-error">
                        <?= number_format($inactiveMembersCount) ?>
                    </div>

                    <p class="text-sm text-on-surface-variant mt-1">
                        Deactivated member accounts
                    </p>

                </div>

                <div class="mt-6 pt-4 border-t border-outline-variant">

                    <span class="text-sm font-semibold text-error">
                        Currently inactive
                    </span>

                </div>

            </div>

        </section>

        <!-- MEMBER DIRECTORY AND SEARCH -->

        <section class="bg-surface-container-lowest rounded-xl border border-outline-variant overflow-hidden">

            <div class="p-6 border-b border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">

                <div class="flex items-center gap-3">

                    <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                        <span class="material-symbols-outlined">group</span>

                    </div>

                    <div>

                        <h2 class="text-lg font-semibold text-primary">
                            Member Directory
                        </h2>

                        <p class="text-sm text-on-surface-variant mt-0.5">
                            Search and manage registered cooperative members.
                        </p>

                    </div>

                </div>

                <button
                    type="button"
                    onclick="openMemberModal()"
                    class="flex items-center justify-center gap-2 px-4 py-2.5 bg-primary text-on-primary text-sm font-semibold rounded-lg hover:bg-primary-container transition-colors shadow-sm">

                    <span class="material-symbols-outlined text-lg">person_add</span>
                    Add New Member

                </button>

            </div>

            <!-- SEARCH -->

            <div class="p-6">

                <form method="GET" action="Admin_Members.php" class="flex flex-col lg:flex-row lg:items-center gap-4">

                    <div class="relative flex-1">

                        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-on-surface-variant">

                            <span class="material-symbols-outlined text-xl">search</span>

                        </span>

                        <input
                            name="search"
                            type="text"
                            value="<?= member_e($searchQuery) ?>"
                            placeholder="Search by member ID, name, contact, or username..."
                            class="w-full pl-10 pr-4 py-2.5 bg-background text-on-surface border border-outline-variant rounded-lg focus:border-primary focus:ring-2 focus:ring-primary/20 text-sm"
                        >

                    </div>

                    <button
                        type="submit"
                        class="px-5 py-2.5 bg-surface-container text-primary rounded-lg border border-outline-variant text-sm font-semibold hover:bg-surface-container-high transition-colors">

                        Search

                    </button>

                    <?php if ($searchQuery !== ''): ?>

                        <a href="Admin_Members.php"
                           class="px-5 py-2.5 text-on-surface-variant text-sm font-semibold hover:bg-surface-container-low rounded-lg text-center">

                            Clear Search

                        </a>

                    <?php endif; ?>

                </form>

            </div>

        </section>

        <!-- REGISTERED MEMBERS TABLE -->

        <section class="bg-surface-container-lowest rounded-xl border border-outline-variant overflow-hidden">

            <div class="p-6 border-b border-outline-variant flex flex-col sm:flex-row sm:items-center justify-between gap-3">

                <div class="flex items-center gap-3">

                    <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary">

                        <span class="material-symbols-outlined">list_alt</span>

                    </div>

                    <div>

                        <h2 class="text-lg font-semibold text-primary">
                            Registered Members
                        </h2>

                        <p class="text-sm text-on-surface-variant mt-0.5">
                            Member profiles and account information.
                        </p>

                    </div>

                </div>

                <span class="text-xs text-on-surface-variant bg-surface-container-low px-3 py-2 rounded-lg border border-outline-variant">

                    Showing <?= count($membersList) ?> entries

                </span>

            </div>

            <div class="overflow-x-auto w-full">

                <table class="member-table w-full text-left border-collapse min-w-[950px]">

                    <thead>

                        <tr class="border-b border-outline-variant text-on-surface-variant text-xs uppercase tracking-wider bg-surface-container-low">

                            <th class="py-4 px-4 font-semibold whitespace-nowrap">Member ID</th>
                            <th class="py-4 px-4 font-semibold">Member Name</th>
                            <th class="py-4 px-4 font-semibold">Contact Number</th>
                            <th class="py-4 px-4 font-semibold">Username</th>
                            <th class="py-4 px-4 font-semibold">Account Status</th>
                            <th class="py-4 px-4 font-semibold text-center">Actions</th>

                        </tr>

                    </thead>

                    <tbody class="divide-y divide-outline-variant text-sm">

                        <?php if (empty($membersList)): ?>

                            <tr>

                                <td colspan="6" class="py-10 text-center text-sm text-on-surface-variant">

                                    <div class="flex flex-col items-center gap-2">

                                        <span class="material-symbols-outlined text-4xl text-outline">
                                            group_off
                                        </span>

                                        No members found matching your search criteria.

                                    </div>

                                </td>

                            </tr>

                        <?php else: ?>

                            <?php foreach ($membersList as $member): ?>

                                <tr class="hover:bg-surface-container-low transition-colors">

                                    <!-- MEMBER ID -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <span class="text-xs font-semibold text-primary">
                                            <?= member_e($member['member_id']) ?>
                                        </span>

                                    </td>

                                    <!-- MEMBER NAME -->

                                    <td class="py-4 px-4">

                                        <div class="flex items-center gap-3">

                                            <div class="w-10 h-10 rounded-lg bg-surface-container flex items-center justify-center text-primary shrink-0">

                                                <span class="material-symbols-outlined">person</span>

                                            </div>

                                            <div>

                                                <p class="text-sm font-semibold text-on-surface">
                                                    <?= member_e($member['member_name']) ?>
                                                </p>

                                                <p class="text-xs text-on-surface-variant mt-0.5">
                                                    Cooperative Member
                                                </p>

                                            </div>

                                        </div>

                                    </td>

                                    <!-- CONTACT -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <span class="text-sm text-on-surface">
                                            <?= member_e($member['contact']) ?>
                                        </span>

                                    </td>

                                    <!-- USERNAME -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <span class="text-xs font-medium text-on-surface-variant">
                                            <?= member_e($member['username']) ?>
                                        </span>

                                    </td>

                                    <!-- STATUS -->

                                    <td class="py-4 px-4 whitespace-nowrap">

                                        <?php if ($member['status'] === 'active'): ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-primary-fixed text-on-primary-fixed text-xs font-medium">

                                                <span class="w-1.5 h-1.5 rounded-full bg-primary"></span>
                                                Active

                                            </span>

                                        <?php else: ?>

                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-error-container text-on-error-container text-xs font-medium">

                                                <span class="w-1.5 h-1.5 rounded-full bg-error"></span>
                                                Inactive

                                            </span>

                                        <?php endif; ?>

                                    </td>

                                    <!-- ACTIONS -->

                                    <td class="py-4 px-4">

                                        <div class="flex items-center justify-center gap-2">

                                            <!-- UPDATE STATUS -->

                                            <form method="POST" action="Admin_Members.php" class="flex items-center gap-1">

                                                <?= csrf_field() ?>

                                                <input type="hidden" name="action" value="update_status">

                                                <input
                                                    type="hidden"
                                                    name="member_id"
                                                    value="<?= member_e($member['member_id']) ?>"
                                                >

                                                <select
                                                    name="status"
                                                    aria-label="Select member status"
                                                    class="text-xs border border-outline-variant rounded-lg px-2 py-2 bg-background text-on-surface focus:border-primary focus:ring-2 focus:ring-primary/20">

                                                    <option value="active"
                                                        <?= $member['status'] === 'active' ? 'selected' : '' ?>>
                                                        Active
                                                    </option>

                                                    <option value="inactive"
                                                        <?= $member['status'] === 'inactive' ? 'selected' : '' ?>>
                                                        Inactive
                                                    </option>

                                                </select>

                                                <button
                                                    type="submit"
                                                    title="Save Member Status"
                                                    class="w-9 h-9 rounded-lg flex items-center justify-center bg-primary text-on-primary hover:bg-primary-container transition-colors">

                                                    <span class="material-symbols-outlined text-lg">save</span>

                                                </button>

                                            </form>

                                            <!-- DELETE MEMBER -->

                                            <form
                                                method="POST"
                                                action="Admin_Members.php"
                                                onsubmit="return confirm('Are you sure you want to delete this member account? This may fail if the member has existing rental records.');"
                                            >

                                                <?= csrf_field() ?>

                                                <input type="hidden" name="action" value="delete_member">

                                                <input
                                                    type="hidden"
                                                    name="member_id"
                                                    value="<?= member_e($member['member_id']) ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    title="Delete Member"
                                                    class="w-9 h-9 rounded-lg flex items-center justify-center text-on-surface-variant hover:bg-error-container hover:text-error transition-colors">

                                                    <span class="material-symbols-outlined text-xl">delete</span>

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
                    Showing <?= count($membersList) ?> member entries
                </span>

                <span class="text-xs text-on-surface-variant">
                    AgriCoop Member Directory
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
                        Cooperative Member Management
                    </span>

                    <span class="text-sm text-on-surface-variant">
                        Manage member profiles, login accounts, and account access.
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
     ADD MEMBER MODAL
====================================================== -->

<div
    id="add-member-modal"
    class="fixed inset-0 bg-[#191c1b]/50 backdrop-blur-sm z-50 hidden items-center justify-center p-4">

    <div class="bg-surface-container-lowest max-w-lg w-full rounded-xl border border-outline-variant shadow-xl overflow-hidden max-h-[90vh] overflow-y-auto">

        <!-- MODAL HEADER -->

        <div class="p-5 border-b border-outline-variant flex items-center justify-between sticky top-0 bg-white z-10">

            <div class="flex items-center gap-3">

                <div class="w-10 h-10 rounded-lg bg-primary-container text-on-primary flex items-center justify-center">

                    <span class="material-symbols-outlined">person_add</span>

                </div>

                <div>

                    <h3 class="text-lg font-bold text-primary">
                        Register New Member
                    </h3>

                    <p class="text-xs text-on-surface-variant">
                        Create a cooperative member account.
                    </p>

                </div>

            </div>

            <button
                type="button"
                onclick="closeMemberModal()"
                class="w-9 h-9 rounded-lg hover:bg-surface-container flex items-center justify-center text-on-surface-variant transition-colors">

                <span class="material-symbols-outlined">close</span>

            </button>

        </div>

        <!-- MODAL FORM -->

        <form method="POST" action="Admin_Members.php" class="p-6 space-y-4">

            <?= csrf_field() ?>

            <input type="hidden" name="action" value="add_member">

            <!-- MEMBER ID -->

            <div>

                <label class="block text-sm font-semibold text-on-surface mb-1.5">
                    Member ID
                </label>

                <input
                    type="text"
                    name="member_id"
                    required
                    maxlength="15"
                    placeholder="e.g. F-15"
                    class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                >

            </div>

            <!-- MEMBER NAME -->

            <div>

                <label class="block text-sm font-semibold text-on-surface mb-1.5">
                    Full Member Name
                </label>

                <input
                    type="text"
                    name="member_name"
                    required
                    maxlength="120"
                    placeholder="e.g. Juan Dela Cruz"
                    class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                >

            </div>

            <!-- CONTACT NUMBER -->

            <div>

                <label class="block text-sm font-semibold text-on-surface mb-1.5">
                    Contact Number
                </label>

                <input
                    type="text"
                    name="contact"
                    required
                    maxlength="25"
                    placeholder="e.g. 09171110005"
                    class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                >

            </div>

            <!-- USERNAME -->

            <div>

                <label class="block text-sm font-semibold text-on-surface mb-1.5">
                    Username
                </label>

                <input
                    type="text"
                    name="username"
                    required
                    maxlength="50"
                    placeholder="Create username"
                    class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                >

            </div>

            <!-- PASSWORD -->

            <div>

                <label class="block text-sm font-semibold text-on-surface mb-1.5">
                    Initial Password
                </label>

                <input
                    type="password"
                    name="password"
                    required
                    minlength="8"
                    placeholder="At least 8 characters"
                    class="w-full px-3 py-2.5 bg-background border border-outline-variant rounded-lg text-sm focus:border-primary focus:ring-2 focus:ring-primary/20"
                >

                <p class="text-xs text-on-surface-variant mt-1">
                    Password must contain at least 8 characters.
                </p>

            </div>

            <!-- INFORMATION -->

            <div class="p-3 rounded-lg bg-surface-container-low border border-outline-variant">

                <div class="flex items-start gap-2">

                    <span class="material-symbols-outlined text-primary text-xl">
                        info
                    </span>

                    <p class="text-xs text-on-surface-variant leading-relaxed">
                        A member login account will automatically be created with an active status.
                    </p>

                </div>

            </div>

            <!-- MODAL FOOTER -->

            <div class="pt-4 border-t border-outline-variant flex justify-end gap-3">

                <button
                    type="button"
                    onclick="closeMemberModal()"
                    class="px-4 py-2.5 border border-outline-variant rounded-lg text-sm font-semibold text-on-surface hover:bg-surface-container-low transition-colors">

                    Cancel

                </button>

                <button
                    type="submit"
                    class="px-5 py-2.5 bg-primary text-on-primary rounded-lg text-sm font-semibold hover:bg-primary-container transition-colors shadow-sm">

                    Save Member

                </button>

            </div>

        </form>

    </div>

</div>

<!-- =====================================================
     MODAL SCRIPT
====================================================== -->

<script>

const memberModal = document.getElementById('add-member-modal');

function openMemberModal() {

    memberModal.classList.remove('hidden');
    memberModal.classList.add('flex');

}

function closeMemberModal() {

    memberModal.classList.add('hidden');
    memberModal.classList.remove('flex');

}

// Close when clicking outside the modal

memberModal.addEventListener('click', function(event) {

    if (event.target === memberModal) {
        closeMemberModal();
    }

});

// Close when pressing Escape

document.addEventListener('keydown', function(event) {

    if (event.key === 'Escape') {
        closeMemberModal();
    }

});

</script>

</body>
</html>
