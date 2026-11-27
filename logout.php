<?php
// ============================================================
// 🚪 Logout – Properly destroys BOTH admin and impersonate sessions
// ============================================================

// 1. First, destroy the IMPERSONATE session if URL has imp_session
if (isset($_GET['imp_session']) && !empty($_GET['imp_session'])) {
    $imp_id = preg_replace('/[^a-f0-9]/', '', $_GET['imp_session']);
    if (strlen($imp_id) >= 32) {
        ini_set('session.use_cookies', 0);
        ini_set('session.use_only_cookies', 0);
        session_name('IMPERSONATE');
        session_id($imp_id);
        session_start();
        
        try {
            global $pdo;
            if (isset($pdo)) {
                $pdo->prepare("DELETE FROM sessions WHERE id = ?")->execute([$imp_id]);
            }
        } catch (Exception $e) {}
        
        $_SESSION = [];
        session_destroy();
    }
}

// 2. Now load db.php to get the CORRECT session (PRIMEPROP_SESS)
require_once __DIR__ . '/db.php';

// 🔥 3. Capture the user ID BEFORE destroying the session (For 1 User 1 Login fix)
$logged_in_user_id = $_SESSION['user_id'] ?? null;

// 4. Clear all session data
$_SESSION = [];

// 5. Destroy the PRIMEPROP_SESS session from DB
$session_id = session_id();
if ($session_id) {
    try {
        $pdo->prepare("DELETE FROM sessions WHERE id = ?")->execute([$session_id]);
    } catch (Exception $e) {}
}

// 🔥 6. Reset active_session_id in users table (Fixes the login loop/1 device lock issue)
if ($logged_in_user_id) {
    try {
        $pdo->prepare("UPDATE users SET active_session_id = NULL WHERE id = ?")->execute([$logged_in_user_id]);
    } catch (Exception $e) {}
}

// 7. Destroy PHP session
session_destroy();

// 8. Clear ALL cookies (both admin and impersonate)
$cookies_to_clear = ['PRIMEPROP_SESS', 'IMPERSONATE', 'PHPSESSID', 'PRIMEPROP'];
foreach ($cookies_to_clear as $cookie_name) {
    setcookie($cookie_name, '', time() - 3600, '/');
    setcookie($cookie_name, '', time() - 3600, '/', '', false, true);
    unset($_COOKIE[$cookie_name]);
}

// 🔥 9. IMPORTANT: Browser ko block karo purana page cache karne se
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

// 🔥 10. Redirect to Home Page (index.php)
header("Location: index.php");
exit;
?>
