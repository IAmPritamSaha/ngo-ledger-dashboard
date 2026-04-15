<?php
// login.php — Backend auth logic ONLY
session_start();
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

require_once 'db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

$raw = file_get_contents('php://input');
$input = json_decode($raw, true);
if (!$input || !is_array($input)) {
    $input = $_POST;
}
if (empty($input)) {
    parse_str($raw, $input);
}

$username = trim($input['username'] ?? '');
$password = trim($input['password'] ?? '');
$remember = isset($input['remember']) ? (bool)$input['remember'] : false;

if (empty($username) || empty($password)) {
    echo json_encode(['success' => false, 'message' => 'Username and password are required']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT id, username, password_hash, full_name, role, is_active FROM users WHERE username = ?");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if (!$user) {
        // Log failed attempt
        $log = $pdo->prepare("INSERT INTO activity_log (user, action, details, ip_address) VALUES (?, ?, ?, ?)");
        $log->execute([$username, 'LOGIN_FAILED', 'User not found', $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
        echo json_encode(['success' => false, 'message' => 'Invalid username or password']);
        exit;
    }

    if (!$user['is_active']) {
        echo json_encode(['success' => false, 'message' => 'Account is disabled. Contact admin.']);
        exit;
    }

    if (!password_verify($password, $user['password_hash'])) {
        $log = $pdo->prepare("INSERT INTO activity_log (user, action, details, ip_address) VALUES (?, ?, ?, ?)");
        $log->execute([$username, 'LOGIN_FAILED', 'Wrong password', $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
        echo json_encode(['success' => false, 'message' => 'Invalid username or password']);
        exit;
    }

    // Success — set session
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['role'] = $user['role'];

    if ($remember) {
        $token = bin2hex(random_bytes(32));
        setcookie('remember_token', $token, time() + (30 * 24 * 3600), '/', '', false, true);
        setcookie('remember_user', $user['username'], time() + (30 * 24 * 3600), '/', '', false, true);
    }

    // Log success
    $log = $pdo->prepare("INSERT INTO activity_log (user, action, details, ip_address) VALUES (?, ?, ?, ?)");
    $log->execute([$username, 'LOGIN_SUCCESS', 'Logged in', $_SERVER['REMOTE_ADDR'] ?? 'unknown']);

    echo json_encode([
        'success' => true,
        'message' => 'Login successful',
        'user' => [
            'id' => $user['id'],
            'username' => $user['username'],
            'full_name' => $user['full_name'],
            'role' => $user['role']
        ]
    ]);

} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Server error. Please try again.']);
}
?>