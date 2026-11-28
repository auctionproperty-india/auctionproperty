<?php
// ============================================================
// 📹 User - My Video Meetings (With Popup & Time Restriction)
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

include 'header.php';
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
                // चेक करें कि मीटिंग आज दिखनी चाहिए या नहीं (Weekly Setup)
                $show_meeting = true;
                if (!empty($m['meeting_days'])) {
                    $allowed_days = explode(',', $m['meeting_days']);
                    if (!in_array($today_day, $allowed_days)) {
                        $show_meeting = false;
                    }
                }

                if ($show_meeting):
                    $visible_meetings++;
                    
                    // 🔥 टाइम डिस्प्ले (UTC बग फिक्स)
                    $display_time = 'Any Time';
                    $meeting_ts = 0;
                    if(!empty($m['scheduled_at'])) {
                        // सीधे डेटाबेस के टाइम को फॉर्मेट करें, UTC में कन्वर्ट न करें
                        $meeting_ts = strtotime($m['scheduled_at']);
                        $display_time = date('d M Y, h:i A', $meeting_ts);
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
                            <!-- 🔥 Join Button with JavaScript Check -->
                            <button onclick="checkMeetingTime(<?= $meeting_ts ?>, 'video_room.php?code=<?= htmlspecialchars($m['meeting_code']) ?>')" class="btn btn-primary w-100 fw-bold">
                                <i class="fas fa-sign-in-alt"></i> Join Meeting
                            </button>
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

<!-- 🔥 Popup Modal for Time Restriction -->
<div class="modal fade" id="meetingTimeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 16px; border: none; box-shadow: 0 10px 30px rgba(0,0,0,0.2);">
            <div class="modal-header bg-warning text-dark border-0" style="border-radius: 16px 16px 0 0;">
                <h5 class="modal-title fw-bold"><i class="fas fa-clock"></i> Meeting Not Started</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body text-center p-4">
                <i class="fas fa-hourglass-half fa-3x text-warning mb-3"></i>
                <h5 class="fw-bold mb-3" id="modalMessage">The meeting has not started yet.</h5>
                <p class="text-muted" id="modalSubMessage">You can only join 5 minutes before the scheduled time.</p>
            </div>
            <div class="modal-footer border-0 justify-content-center pb-4">
                <button type="button" class="btn btn-secondary fw-bold px-4" data-bs-dismiss="modal" style="border-radius:20px;">Okay, Got it</button>
            </div>
        </div>
    </div>
</div>

<script>
    function checkMeetingTime(meetingTimestamp, joinLink) {
        // अगर कोई टाइम सेट नहीं है, तो सीधे जॉइन करने दें
        if (meetingTimestamp === 0) {
            window.location.href = joinLink;
            return;
        }

        const now = Math.floor(Date.now() / 1000); // Current time in seconds
        const joinStart = meetingTimestamp - (5 * 60); // 5 minutes before
        const joinEnd = meetingTimestamp + (60 * 60); // 1 hour after

        if (now < joinStart) {
            // 🔥 अभी समय नहीं हुआ है
            const diffMins = Math.ceil((joinStart - now) / 60);
            document.getElementById('modalMessage').innerHTML = "Meeting is scheduled for later.";
            document.getElementById('modalSubMessage').innerHTML = `You can join this meeting 5 minutes before the start time. (Starts in approx ${diffMins} mins)`;
            var myModal = new bootstrap.Modal(document.getElementById('meetingTimeModal'));
            myModal.show();
        } else if (now > joinEnd) {
            // 🔥 समय निकल गया
            document.getElementById('modalMessage').innerHTML = "Meeting has Ended.";
            document.getElementById('modalSubMessage').innerHTML = "This meeting link is no longer valid as the scheduled time has passed.";
            var myModal = new bootstrap.Modal(document.getElementById('meetingTimeModal'));
            myModal.show();
        } else {
            // 🔥 सही समय है, जॉइन करने दें
            window.location.href = joinLink;
        }
    }
</script>

<?php include 'footer.php'; ?>
