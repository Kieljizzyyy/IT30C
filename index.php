
<?php
require_once __DIR__ . '/auth.php';

function login_e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

if (!empty($_SESSION['user_id'])) {
    if (($_SESSION['role'] ?? '') === 'admin') {
        header('Location: Admin_Dashboard.php');
        exit;
    }

    if (($_SESSION['role'] ?? '') === 'member') {
        header('Location: UserDashboard.php');
        exit;
    }

    session_unset();
    session_destroy();
    header('Location: index.php');
    exit;
}

$error = '';
$notice = '';
$identifier = '';
$selectedRole = 'member';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim($_POST['identifier'] ?? '');
    $selectedRole = $_POST['account_type'] ?? 'member';
}

if (isset($_GET['registered'])) {
    $notice = 'Account created successfully. Sign in using your email address or username and password.';
}

if (isset($_GET['error'])) {
    $error = (string)$_GET['error'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? '';

    if ($identifier === '' || $password === '') {
        $error = 'Please enter your email address or username and password.';
    } elseif (!in_array($selectedRole, ['member', 'admin'], true)) {
        $error = 'Invalid account type. Please select a valid account type.';
    } else {
        try {
            if (!isset($conn) || !($conn instanceof mysqli)) {
                throw new RuntimeException('Database connection is unavailable.');
            }

            $stmt = $conn->prepare("
                SELECT
                    user_id,
                    member_id,
                    username,
                    email,
                    password_hash,
                    role,
                    full_name,
                    status
                FROM users
                WHERE username = ? OR email = ?
                LIMIT 1
            ");

            $stmt->bind_param('ss', $identifier, $identifier);
            $stmt->execute();

            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (
                !$user ||
                !password_verify($password, $user['password_hash']) ||
                $user['role'] !== $selectedRole
            ) {
                $error = 'Invalid login credentials or account type.';
            } elseif ($user['status'] !== 'active') {
                $error = 'Your account is inactive. Please contact the cooperative administrator.';
            } else {
                session_regenerate_id(true);

                $_SESSION['user_id'] = (int)$user['user_id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['name'] = $user['full_name'];

                if ($user['role'] === 'member') {
                    $_SESSION['member_id'] = $user['member_id'];
                    $_SESSION['member_name'] = $user['full_name'];

                    header('Location: UserDashboard.php');
                    exit;
                }

                header('Location: Admin_Dashboard.php');
                exit;
            }

        } catch (Throwable $ex) {
            error_log('AgriCoop Login Error: ' . $ex->getMessage());
            $error = 'Unable to process your login. Please check your database connection and try again.';
        }
    }
}

if (!in_array($selectedRole, ['member', 'admin'], true)) {
    $selectedRole = 'member';
}
?>

<!DOCTYPE html>
<html class="h-full" lang="en">

<head>

<meta charset="utf-8">

<meta content="width=device-width, initial-scale=1.0" name="viewport">

<title>AgriCoop - Cooperative Equipment Portal Login</title>


<!-- MATERIAL SYMBOLS -->

<link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet">


<!-- GOOGLE FONTS -->

<link href="https://fonts.googleapis.com" rel="preconnect">

<link crossorigin href="https://fonts.gstatic.com" rel="preconnect">

<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&family=Work+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">


<!-- TAILWIND -->

<script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>


<!-- TAILWIND CONFIGURATION -->

<script>

tailwind.config = {

    darkMode: "class",

    theme: {

        extend: {

            colors: {

                "surface-variant": "#e1e3e1",
                "surface-container-low": "#f2f4f2",
                "tertiary-fixed-dim": "#88d982",
                "on-primary-fixed": "#00210b",
                "surface-container-highest": "#e1e3e1",
                "inverse-on-surface": "#eff1ef",
                "surface-container-lowest": "#ffffff",
                "outline-variant": "#c1c9be",
                "background": "#f8faf8",
                "tertiary": "#003709",
                "on-secondary-container": "#663500",
                "secondary-fixed": "#ffdcc3",
                "on-primary-container": "#8bbd92",
                "primary": "#023616",
                "secondary": "#904d00",
                "surface-container": "#eceeec",
                "surface-dim": "#d8dad9",
                "inverse-surface": "#2e3130",
                "on-primary-fixed-variant": "#21502e",
                "surface": "#f8faf8",
                "secondary-container": "#fe932c",
                "on-tertiary-container": "#73c46f",
                "outline": "#717970",
                "on-secondary-fixed": "#2f1500",
                "on-secondary": "#ffffff",
                "primary-container": "#1e4d2b",
                "on-surface-variant": "#414941",
                "primary-fixed-dim": "#a0d3a6",
                "on-surface": "#191c1b",
                "on-primary": "#ffffff",
                "on-tertiary-fixed-variant": "#005312",
                "on-tertiary-fixed": "#002204",
                "secondary-fixed-dim": "#ffb77d",
                "on-secondary-fixed-variant": "#6e3900",
                "primary-fixed": "#bbefc1",
                "surface-container-high": "#e6e9e7",
                "tertiary-fixed": "#a3f69c",
                "surface-tint": "#396844",
                "on-background": "#191c1b",
                "on-error-container": "#93000a",
                "inverse-primary": "#a0d3a6",
                "tertiary-container": "#005011",
                "error": "#ba1a1a",
                "surface-bright": "#f8faf8",
                "error-container": "#ffdad6",
                "on-error": "#ffffff",
                "on-tertiary": "#ffffff"

            },

            borderRadius: {

                "DEFAULT": "0.125rem",
                "lg": "0.25rem",
                "xl": "0.5rem",
                "full": "0.75rem"

            },

            spacing: {

                "gutter": "1.5rem",
                "gutter-mobile": "1rem",
                "space-xs": "0.25rem",
                "space-md": "1rem",
                "margin": "2rem",
                "space-xl": "2.5rem",
                "margin-mobile": "1rem",
                "space-lg": "1.5rem",
                "space-sm": "0.5rem"

            },

            fontFamily: {

                "headline-lg": ["Work Sans"],
                "body-md": ["Work Sans"],
                "headline-sm": ["Work Sans"],
                "label-sm": ["JetBrains Mono"]

            },

            fontSize: {

                "headline-lg": [
                    "32px",
                    {
                        lineHeight: "40px",
                        fontWeight: "600"
                    }
                ],

                "body-md": [
                    "16px",
                    {
                        lineHeight: "24px",
                        fontWeight: "400"
                    }
                ]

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

}

body {
    font-family: 'Work Sans', sans-serif;
}

button,
input {
    font-family: 'Work Sans', sans-serif;
}

</style>

</head>


<body class="bg-background text-on-background min-h-full flex flex-col font-body-md antialiased selection:bg-primary-fixed selection:text-on-primary-fixed">


<main class="flex-1 flex items-center justify-center p-4 sm:p-6 lg:p-8">

<div class="w-full max-w-md">



<div class="flex flex-col items-center justify-center mb-6 text-center">

    <div class="w-12 h-12 rounded-xl bg-primary flex items-center justify-center text-on-primary mb-3 shadow-sm">

        <span class="material-symbols-outlined text-2xl">
            agriculture
        </span>

    </div>


    <div class="flex flex-col items-center">

        <span class="text-xl font-bold text-primary tracking-tight">
            AgriCoop
        </span>

        <span class="font-label-sm text-xs text-on-surface-variant">
            Valley Basin Co-op System
        </span>

    </div>

</div>


<div class="bg-surface-container-lowest border border-outline-variant/80 rounded-xl shadow-sm p-6 sm:p-8">


    <!-- HEADER -->

    <div class="text-center mb-6">

        <h1 class="text-2xl font-bold text-primary mb-2">
            Welcome Back
        </h1>

        <p class="text-sm text-on-surface-variant">
            Sign in to manage or reserve cooperative equipment.
        </p>


        <!-- SUCCESS MESSAGE -->

        <?php if ($notice !== ''): ?>

            <div class="mt-4 px-3 py-3 rounded-lg bg-[#E8F5E9] text-[#1B5E20] border border-[#C8E6C9] text-sm" role="status">

                <div class="flex items-start gap-2">

                    <span class="material-symbols-outlined text-lg">
                        check_circle
                    </span>

                    <span>
                        <?= login_e($notice) ?>
                    </span>

                </div>

            </div>

        <?php endif; ?>


        <!-- ERROR MESSAGE -->

        <?php if ($error !== ''): ?>

            <div class="mt-4 px-3 py-3 rounded-lg bg-error-container text-on-error-container border border-error/30 text-sm" role="alert">

                <div class="flex items-start gap-2">

                    <span class="material-symbols-outlined text-lg">
                        error
                    </span>

                    <span>
                        <?= login_e($error) ?>
                    </span>

                </div>

            </div>

        <?php endif; ?>

    </div>

    <div class="mb-6">

        <label class="block text-sm font-semibold text-on-surface-variant mb-2">
            Select Your Account Type
        </label>


        <div
            class="grid grid-cols-2 p-1 bg-surface-container-low rounded-lg border border-outline-variant/60"
            id="roleToggleGroup"
            role="group"
        >


            <!-- MEMBER BUTTON -->

            <button
                class="flex items-center justify-center gap-2 py-2.5 px-3 rounded-lg text-sm font-semibold transition-all duration-150"
                id="roleMemberBtn"
                onclick="selectRole('member')"
                type="button"
                aria-pressed="true"
            >

                <span class="material-symbols-outlined text-base">
                    person
                </span>

                <span>Farmer / Member</span>

            </button>


            <!-- ADMIN BUTTON -->

            <button
                class="flex items-center justify-center gap-2 py-2.5 px-3 rounded-lg text-sm font-medium transition-all duration-150"
                id="roleStaffBtn"
                onclick="selectRole('admin')"
                type="button"
                aria-pressed="false"
            >

                <span class="material-symbols-outlined text-base">
                    badge
                </span>

                <span>Office Staff</span>

            </button>

        </div>

    </div>

    <form class="space-y-5" method="POST" action="index.php">

        <input
            type="hidden"
            name="account_type"
            id="accountType"
            value="<?= login_e($selectedRole) ?>"
        >


        <!-- EMAIL / USERNAME -->

        <div>

            <label
                class="block text-sm font-semibold text-on-surface mb-1.5"
                id="identifierLabel"
                for="identifierInput"
            >
                Email Address / Username
            </label>


            <div class="relative">

                <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-on-surface-variant">

                    <span class="material-symbols-outlined text-lg" id="identifierIcon">
                        account_circle
                    </span>

                </div>


                <input
                    class="w-full pl-10 pr-3.5 py-2.5 bg-surface-container-lowest border border-outline-variant rounded-lg text-on-surface placeholder:text-outline focus:outline-none focus:border-primary-container focus:ring-2 focus:ring-primary-container/20 transition-all duration-150"
                    id="identifierInput"
                    name="identifier"
                    value="<?= login_e($identifier) ?>"
                    placeholder="Enter email address or username"
                    autocomplete="username"
                    required
                    type="text"
                >

            </div>

        </div>


        <!-- PASSWORD -->

        <div>

            <div class="flex justify-between items-center mb-1.5">

                <label
                    class="block text-sm font-semibold text-on-surface"
                    id="securityKeyLabel"
                    for="securityKeyInput"
                >
                    Password
                </label>

            </div>


            <div class="relative">

                <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-on-surface-variant">

                    <span class="material-symbols-outlined text-lg">
                        lock
                    </span>

                </div>


                <input
                    class="w-full pl-10 pr-10 py-2.5 bg-surface-container-lowest border border-outline-variant rounded-lg text-on-surface placeholder:text-outline focus:outline-none focus:border-primary-container focus:ring-2 focus:ring-primary-container/20 transition-all duration-150"
                    id="securityKeyInput"
                    name="password"
                    placeholder="Enter password"
                    autocomplete="current-password"
                    required
                    type="password"
                >


                <!-- PASSWORD VISIBILITY -->

                <button
                    aria-label="Toggle password visibility"
                    class="absolute inset-y-0 right-0 pr-3 flex items-center text-on-surface-variant hover:text-on-surface"
                    onclick="togglePasswordVisibility()"
                    type="button"
                >

                    <span class="material-symbols-outlined text-lg" id="eyeIcon">
                        visibility
                    </span>

                </button>

            </div>

        </div>


        <!-- SIGN IN BUTTON -->

        <div class="pt-2">

            <button
                class="w-full min-h-[46px] py-3 px-4 rounded-lg bg-primary-container text-on-primary font-semibold hover:bg-primary transition-all duration-150 shadow-sm flex items-center justify-center gap-2 active:scale-[0.99]"
                type="submit"
            >

                <span>Sign In</span>

                <span class="material-symbols-outlined text-xl">
                    arrow_forward
                </span>

            </button>

        </div>

    </form>


    <div class="relative my-6">

        <div class="absolute inset-0 flex items-center">

            <div class="w-full border-t border-outline-variant/60"></div>

        </div>


        <div class="relative flex justify-center">
            <span class="bg-surface-container-lowest px-3 text-xs text-on-surface-variant font-semibold tracking-wider">
                COOPERATIVE REGISTRATION
            </span>
        </div>
    </div>


    <div class="text-center p-4 rounded-lg bg-surface-container-low border border-outline-variant/60">

        <p class="text-sm text-on-surface mb-1">
            New farming member or joining the cooperative?
        </p>


        <a
            class="inline-flex items-center gap-1 font-semibold text-secondary text-sm hover:underline"
            href="register.php"
        >

            <span>New member? Register here</span>

            <span class="material-symbols-outlined text-base">
                open_in_new
            </span>

        </a>

    </div>


</div>

</div>

</main>


<script>

const activeRoleClass =
    "flex items-center justify-center gap-2 py-2.5 px-3 rounded-lg text-sm font-semibold transition-all duration-150 bg-primary-container text-on-primary shadow-sm";

const inactiveRoleClass =
    "flex items-center justify-center gap-2 py-2.5 px-3 rounded-lg text-sm font-medium transition-all duration-150 text-on-surface-variant hover:text-on-surface";


function selectRole(role) {
    const memberBtn = document.getElementById('roleMemberBtn');
    const staffBtn = document.getElementById('roleStaffBtn');
    const identifierLabel = document.getElementById('identifierLabel');
    const identifierInput = document.getElementById('identifierInput');
    const securityKeyLabel = document.getElementById('securityKeyLabel');
    const securityKeyInput = document.getElementById('securityKeyInput');
    const identifierIcon = document.getElementById('identifierIcon');
    const accountType = document.getElementById('accountType');


    // Update hidden form value
    accountType.value = role;


    if (role === 'member') {

        // MEMBER SELECTED

        memberBtn.className = activeRoleClass;

        staffBtn.className = inactiveRoleClass;

        memberBtn.setAttribute('aria-pressed', 'true');

        staffBtn.setAttribute('aria-pressed', 'false');


        identifierLabel.textContent = 'Email Address / Username';

        identifierInput.placeholder = 'Enter email address or username';

        identifierIcon.textContent = 'account_circle';


        securityKeyLabel.textContent = 'Password';

        securityKeyInput.placeholder = 'Enter password';


    } else {

        // ADMIN SELECTED

        staffBtn.className = activeRoleClass;

        memberBtn.className = inactiveRoleClass;

        staffBtn.setAttribute('aria-pressed', 'true');

        memberBtn.setAttribute('aria-pressed', 'false');


        identifierLabel.textContent = 'Staff Email or Username';

        identifierInput.placeholder = 'Enter staff email or username';

        identifierIcon.textContent = 'badge';


        securityKeyLabel.textContent = 'Staff Password';

        securityKeyInput.placeholder = 'Enter staff password';

    }

}


function togglePasswordVisibility() {

    const passwordInput = document.getElementById('securityKeyInput');

    const eyeIcon = document.getElementById('eyeIcon');


    if (passwordInput.type === 'password') {

        passwordInput.type = 'text';

        eyeIcon.textContent = 'visibility_off';

    } else {

        passwordInput.type = 'password';

        eyeIcon.textContent = 'visibility';

    }

}

document.addEventListener('DOMContentLoaded', function() {

    const savedRole = document.getElementById('accountType').value;

    selectRole(savedRole);

});

</script>

</body>
</html>