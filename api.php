<?php
// api.php — Backend API ONLY (all business logic, DB operations)
session_start();
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET');
header('Access-Control-Allow-Headers: Content-Type');

require_once 'db.php';

// Auth check
function requireAuth() {
    if (empty($_SESSION['username'])) {
        echo json_encode(['success' => false, 'message' => 'Unauthorized. Please login.', 'redirect' => 'index.html']);
        exit;
    }
}

function requireAdmin() {
    requireAuth();
    if ($_SESSION['role'] !== 'admin') {
        echo json_encode(['success' => false, 'message' => 'Admin access required.']);
        exit;
    }
}

function logActivity($pdo, $action, $details = '') {
    $stmt = $pdo->prepare("INSERT INTO activity_log (user, action, details, ip_address) VALUES (?, ?, ?, ?)");
    $stmt->execute([$_SESSION['username'] ?? 'unknown', $action, $details, $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
}

$raw = file_get_contents('php://input');
$input = json_decode($raw, true);
if (!$input || !is_array($input)) {
    $input = $_POST;
}
if (empty($input)) {
    parse_str($raw, $input);
}
if (empty($input)) $input = [];

$action = $input['action'] ?? $_GET['action'] ?? '';

switch ($action) {

    // ── SESSION CHECK ─────────────────────────────────────────
    case 'check_session':
        if (!empty($_SESSION['username'])) {
            echo json_encode(['success' => true, 'user' => [
                'username' => $_SESSION['username'],
                'full_name' => $_SESSION['full_name'],
                'role' => $_SESSION['role']
            ]]);
        } else {
            echo json_encode(['success' => false]);
        }
        break;

    // ── LOGOUT ────────────────────────────────────────────────
    case 'logout':
        logActivity($pdo, 'LOGOUT', '');
        session_destroy();
        setcookie('remember_token', '', time() - 3600, '/');
        setcookie('remember_user', '', time() - 3600, '/');
        echo json_encode(['success' => true]);
        break;

    // ── DASHBOARD STATS ───────────────────────────────────────
    case 'get_dashboard':
        requireAuth();
        $total_donations = $pdo->query("SELECT COALESCE(SUM(amount),0) as total FROM donations")->fetch()['total'];
        $total_expenses  = $pdo->query("SELECT COALESCE(SUM(amount),0) as total FROM expenses")->fetch()['total'];
        $balance         = $total_donations - $total_expenses;
        $this_month_don  = $pdo->query("SELECT COALESCE(SUM(amount),0) as total FROM donations WHERE MONTH(date)=MONTH(CURDATE()) AND YEAR(date)=YEAR(CURDATE())")->fetch()['total'];
        $this_month_exp  = $pdo->query("SELECT COALESCE(SUM(amount),0) as total FROM expenses WHERE MONTH(date)=MONTH(CURDATE()) AND YEAR(date)=YEAR(CURDATE())")->fetch()['total'];
        $total_donors    = $pdo->query("SELECT COUNT(*) as c FROM donations")->fetch()['c'];
        $total_exp_count = $pdo->query("SELECT COUNT(*) as c FROM expenses")->fetch()['c'];

        // Monthly trend (last 6 months)
        $trend = $pdo->query("
            SELECT DATE_FORMAT(date,'%b %Y') as month, 
                   SUM(amount) as donations,
                   0 as expenses
            FROM donations 
            WHERE date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
            GROUP BY DATE_FORMAT(date,'%Y-%m')
            ORDER BY MIN(date)
        ")->fetchAll();

        // Recent transactions
        $recent_don = $pdo->query("SELECT 'donation' as type, donor_name as name, amount, date, purpose as note FROM donations ORDER BY created_at DESC LIMIT 5")->fetchAll();
        $recent_exp = $pdo->query("SELECT 'expense' as type, reason as name, amount, date, category as note FROM expenses ORDER BY created_at DESC LIMIT 5")->fetchAll();
        $recent = array_merge($recent_don, $recent_exp);
        usort($recent, fn($a,$b) => strtotime($b['date']) - strtotime($a['date']));
        $recent = array_slice($recent, 0, 8);

        // Category breakdown
        $exp_by_cat = $pdo->query("SELECT category, SUM(amount) as total FROM expenses GROUP BY category ORDER BY total DESC")->fetchAll();

        echo json_encode([
            'success' => true,
            'stats' => [
                'total_donations' => (float)$total_donations,
                'total_expenses'  => (float)$total_expenses,
                'balance'         => (float)$balance,
                'this_month_donations' => (float)$this_month_don,
                'this_month_expenses'  => (float)$this_month_exp,
                'total_donors'    => (int)$total_donors,
                'total_expenses_count' => (int)$total_exp_count,
            ],
            'trend' => $trend,
            'recent' => $recent,
            'expense_categories' => $exp_by_cat
        ]);
        break;

    // ── DONATIONS ─────────────────────────────────────────────
    case 'add_donation':
        requireAuth();
        $donor_name  = trim($input['donor_name'] ?? '');
        $amount      = (float)($input['amount'] ?? 0);
        $payment_mode= $input['payment_mode'] ?? 'cash';
        $purpose     = trim($input['purpose'] ?? '');
        $scheme      = trim($input['scheme'] ?? '');
        $date        = $input['date'] ?? date('Y-m-d');
        $note        = trim($input['note'] ?? '');

        if (empty($donor_name) || $amount <= 0) {
            echo json_encode(['success' => false, 'message' => 'Donor name and valid amount required']);
            break;
        }

        $stmt = $pdo->prepare("INSERT INTO donations (donor_name, amount, payment_mode, purpose, scheme, date, added_by, note) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([$donor_name, $amount, $payment_mode, $purpose, $scheme, $date, $_SESSION['username'], $note]);
        logActivity($pdo, 'ADD_DONATION', "₹$amount from $donor_name");
        echo json_encode(['success' => true, 'message' => "Donation of ₹$amount added successfully", 'id' => $pdo->lastInsertId()]);
        break;

    case 'get_donations':
        requireAuth();
        $page  = max(1, (int)($_GET['page'] ?? 1));
        $limit = 20;
        $offset= ($page - 1) * $limit;
        $search= trim($_GET['search'] ?? '');
        $from  = $_GET['from'] ?? '';
        $to    = $_GET['to'] ?? '';

        $where = [];
        $params = [];
        if ($search) { $where[] = "(donor_name LIKE ? OR purpose LIKE ? OR scheme LIKE ?)"; $params = array_merge($params, ["%$search%","%$search%","%$search%"]); }
        if ($from)   { $where[] = "date >= ?"; $params[] = $from; }
        if ($to)     { $where[] = "date <= ?"; $params[] = $to; }
        $whereStr = $where ? "WHERE " . implode(" AND ", $where) : "";

        $total = $pdo->prepare("SELECT COUNT(*) FROM donations $whereStr");
        $total->execute($params);
        $totalCount = $total->fetchColumn();

        $stmt = $pdo->prepare("SELECT * FROM donations $whereStr ORDER BY date DESC, created_at DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll(), 'total' => (int)$totalCount, 'page' => $page, 'pages' => ceil($totalCount/$limit)]);
        break;

    case 'delete_donation':
        requireAdmin();
        $id = (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM donations WHERE id = ?");
        $stmt->execute([$id]);
        logActivity($pdo, 'DELETE_DONATION', "ID: $id");
        echo json_encode(['success' => true, 'message' => 'Donation record deleted']);
        break;

    case 'edit_donation':
        requireAdmin();
        $id = (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("UPDATE donations SET donor_name=?, amount=?, payment_mode=?, purpose=?, scheme=?, date=?, note=? WHERE id=?");
        $stmt->execute([$input['donor_name'], $input['amount'], $input['payment_mode'], $input['purpose'], $input['scheme'], $input['date'], $input['note'], $id]);
        logActivity($pdo, 'EDIT_DONATION', "ID: $id");
        echo json_encode(['success' => true, 'message' => 'Donation updated']);
        break;

    // ── EXPENSES ──────────────────────────────────────────────
    case 'add_expense':
        requireAuth();
        $reason     = trim($input['reason'] ?? '');
        $category   = $input['category'] ?? 'other';
        $amount     = (float)($input['amount'] ?? 0);
        $date       = $input['date'] ?? date('Y-m-d');
        $scheme     = trim($input['scheme'] ?? '');
        $approved_by= trim($input['approved_by'] ?? '');
        $note       = trim($input['note'] ?? '');
        $receipt_no = trim($input['receipt_no'] ?? '');

        if (empty($reason) || $amount <= 0) {
            echo json_encode(['success' => false, 'message' => 'Reason and valid amount required']);
            break;
        }

        $stmt = $pdo->prepare("INSERT INTO expenses (reason, category, amount, date, scheme, approved_by, added_by, note, receipt_no) VALUES (?,?,?,?,?,?,?,?,?)");
        $stmt->execute([$reason, $category, $amount, $date, $scheme, $approved_by, $_SESSION['username'], $note, $receipt_no]);
        logActivity($pdo, 'ADD_EXPENSE', "₹$amount for $reason");
        echo json_encode(['success' => true, 'message' => "Expense of ₹$amount added", 'id' => $pdo->lastInsertId()]);
        break;

    case 'get_expenses':
        requireAuth();
        $page  = max(1, (int)($_GET['page'] ?? 1));
        $limit = 20;
        $offset= ($page - 1) * $limit;
        $search= trim($_GET['search'] ?? '');
        $from  = $_GET['from'] ?? '';
        $to    = $_GET['to'] ?? '';
        $cat   = $_GET['category'] ?? '';

        $where = [];
        $params = [];
        if ($search) { $where[] = "(reason LIKE ? OR scheme LIKE ? OR category LIKE ?)"; $params = array_merge($params, ["%$search%","%$search%","%$search%"]); }
        if ($from)   { $where[] = "date >= ?"; $params[] = $from; }
        if ($to)     { $where[] = "date <= ?"; $params[] = $to; }
        if ($cat)    { $where[] = "category = ?"; $params[] = $cat; }
        $whereStr = $where ? "WHERE " . implode(" AND ", $where) : "";

        $total = $pdo->prepare("SELECT COUNT(*) FROM expenses $whereStr");
        $total->execute($params);
        $totalCount = $total->fetchColumn();

        $stmt = $pdo->prepare("SELECT * FROM expenses $whereStr ORDER BY date DESC, created_at DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll(), 'total' => (int)$totalCount, 'page' => $page, 'pages' => ceil($totalCount/$limit)]);
        break;

    case 'delete_expense':
        requireAdmin();
        $id = (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = ?");
        $stmt->execute([$id]);
        logActivity($pdo, 'DELETE_EXPENSE', "ID: $id");
        echo json_encode(['success' => true, 'message' => 'Expense deleted']);
        break;

    case 'edit_expense':
        requireAdmin();
        $id = (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("UPDATE expenses SET reason=?, category=?, amount=?, date=?, scheme=?, approved_by=?, note=?, receipt_no=? WHERE id=?");
        $stmt->execute([$input['reason'], $input['category'], $input['amount'], $input['date'], $input['scheme'], $input['approved_by'], $input['note'], $input['receipt_no'], $id]);
        logActivity($pdo, 'EDIT_EXPENSE', "ID: $id");
        echo json_encode(['success' => true, 'message' => 'Expense updated']);
        break;

    // ── SCHEMES ───────────────────────────────────────────────
    case 'get_schemes':
        requireAuth();
        $stmt = $pdo->query("SELECT s.*, 
            COALESCE((SELECT SUM(amount) FROM donations WHERE scheme=s.name),0) as donated,
            COALESCE((SELECT SUM(amount) FROM expenses WHERE scheme=s.name),0) as spent
            FROM schemes s ORDER BY status, name");
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll()]);

        break;

    case 'add_scheme':
        requireAdmin();
        $is_public = isset($input['is_public']) ? (int)$input['is_public'] : 0;
        $stmt = $pdo->prepare("INSERT INTO schemes (name, description, budget, start_date, end_date, status, is_public, created_by) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([$input['name'], $input['description'], $input['budget'] ?? 0, $input['start_date'], $input['end_date'], $input['status'] ?? 'active', $is_public, $_SESSION['username']]);
        logActivity($pdo, 'ADD_SCHEME', $input['name'] . ($is_public ? ' [PUBLIC]' : ''));
        echo json_encode(['success' => true, 'message' => 'Scheme created', 'id' => $pdo->lastInsertId()]);
        break;

    case 'edit_scheme':
        requireAdmin();
        $id = (int)($input['id'] ?? 0);
        $is_public = isset($input['is_public']) ? (int)$input['is_public'] : 0;
        $stmt = $pdo->prepare("UPDATE schemes SET name=?, description=?, budget=?, start_date=?, end_date=?, status=?, is_public=? WHERE id=?");
        $stmt->execute([$input['name'], $input['description'], $input['budget'], $input['start_date'], $input['end_date'], $input['status'], $is_public, $id]);
        logActivity($pdo, 'EDIT_SCHEME', "ID: $id" . ($is_public ? ' [PUBLIC]' : ' [PRIVATE]'));
        echo json_encode(['success' => true, 'message' => 'Scheme updated']);
        break;

    case 'delete_scheme':
        requireAdmin();
        $id = (int)($input['id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM schemes WHERE id = ?");
        $stmt->execute([$id]);
        logActivity($pdo, 'DELETE_SCHEME', "ID: $id");
        echo json_encode(['success' => true, 'message' => 'Scheme deleted']);
        break;

    // ── USER MANAGEMENT ───────────────────────────────────────
    case 'get_users':
        requireAdmin();
        $stmt = $pdo->query("SELECT id, username, full_name, role, is_active, created_at FROM users ORDER BY role, username");
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll()]);
        break;

    case 'add_user':
        requireAdmin();
        $username  = trim($input['username'] ?? '');
        $password  = trim($input['password'] ?? '');
        $full_name = trim($input['full_name'] ?? '');
        $role      = $input['role'] ?? 'accountant';

        if (empty($username) || empty($password) || empty($full_name)) {
            echo json_encode(['success' => false, 'message' => 'All fields required']);
            break;
        }
        if (strlen($password) < 6) {
            echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters']);
            break;
        }

        $check = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $check->execute([$username]);
        if ($check->fetch()) {
            echo json_encode(['success' => false, 'message' => 'Username already exists']);
            break;
        }

        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, full_name, role) VALUES (?,?,?,?)");
        $stmt->execute([$username, $hash, $full_name, $role]);
        logActivity($pdo, 'ADD_USER', "Created user: $username ($role)");
        echo json_encode(['success' => true, 'message' => "User '$username' created successfully"]);
        break;

    case 'edit_user':
        requireAdmin();
        $id        = (int)($input['id'] ?? 0);
        $full_name = trim($input['full_name'] ?? '');
        $role      = $input['role'] ?? 'accountant';
        $is_active = (int)($input['is_active'] ?? 1);

        if ($id == $_SESSION['user_id'] && $role !== 'admin') {
            echo json_encode(['success' => false, 'message' => 'Cannot demote yourself']);
            break;
        }

        $stmt = $pdo->prepare("UPDATE users SET full_name=?, role=?, is_active=? WHERE id=?");
        $stmt->execute([$full_name, $role, $is_active, $id]);

        if (!empty($input['new_password'])) {
            if (strlen($input['new_password']) >= 6) {
                $hash = password_hash($input['new_password'], PASSWORD_BCRYPT, ['cost' => 12]);
                $pstmt = $pdo->prepare("UPDATE users SET password_hash=? WHERE id=?");
                $pstmt->execute([$hash, $id]);
            }
        }

        logActivity($pdo, 'EDIT_USER', "Updated user ID: $id");
        echo json_encode(['success' => true, 'message' => 'User updated']);
        break;

    case 'delete_user':
        requireAdmin();
        $id = (int)($input['id'] ?? 0);
        if ($id == $_SESSION['user_id']) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete yourself']);
            break;
        }
        // Don't delete user with username 'pritam'
        $check = $pdo->prepare("SELECT username FROM users WHERE id=?");
        $check->execute([$id]);
        $u = $check->fetch();
        if ($u && $u['username'] === 'pritam') {
            echo json_encode(['success' => false, 'message' => 'Cannot delete main admin account']);
            break;
        }
        $pdo->prepare("DELETE FROM users WHERE id=?")->execute([$id]);
        logActivity($pdo, 'DELETE_USER', "Deleted user ID: $id");
        echo json_encode(['success' => true, 'message' => 'User deleted']);
        break;

    // ── ACTIVITY LOG ──────────────────────────────────────────
    case 'get_activity':
        requireAdmin();
        $limit = min(100, (int)($_GET['limit'] ?? 50));
        $stmt = $pdo->query("SELECT * FROM activity_log ORDER BY created_at DESC LIMIT $limit");
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll()]);
        break;

    // ── REPORTS ───────────────────────────────────────────────
    case 'get_report':
        requireAuth();
        $from  = $_GET['from'] ?? date('Y-01-01');
        $to    = $_GET['to']   ?? date('Y-m-d');
        $type  = $_GET['type'] ?? 'monthly';

        if ($type === 'monthly') {
            $don = $pdo->prepare("SELECT DATE_FORMAT(date,'%b %Y') as period, DATE_FORMAT(date,'%Y-%m') as sortkey, SUM(amount) as total, COUNT(*) as count FROM donations WHERE date BETWEEN ? AND ? GROUP BY DATE_FORMAT(date,'%Y-%m') ORDER BY sortkey");
            $don->execute([$from, $to]);
            $exp = $pdo->prepare("SELECT DATE_FORMAT(date,'%b %Y') as period, DATE_FORMAT(date,'%Y-%m') as sortkey, SUM(amount) as total, COUNT(*) as count FROM expenses WHERE date BETWEEN ? AND ? GROUP BY DATE_FORMAT(date,'%Y-%m') ORDER BY sortkey");
            $exp->execute([$from, $to]);
        } else {
            $don = $pdo->prepare("SELECT YEAR(date) as period, YEAR(date) as sortkey, SUM(amount) as total, COUNT(*) as count FROM donations WHERE date BETWEEN ? AND ? GROUP BY YEAR(date) ORDER BY sortkey");
            $don->execute([$from, $to]);
            $exp = $pdo->prepare("SELECT YEAR(date) as period, YEAR(date) as sortkey, SUM(amount) as total, COUNT(*) as count FROM expenses WHERE date BETWEEN ? AND ? GROUP BY YEAR(date) ORDER BY sortkey");
            $exp->execute([$from, $to]);
        }

        $total_don = $pdo->prepare("SELECT COALESCE(SUM(amount),0) as t FROM donations WHERE date BETWEEN ? AND ?");
        $total_don->execute([$from, $to]);
        $total_exp = $pdo->prepare("SELECT COALESCE(SUM(amount),0) as t FROM expenses WHERE date BETWEEN ? AND ?");
        $total_exp->execute([$from, $to]);

        echo json_encode([
            'success'    => true,
            'donations'  => $don->fetchAll(),
            'expenses'   => $exp->fetchAll(),
            'total_don'  => (float)$total_don->fetch()['t'],
            'total_exp'  => (float)$total_exp->fetch()['t'],
            'from' => $from, 'to' => $to
        ]);
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Unknown action: ' . htmlspecialchars($action)]);
        break;
}
?>