<?php
// debug.php — SHOWS EVERYTHING, DELETE AFTER USE!
error_reporting(E_ALL);
ini_set('display_errors', 1);

echo "<h2>🔍 NGO Debug Tool</h2>";
echo "<hr>";

// Step 1: DB Connection
echo "<h3>Step 1: Database Connection</h3>";
try {
    $pdo = new PDO("mysql:host=localhost;dbname=ngo_accounts;charset=utf8", "root", "");
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    echo "<p style='color:green'>✅ DB Connected OK</p>";
} catch(Exception $e) {
    echo "<p style='color:red'>❌ DB Error: " . $e->getMessage() . "</p>";
    echo "<p>Make sure: database name is <strong>ngo_accounts</strong>, username is <strong>root</strong>, password is <strong>empty</strong></p>";
    exit;
}

// Step 2: Check users table
echo "<h3>Step 2: Users Table</h3>";
try {
    $stmt = $pdo->query("SELECT id, username, full_name, role, is_active, LEFT(password_hash,20) as hash_preview FROM users");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($users)) {
        echo "<p style='color:red'>❌ NO USERS IN TABLE! Run setup_admin.php first.</p>";
    } else {
        echo "<table border='1' cellpadding='6' style='border-collapse:collapse'>";
        echo "<tr><th>ID</th><th>Username</th><th>Full Name</th><th>Role</th><th>Active</th><th>Hash Preview</th></tr>";
        foreach($users as $u) {
            echo "<tr><td>{$u['id']}</td><td><strong>{$u['username']}</strong></td><td>{$u['full_name']}</td><td>{$u['role']}</td><td>{$u['is_active']}</td><td>{$u['hash_preview']}...</td></tr>";
        }
        echo "</table>";
    }
} catch(Exception $e) {
    echo "<p style='color:red'>❌ Table error: " . $e->getMessage() . "</p>";
    echo "<p>Maybe table doesn't exist — run setup.sql in phpMyAdmin first!</p>";
    exit;
}

echo "<hr>";

// Step 3: Test password verify
echo "<h3>Step 3: Password Test for 'pritam'</h3>";
$stmt = $pdo->prepare("SELECT * FROM users WHERE username = 'pritam'");
$stmt->execute();
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    echo "<p style='color:red'>❌ User 'pritam' NOT FOUND in database!</p>";
    echo "<p>→ Run setup_admin.php to create it.</p>";
} else {
    echo "<p style='color:green'>✅ User found! ID: {$user['id']}, Active: {$user['is_active']}</p>";
    echo "<p>Full hash: <code style='font-size:11px'>{$user['password_hash']}</code></p>";
    
    $testPass = 'pritam';
    if (password_verify($testPass, $user['password_hash'])) {
        echo "<p style='color:green'>✅ password_verify('pritam', hash) = TRUE ← Login SHOULD work!</p>";
    } else {
        echo "<p style='color:red'>❌ password_verify FAILED — Hash is wrong or corrupted!</p>";
        echo "<p>→ Re-run setup_admin.php to regenerate the hash.</p>";
        
        // Try to fix it right now
        echo "<h3>🔧 Auto-fixing now...</h3>";
        $newHash = password_hash('pritam', PASSWORD_DEFAULT);
        $fix = $pdo->prepare("UPDATE users SET password_hash = ?, is_active = 1 WHERE username = 'pritam'");
        $fix->execute([$newHash]);
        
        // Verify fix
        $stmt2 = $pdo->prepare("SELECT password_hash FROM users WHERE username = 'pritam'");
        $stmt2->execute();
        $fixed = $stmt2->fetch(PDO::FETCH_ASSOC);
        
        if (password_verify('pritam', $fixed['password_hash'])) {
            echo "<p style='color:green'>✅ FIXED! Hash updated. Try login now: pritam / pritam</p>";
        } else {
            echo "<p style='color:red'>❌ Still failing. Serious PHP issue.</p>";
        }
    }
}

echo "<hr>";

// Step 4: Session test
echo "<h3>Step 4: Session Test</h3>";
session_start();
$_SESSION['test'] = 'working';
if ($_SESSION['test'] === 'working') {
    echo "<p style='color:green'>✅ Sessions working OK</p>";
} else {
    echo "<p style='color:red'>❌ Sessions NOT working</p>";
}

echo "<hr>";
echo "<h3>Step 5: PHP Info</h3>";
echo "<p>PHP Version: <strong>" . phpversion() . "</strong></p>";
echo "<p>password_hash available: <strong>" . (function_exists('password_hash') ? '✅ YES' : '❌ NO') . "</strong></p>";
echo "<p>password_verify available: <strong>" . (function_exists('password_verify') ? '✅ YES' : '❌ NO') . "</strong></p>";

echo "<hr>";
echo "<p><strong>⚠️ DELETE debug.php after you're done!</strong></p>";
echo "<p><a href='login.html'>→ Go to Login Page</a></p>";
?>