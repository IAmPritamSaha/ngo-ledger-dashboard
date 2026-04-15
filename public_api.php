<?php
// public_api.php — Public API, NO authentication required
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
require_once 'db.php';
$action = $_GET['action'] ?? '';
switch ($action) {
    case 'get_public_schemes':
        try {
            $stmt = $pdo->query("
                SELECT s.id, s.name, s.description, s.budget, s.start_date, s.end_date, s.status,
                COALESCE((SELECT SUM(amount) FROM donations WHERE scheme=s.name),0) as donated,
                COALESCE((SELECT SUM(amount) FROM expenses WHERE scheme=s.name),0) as spent
                FROM schemes s WHERE s.is_public=1 AND s.status='active' ORDER BY s.name
            ");
            $schemes = $stmt->fetchAll();

            foreach ($schemes as &$scheme) {
                // Donors
                $dstmt = $pdo->prepare("SELECT donor_name, amount, date, payment_mode FROM donations WHERE scheme=? ORDER BY date DESC, created_at DESC");
                $dstmt->execute([$scheme['name']]);
                $scheme['donors'] = $dstmt->fetchAll();

                // Expenses
                $estmt = $pdo->prepare("SELECT reason, category, amount, date FROM expenses WHERE scheme=? ORDER BY date DESC, created_at DESC");
                $estmt->execute([$scheme['name']]);
                $scheme['expenses'] = $estmt->fetchAll();
            }
            unset($scheme);

            echo json_encode(['success'=>true,'schemes'=>$schemes]);
        } catch(Exception $e) {
            echo json_encode(['success'=>false,'schemes'=>[]]);
        }
        break;
    default:
        echo json_encode(['success'=>false,'message'=>'Unknown action']);
        break;
}
?>