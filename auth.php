<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Include database connection
require_once __DIR__ . '/db.php';

// Safe HTML escaping helper
if (!function_exists('e')) {
    function e($string) {
        return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
    }
}

// Role Access Control Guard
if (!function_exists('require_role')) {
    function require_role($requiredRole) {
        if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
            header('Location: index.php');
            exit();
        }

        if ($_SESSION['role'] !== $requiredRole) {
            // Redirect based on actual assigned role
            if ($_SESSION['role'] === 'admin') {
                header('Location: Admin_Dashboard.php');
            } else {
                header('Location: UserDashboard.php');
            }
            exit();
        }
    }
}

// Flash Message Helper Functions
if (!function_exists('flash')) {
    function flash($key, $msg = null) {
        if ($msg !== null) {
            $_SESSION['flash'][$key] = $msg;
        } else {
            $val = $_SESSION['flash'][$key] ?? null;
            unset($_SESSION['flash'][$key]);
            return $val;
        }
    }
}

if (!function_exists('flash_html')) {
    function flash_html() {
        $html = '';
        if ($ok = flash('ok')) {
            $html .= '<div class="mb-4 p-4 bg-primary-fixed text-on-primary-fixed rounded-lg border border-primary/20 flex items-center gap-3">'
                  . '<span class="material-symbols-outlined">check_circle</span><div>' . e($ok) . '</div></div>';
        }
        if ($err = flash('err')) {
            $html .= '<div class="mb-4 p-4 bg-error-container text-on-error-container rounded-lg border border-error/20 flex items-center gap-3">'
                  . '<span class="material-symbols-outlined">error</span><div>' . e($err) . '</div></div>';
        }
        return $html;
    }
}

// CSRF Protection Helpers
if (!function_exists('csrf_token')) {
    function csrf_token() {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field() {
        return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
    }
}

if (!function_exists('csrf_check')) {
    function csrf_check() {
        $token = $_POST['csrf_token'] ?? '';
        if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
            die('Invalid or missing CSRF token.');
        }
    }
}

// Database Query Helper for MySQLi
if (!function_exists('q_all')) {
    function q_all($conn, string $sql, string $types = '', array $params = []): array {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            die("Query Preparation Failed: " . $conn->error);
        }
        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }
}