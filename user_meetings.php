<?php
// ============================================================
// 📹 User - My Video Meetings (With Time Restriction & UI Fix)
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

// 🔥 भारतीय समय (IST) सेट करें
date_default_timezone_set('Asia/Kolkata');

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

$user_stmt = $pdo->prepare("SELECT ba_status FROM users WHERE id = ?");
$user_stmt->execute([$user_id]);
$user_ba = $user_stmt->fetchColumn() ?: 'none';

$sql = "SELECT m.*, u.name as host_name 
        FROM video_meetings m 
        JOIN users u ON m.host_id = u.id 
        WHERE (m.is_public = TRUE OR m.user_id = ?) 
        AND (m.target_audience = 'all' OR (m.target_audience = 'ba_only' AND ? = 'active'))
        ORDER BY m.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute([$user_id, $user_ba]);
$meetings = $stmt->fetchAll();

// आज का दिन (0 = Sunday, 1 = Monday...)
$today_day = date('w'); 
$current_time = time();

include 'header.php'; // 🔥 Header include किया (यही UI को ठीक करेगा)
?>

<div class="container-fluid mt-4 mb-5">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3 class="fw-bold m-0"><i class="fas fa-video text-primary"></i> My Video Meetings</h3>
        <a href="user_dashboard.php" class="btn btn-outline-secondary fw-bold" style="border-radius:20px;"><i class="fas fa-arrow-left"></i> Back</a>
    </div>

    <div class="row">
        <?php 
        $visible_meetings = 0;
        if(count($meetings) > 0): 
            foreach($meetings as $m):
                // 🔥 चेक करें कि मीटिंग आज दिखनी चाहिए या नहीं (Weekly Setup)
                $show_meeting = true;
                if (!empty($m['meeting_days'])) {
                    $allowed_days = explode(',', $m['meeting_days']);
                    if (!in_array($today_day, $allowed_days)) {
                        $show_meeting = false;
                    }
                }

                if ($show_meeting):
                    $visible_meetings++;
                    
                    $display_time = 'Any Time';
                    $join_btn = '<a href="video_room.php?code='.htmlspecialchars($m['meeting_code']).'" class="btn btn-primary w-100 fw-bold"><i class="fas fa-sign-in-alt"></i> Join Meeting</a>';
                    
                    // 🔥 Time Restriction Logic
                    if(!empty($m['scheduled_at'])) {
                        $dt = new DateTime($m['scheduled_at'], new DateTimeZone('UTC'));
                        $dt->setTimezone(new DateTimeZone('Asia/Kolkata'));
                        $display_time = $dt->format('d M Y, h:i A');
                        
                        $meeting_timestamp = $dt->getTimestamp();
                        $join_start_time = $meeting_timestamp - (5 * 60); // 5 मिनट पहले
                        $join_end_time = $meeting_timestamp + (60 * 60); // 1 घंटे बाद

                        if ($current_time < $join_start_time) {
                            // अभी समय नहीं हुआ
                            $join_btn = '<button class="btn btn-secondary w-100 fw-bold" disabled><i class="fas fa-clock"></i> Starts at '.date('h:i A', $join_start_time).'</button>';
                        } elseif ($current_time >= $join_start_time && $current_time <= $join_end_time) {
                            // समय हो गया है, जॉइन कर सकते हैं
                            $join_btn = '<a href="video_room.php?code='.htmlspecialchars($m['meeting_code']).'" class="btn btn-success w-100 fw-bold"><i class="fas fa-sign-in-alt"></i> Join Now</a>';
                        } else {
                            // समय निकल गया (Expired)
                            $join_btn = '<button class="btn btn-danger w-100 fw-bold" disabled><i class="fas fa-times-circle"></i> Meeting Ended</button>';
                        }
                    }
        ?>
            <div class="col-md-4 mb-4">
                <div class="card border-0 shadow-sm" style="border-radius:16px;">
                    <div class="card-body p-4 text-center d-flex flex-column">
                        <div class="mb-3 position-relative">
                            <i class="fas fa-video fa-3x <?= $m['is_public'] ? 'text-success' : 'text-primary' ?> opacity-50"></i>
                            <?php if($m['target_audience'] == 'ba_only'): ?>
                                <span class="badge bg-warning text-dark position-absolute top-0 end-0 m-1">Exclusive BA</span>
                            <?php endif; ?>
                        </div>
                        <h5 class="fw-bold"><?= htmlspecialchars($m['title']) ?></h5>
                        <p class="text-muted small mb-1">Host: <?= htmlspecialchars($m['host_name']) ?></p>
                        <p class="text-muted small mb-3"><i class="far fa-clock"></i> <?= $display_time ?></p>
                        
                        <div class="mt-auto">
                            <?= $join_btn ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php 
                endif;
            endforeach; 
        endif;
        
        if ($visible_meetings == 0): ?>
            <div class="col-12 text-center py-5">
                <h5 class="text-muted">No meetings scheduled for today.</h5>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include 'footer.php'; ?>
