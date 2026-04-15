<?php
// setup_admin.php — Run ONCE to set up admin password correctly, then DELETE this file!
require_once 'db.php';

$username = 'pritam';
$password = 'pritam';
$full_name = 'Pritam (Admin)';
$role = 'admin';

$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

// Check if exists
$stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
$stmt->execute([$username]);
if ($stmt->fetch()) {
    $stmt = $pdo->prepare("UPDATE users SET password_hash = ?, full_name = ?, role = 'admin' WHERE username = ?");
    $stmt->execute([$hash, $full_name, $username]);
    echo "✅ Admin user 'pritam' updated successfully.<br>";
} else {
    $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, full_name, role) VALUES (?, ?, ?, ?)");
    $stmt->execute([$username, $hash, $full_name, $role]);
    echo "✅ Admin user 'pritam' created successfully.<br>";
}

echo "Hash: " . $hash . "<br>";
echo "<br><strong style='color:red'>⚠️ DELETE THIS FILE NOW for security!</strong>";
?>
