
<?php
require_once __DIR__ . '/auth.php';

$errorMessage = '';
$successMessage = '';

if (isset($_SESSION['registration_success'])) {
    $successMessage = $_SESSION['registration_success'];
    unset($_SESSION['registration_success']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName     = trim($_POST['full_name'] ?? '');
    $email        = trim($_POST['email'] ?? '');
    $contact      = trim($_POST['phone_number'] ?? '');
    $farmLocation = trim($_POST['farm_location'] ?? '');
    $farmSize     = ($_POST['farm_size'] ?? '') !== '' ? (float)$_POST['farm_size'] : null;
    $password     = $_POST['password'] ?? '';
    $confirmPass  = $_POST['confirm_password'] ?? '';

    if (
        $fullName === '' ||
        $email === '' ||
        $contact === '' ||
        $farmLocation === '' ||
        $password === '' ||
        $confirmPass === ''
    ) {
        $errorMessage = "Please fill in all required fields.";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errorMessage = "Please enter a valid email address.";

    } elseif ($farmSize !== null && $farmSize < 0) {
        $errorMessage = "Farm size cannot be negative.";

    } elseif ($password !== $confirmPass) {
        $errorMessage = "Passwords do not match.";

    } elseif (strlen($password) < 8) {
        $errorMessage = "Password must be at least 8 characters long.";

    } else {
        try {
            $conn->begin_transaction();

            $stmtCheck = $conn->prepare("
                SELECT user_id FROM users
                WHERE email = ?
                LIMIT 1
            ");
            $stmtCheck->bind_param('s', $email);
            $stmtCheck->execute();
            $existingEmail = $stmtCheck->get_result()->fetch_assoc();
            $stmtCheck->close();

            if ($existingEmail) {
                throw new Exception("An account with this email address already exists.");
            }

            $codeResult = $conn->query("
                SELECT MAX(CAST(SUBSTRING(member_id, 4) AS UNSIGNED)) AS max_num
                FROM users
                WHERE member_id LIKE 'MB-%'
            ");

            $row = $codeResult->fetch_assoc();
            $nextNum = ((int)($row['max_num'] ?? 0)) + 1;
            $newMemberCode = 'MB-' . str_pad((string)$nextNum, 2, '0', STR_PAD_LEFT);

            $nameParts = explode(' ', $fullName);
            $baseUser = strtolower(
                preg_replace('/[^a-zA-Z0-9]/', '', $nameParts[0])
            );

            if ($baseUser === '') {
                $baseUser = 'member';
            }

            do {
                $username = $baseUser . random_int(10, 99);

                $usernameCheck = $conn->prepare("
                    SELECT user_id FROM users
                    WHERE username = ?
                    LIMIT 1
                ");
                $usernameCheck->bind_param('s', $username);
                $usernameCheck->execute();
                $existingUsername = $usernameCheck->get_result()->fetch_assoc();
                $usernameCheck->close();

            } while ($existingUsername);

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);

            $stmtUser = $conn->prepare("
                INSERT INTO users
                (
                    member_id, username, email, password_hash, role,
                    full_name, contact, farm_location, farm_size_acres, status
                )
                VALUES (?, ?, ?, ?, 'member', ?, ?, ?, ?, 'active')
            ");

            $stmtUser->bind_param(
                'sssssssd',
                $newMemberCode,
                $username,
                $email,
                $passwordHash,
                $fullName,
                $contact,
                $farmLocation,
                $farmSize
            );

            $stmtUser->execute();
            $stmtUser->close();

            $conn->commit();

            header('Location: index.php?registered=1');
            exit();

        } catch (Throwable $e) {
            if ($conn->errno || $conn->ping()) {
                try {
                    $conn->rollback();
                } catch (Throwable $rollbackError) {
                }
            }

            error_log('AgriCoop Registration Error: ' . $e->getMessage());

            $errorMessage = $e instanceof Exception
                ? $e->getMessage()
                : "Unable to complete registration. Please try again.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta content="width=device-width, initial-scale=1.0" name="viewport">
<title>Join AgriShare Cooperative Equipment Registry</title>
<link href="https://fonts.googleapis.com" rel="preconnect">
<link crossorigin="" href="https://fonts.gstatic.com" rel="preconnect">
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&amp;family=Work+Sans:wght@400;500;600;700&amp;display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=swap" rel="stylesheet">
<script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
<script id="tailwind-config">
tailwind.config = {
    darkMode: "class",
    theme: {
        extend: {
            "colors": {
                "surface-variant": "#e1e3e1", "surface-container-low": "#f2f4f2", "tertiary-fixed-dim": "#88d982",
                "on-primary-fixed": "#00210b", "surface-container-highest": "#e1e3e1", "inverse-on-surface": "#eff1ef",
                "surface-container-lowest": "#ffffff", "outline-variant": "#c1c9be", "background": "#f8faf8",
                "tertiary": "#003709", "on-secondary-container": "#663500", "secondary-fixed": "#ffdcc3",
                "on-primary-container": "#8bbd92", "primary": "#023616", "secondary": "#904d00",
                "surface-container": "#eceeec", "surface-dim": "#d8dad9", "inverse-surface": "#2e3130",
                "on-primary-fixed-variant": "#21502e", "surface": "#f8faf8", "secondary-container": "#fe932c",
                "on-tertiary-container": "#73c46f", "outline": "#717970", "on-secondary": "#ffffff",
                "primary-container": "#1e4d2b", "on-surface-variant": "#414941", "primary-fixed-dim": "#a0d3a6",
                "on-surface": "#191c1b", "on-primary": "#ffffff", "on-tertiary-fixed-variant": "#005312",
                "on-tertiary-fixed": "#002204", "secondary-fixed-dim": "#ffb77d", "on-secondary-fixed": "#2f1500",
                "on-secondary-fixed-variant": "#6e3900", "primary-fixed": "#bbefc1", "surface-container-high": "#e6e9e7",
                "tertiary-fixed": "#a3f69c", "surface-tint": "#396844", "on-background": "#191c1b",
                "on-error-container": "#93000a", "inverse-primary": "#a0d3a6", "tertiary-container": "#005011",
                "error": "#ba1a1a", "surface-bright": "#f8faf8", "error-container": "#ffdad6",
                "on-error": "#ffffff", "on-tertiary": "#ffffff"
            },
            "borderRadius": {
                "DEFAULT": "0.125rem",
                "lg": "0.25rem",
                "xl": "0.5rem",
                "full": "0.75rem"
            },
            "spacing": {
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
            "fontFamily": {
                "headline-lg": ["Work Sans"],
                "headline-md": ["Work Sans"],
                "body-md": ["Work Sans"],
                "label-sm": ["JetBrains Mono"]
            },
            "fontSize": {
                "headline-lg": ["32px", {
                    "lineHeight": "40px",
                    "fontWeight": "600"
                }],
                "body-md": ["16px", {
                    "lineHeight": "24px",
                    "fontWeight": "400"
                }]
            }
        }
    }
}
</script>
</head>

<body class="bg-background text-on-surface antialiased min-h-screen flex flex-col selection:bg-primary-fixed selection:text-on-primary-fixed justify-center">

<main class="flex-grow flex items-center justify-center px-4 py-8 md:py-12">
<div class="w-full max-w-2xl">

<div class="flex flex-col items-center justify-center text-center mb-8">
<div class="w-14 h-14 rounded-xl bg-primary-container flex items-center justify-center text-on-primary shadow-sm mb-3">
<span class="material-symbols-outlined text-[32px]" style="font-variation-settings: 'FILL' 1;">agriculture</span>
</div>
<h2 class="font-headline-md text-headline-md font-bold text-primary tracking-tight leading-tight">AgriShare</h2>
<span class="font-label-sm text-label-sm text-on-surface-variant block uppercase tracking-wider mt-1">Cooperative Renting Tools</span>
</div>

<div class="bg-surface-container-lowest rounded-xl border border-outline-variant shadow-sm p-6 sm:p-10">

<div class="mb-8">
<div class="mb-4">
<a href="index.php" class="inline-flex items-center gap-1.5 text-on-surface-variant hover:text-primary font-label-md text-label-md transition-colors select-none group">
<span class="material-symbols-outlined text-[18px] transition-transform group-hover:-translate-x-0.5">arrow_back</span>
<span>Back</span>
</a>
</div>

<div class="inline-flex items-center gap-2 px-3 py-1 rounded bg-surface-container-low text-primary border border-outline-variant/60 mb-3">
<span class="material-symbols-outlined text-[16px]">verified_user</span>
<span class="font-label-md text-label-md">Farmer Member Sign-Up</span>
</div>

<h1 class="font-headline-xl-mobile md:font-headline-xl text-headline-xl-mobile md:text-headline-xl text-on-surface tracking-tight mb-2">Join and Register Now!</h1>
<p class="font-body-md text-body-md text-on-surface-variant">Register your farm holding to reserve collective tractors, harvesters, and implement attachments instantly.</p>
</div>

<?php if (!empty($successMessage)): ?>
<div class="mb-6 p-4 bg-green-100 text-green-800 rounded-lg border border-green-300 flex items-center gap-3">
    <span class="material-symbols-outlined">check_circle</span>
    <div class="text-sm font-medium">
        <?php echo htmlspecialchars($successMessage); ?>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($errorMessage)): ?>
<div class="mb-6 p-4 bg-error-container text-on-error-container rounded-lg border border-error/20 flex items-center gap-3">
    <span class="material-symbols-outlined">error</span>
    <div class="text-sm"><?php echo htmlspecialchars($errorMessage); ?></div>
</div>
<?php endif; ?>

<form class="space-y-6" id="registration-form" method="POST" action="">

<div class="space-y-5">

<div>
<label class="block font-headline-sm text-sm md:text-base font-semibold text-on-surface mb-1.5" for="full_name">Full Name <span class="text-error">*</span></label>
<div class="relative">
<input class="w-full px-4 py-3 min-h-[48px] rounded-lg bg-surface-container-lowest border border-outline focus:border-primary focus:ring-2 focus:ring-primary-container/20 text-on-surface text-body-md placeholder:text-outline transition-all" id="full_name" name="full_name" placeholder="e.g., Arthur Vance" required type="text" value="<?php echo htmlspecialchars($_POST['full_name'] ?? ''); ?>">
<div class="absolute inset-y-0 right-0 flex items-center pr-3.5 pointer-events-none text-outline">
<span class="material-symbols-outlined text-[20px]">person</span>
</div>
</div>
<p class="mt-1 font-body-sm text-body-sm text-on-surface-variant">Primary contact name listed on local cooperative deeds.</p>
</div>

<div>
<label class="block font-headline-sm text-sm md:text-base font-semibold text-on-surface mb-1.5" for="farm_location">Farm / Field Location <span class="text-error">*</span></label>
<div class="relative">
<input class="w-full px-4 py-3 min-h-[48px] rounded-lg bg-surface-container-lowest border border-outline focus:border-primary focus:ring-2 focus:ring-primary-container/20 text-on-surface text-body-md placeholder:text-outline transition-all" id="farm_location" name="farm_location" placeholder="e.g., Barangay San Jose, Manolo Fortich" required type="text" value="<?php echo htmlspecialchars($_POST['farm_location'] ?? ''); ?>">
<div class="absolute inset-y-0 right-0 flex items-center pr-3.5 pointer-events-none text-outline">
<span class="material-symbols-outlined text-[20px]">pin_drop</span>
</div>
</div>
<p class="mt-1 font-body-sm text-body-sm text-on-surface-variant">Used to estimate field transit distance from Station Yard.</p>
</div>

<div>
<label class="block font-headline-sm text-sm md:text-base font-semibold text-on-surface mb-1.5" for="email">Email Address <span class="text-error">*</span></label>
<div class="relative">
<input class="w-full px-4 py-3 min-h-[48px] rounded-lg bg-surface-container-lowest border border-outline focus:border-primary focus:ring-2 focus:ring-primary-container/20 text-on-surface text-body-md placeholder:text-outline transition-all" id="email" name="email" placeholder="arthur.vance@gmail.com" required type="email" value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>">
<div class="absolute inset-y-0 right-0 flex items-center pr-3.5 pointer-events-none text-outline">
<span class="material-symbols-outlined text-[20px]">mail</span>
</div>
</div>
<p class="mt-1 font-body-sm text-body-sm text-on-surface-variant">Used for account sign in, booking confirmations, and notices.</p>
</div>

<div>
<label class="block font-headline-sm text-sm md:text-base font-semibold text-on-surface mb-1.5" for="phone_number">Mobile Phone Number <span class="text-error">*</span></label>
<div class="relative">
<input class="w-full px-4 py-3 min-h-[48px] rounded-lg bg-surface-container-lowest border border-outline focus:border-primary focus:ring-2 focus:ring-primary-container/20 text-on-surface text-body-md placeholder:text-outline transition-all" id="phone_number" name="phone_number" placeholder="+63 917 555 0192" required type="tel" value="<?php echo htmlspecialchars($_POST['phone_number'] ?? ''); ?>">
<div class="absolute inset-y-0 right-0 flex items-center pr-3.5 pointer-events-none text-outline">
<span class="material-symbols-outlined text-[20px]">phone_iphone</span>
</div>
</div>
<p class="mt-1 font-body-sm text-body-sm text-on-surface-variant">Used for equipment availability notices and field return alerts.</p>
</div>

<div>
<label class="block font-headline-sm text-sm md:text-base font-semibold text-on-surface mb-1.5" for="farm_size">Total Farm Acreage (Tillable)</label>
<div class="relative">
<input class="w-full px-4 py-3 min-h-[48px] rounded-lg bg-surface-container-lowest border border-outline focus:border-primary focus:ring-2 focus:ring-primary-container/20 text-on-surface text-body-md placeholder:text-outline transition-all" id="farm_size" name="farm_size" placeholder="e.g., 12.5" step="0.01" type="number" value="<?php echo htmlspecialchars($_POST['farm_size'] ?? ''); ?>">
<div class="absolute inset-y-0 right-0 flex items-center pr-3.5 pointer-events-none text-outline">
<span class="font-label-md text-label-md text-outline">ACRES</span>
</div>
</div>
<p class="mt-1 font-body-sm text-body-sm text-on-surface-variant">Helps dispatch predict seasonal machinery capacity windows.</p>
</div>

<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">

<div>
<label class="block font-headline-sm text-sm md:text-base font-semibold text-on-surface mb-1.5" for="password">Password <span class="text-error">*</span></label>
<div class="relative">
<input class="w-full px-4 pr-20 py-3 min-h-[48px] rounded-lg bg-surface-container-lowest border border-outline focus:border-primary focus:ring-2 focus:ring-primary-container/20 text-on-surface text-body-md placeholder:text-outline transition-all" id="password" name="password" placeholder="Create secure password" required minlength="8" type="password">
<div class="absolute inset-y-0 right-12 flex items-center pointer-events-none text-outline">
<span class="material-symbols-outlined text-[20px]">lock</span>
</div>
<button type="button" onclick="togglePassword('password', 'password-eye-icon')" class="absolute inset-y-0 right-3 flex items-center text-outline hover:text-primary transition-colors" aria-label="Show password">
<span id="password-eye-icon" class="material-symbols-outlined text-[20px]">visibility</span>
</button>
</div>
<p class="mt-1 font-body-sm text-body-sm text-on-surface-variant">Minimum 8 characters.</p>
</div>

<div>
<label class="block font-headline-sm text-sm md:text-base font-semibold text-on-surface mb-1.5" for="confirm_password">Confirm Password <span class="text-error">*</span></label>
<div class="relative">
<input class="w-full px-4 pr-20 py-3 min-h-[48px] rounded-lg bg-surface-container-lowest border border-outline focus:border-primary focus:ring-2 focus:ring-primary-container/20 text-on-surface text-body-md placeholder:text-outline transition-all" id="confirm_password" name="confirm_password" placeholder="Confirm password" required minlength="8" type="password">
<div class="absolute inset-y-0 right-12 flex items-center pointer-events-none text-outline">
<span class="material-symbols-outlined text-[20px]">lock_reset</span>
</div>
<button type="button" onclick="togglePassword('confirm_password', 'confirm-password-eye-icon')" class="absolute inset-y-0 right-3 flex items-center text-outline hover:text-primary transition-colors" aria-label="Show confirm password">
<span id="confirm-password-eye-icon" class="material-symbols-outlined text-[20px]">visibility</span>
</button>
</div>
<p class="mt-1 font-body-sm text-body-sm text-on-surface-variant">Must match password.</p>
</div>

</div>

<div class="p-4 rounded-lg bg-surface-container-low border border-outline-variant">
<div class="flex items-start gap-3">
<span class="material-symbols-outlined text-primary text-[22px] shrink-0 mt-0.5" style="font-variation-settings: 'FILL' 1;">info</span>
<div>
<h4 class="font-headline-sm text-sm font-semibold text-primary mb-1">How Equipment Reservation Works</h4>
<p class="font-body-sm text-body-sm text-on-surface-variant leading-relaxed">Once registered, you can reserve high-demand implements up to 14 days ahead. Machine hours are logged automatically at dispatch, and maintenance rates are invoiced directly to your co-op balance.</p>
</div>
</div>
</div>

<div class="pt-2">
<label class="flex items-start gap-3 cursor-pointer select-none">
<input class="mt-1 w-5 h-5 rounded border-outline text-primary-container focus:ring-primary-container cursor-pointer" id="terms_agree" required type="checkbox" checked>
<span class="font-body-sm text-body-sm text-on-surface-variant leading-relaxed">
I agree to the <span class="text-primary font-semibold">AgriShare Cooperative Membership Terms</span>, <span class="text-primary font-semibold">Equipment Care Agreement</span>, and Operating Bylaws.
</span>
</label>
</div>

</div>

<div class="pt-4">
<button class="w-full min-h-[44px] rounded-lg bg-primary-container hover:bg-primary text-on-primary font-headline-sm text-sm font-semibold tracking-wide transition-all duration-150 active:scale-98 flex items-center justify-center gap-2 shadow-sm" type="submit">
<span class="material-symbols-outlined text-[18px]">check_circle</span>
<span>Complete Registration</span>
</button>
</div>

</form>

<div class="mt-8 pt-6 border-t border-outline-variant/60 text-center">
<p class="font-body-md text-body-md text-on-surface-variant">
Already registered?
<a class="text-primary hover:text-primary-container font-semibold underline underline-offset-4 transition-colors ml-1" href="index.php">Log in to your account</a>
</p>
</div>

</div>
</div>
</main>

<script>
function togglePassword(inputId, iconId) {
    const passwordInput = document.getElementById(inputId);
    const eyeIcon = document.getElementById(iconId);

    if (passwordInput.type === "password") {
        passwordInput.type = "text";
        eyeIcon.textContent = "visibility_off";
    } else {
        passwordInput.type = "password";
        eyeIcon.textContent = "visibility";
    }
}
</script>

</body>
</html>
