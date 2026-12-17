<?php
// ============================================================
// ✏️ Edit Property – Secure (Password Protected + Supabase)
// ============================================================

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] != 'admin' && $_SESSION['role'] != 'sub_admin')) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$is_admin = ($_SESSION['role'] == 'admin' || $_SESSION['role'] == 'sub_admin');
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// ============================================================
// 🔥 PASSWORD PROTECTION (Same session as properties.php)
// ============================================================
$edit_access_granted = isset($_SESSION['property_edit_access']) && $_SESSION['property_edit_access'] === true;
$requires_edit_password = false;
$password_error = '';

// Handle password verification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'verify_edit_password') {
    $admin_password = $_POST['admin_password'] ?? '';
    
    $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $admin = $stmt->fetch();

    if ($admin && password_verify($admin_password, $admin['password'])) {
        $_SESSION['property_edit_access'] = true;
        header("Location: edit_property.php?id=" . $id);
        exit;
    } else {
        $password_error = "❌ Incorrect admin password! Access denied.";
        $requires_edit_password = true;
    }
}

// Lock edit mode
if (isset($_GET['lock_edit'])) {
    unset($_SESSION['property_edit_access']);
    header("Location: properties.php");
    exit;
}

// If not granted, show password prompt
if (!$edit_access_granted) {
    $requires_edit_password = true;
}
// ============================================================

// Date/Time parsers (safe include)
if (!function_exists('parseDate')) {
    function parseDate($dateStr) {
        if (empty($dateStr) || trim($dateStr) === '') return null;
        $dateStr = trim($dateStr);
        $parts = explode(' ', $dateStr);
        $dateStr = $parts[0];
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $dateStr, $m)) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        if (preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})$/', $dateStr, $m)) {
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }
        $ts = strtotime($dateStr);
        if ($ts !== false && $ts > 0) return date('Y-m-d', $ts);
        return null;
    }
}

if (!function_exists('parseDateTimeFlexible')) {
    function parseDateTimeFlexible($str) {
        if (empty($str) || trim($str) === '') return null;
        $str = trim($str);
        $lower = strtolower($str);
        if (in_array($lower, ['#value!', 'na', 'n/a', 'null', '-', 'club', 'club case'])) return null;

        $year = 0; $month = 0; $day = 0; $timePart = '';

        if (preg_match('/^(\d{4})[\/\-\.](\d{1,2})[\/\-\.](\d{1,2})\s*(.*)$/', $str, $m)) {
            $year = (int)$m[1]; $month = (int)$m[2]; $day = (int)$m[3]; $timePart = trim($m[4]);
        } elseif (preg_match('/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{2,4})\s*(.*)$/', $str, $m)) {
            $day = (int)$m[1]; $month = (int)$m[2]; $year = (int)$m[3];
            if ($year < 100) $year += 2000;
            $timePart = trim($m[4]);
        } else {
            $ts = strtotime($str);
            if ($ts !== false && $ts > 0) return date('Y-m-d H:i:s', $ts);
            return null;
        }

        $hour = 0; $minute = 0; $second = 0;
        if (!empty($timePart)) {
            if (preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?\s*(AM|PM|am|pm)$/', $timePart, $t)) {
                $hour = (int)$t[1]; $minute = (int)$t[2];
                $second = isset($t[3]) && $t[3] !== '' ? (int)$t[3] : 0;
                $ampm = strtoupper($t[4]);
                if ($ampm === 'PM' && $hour < 12) $hour += 12;
                if ($ampm === 'AM' && $hour == 12) $hour = 0;
            } elseif (preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/', $timePart, $t)) {
                $hour = (int)$t[1]; $minute = (int)$t[2];
                $second = isset($t[3]) && $t[3] !== '' ? (int)$t[3] : 0;
            } elseif (preg_match('/^(\d{1,2})$/', $timePart, $t)) {
                $hour = (int)$t[1];
            }
        }

        if ($month < 1 || $month > 12 || $day < 1 || $day > 31 || $year < 1900 || $year > 2100) return null;
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59 || $second < 0 || $second > 59) return null;
        if (!checkdate($month, $day, $year)) return null;

        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }
}

// ============================================================
// HANDLE UPDATE SUBMISSION
// ============================================================
$upload_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_property') {
    if (!$edit_access_granted) {
        die("❌ Unauthorized action. Please verify admin password first.");
    }

    // Load current property first
    $stmt = $pdo->prepare("SELECT * FROM properties WHERE id = ?");
    $stmt->execute([$id]);
    $current_prop = $stmt->fetch();
    if (!$current_prop) die("Property not found!");

    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price = (float)($_POST['price'] ?? 0);
    $location = trim($_POST['location'] ?? '');
    $city = trim($_POST['city'] ?? '');
    $state = trim($_POST['state'] ?? '');
    $type = trim($_POST['type'] ?? '');
    $bank_name = trim($_POST['bank_name'] ?? '');
    $sqft = (float)($_POST['sqft'] ?? 0);
    $possession_type = trim($_POST['possession_type'] ?? '');
    $borrower_name = trim($_POST['borrower_name'] ?? '');
    $emd_amount = (float)($_POST['emd_amount'] ?? 0);
    $bid_increment = (float)($_POST['bid_increment'] ?? 0);
    $emd_deadline = trim($_POST['emd_deadline'] ?? '');
    $auction_start_time = trim($_POST['auction_start_time'] ?? '');
    $auction_end_time = trim($_POST['auction_end_time'] ?? '');
    $locality = trim($_POST['locality'] ?? '');
    $reserve_price_per_sqft = (float)($_POST['reserve_price_per_sqft'] ?? 0);
    $contact_number = trim($_POST['contact_number'] ?? '');
    $status = trim($_POST['status'] ?? 'available');
    $auction_date = trim($_POST['auction_date'] ?? '');
    $inspection_date = trim($_POST['inspection_date'] ?? '');
    $inspection_time = trim($_POST['inspection_time'] ?? '');
    $notice_date = trim($_POST['notice_date'] ?? '');
    $baanknet_id = trim($_POST['baanknet_id'] ?? '');
    $notice_link = trim($_POST['notice_link'] ?? '');
    $source = trim($_POST['source'] ?? '');
    $google_location = trim($_POST['google_location'] ?? ($current_prop['google_location'] ?? ''));

    $auction_date_parsed = parseDate($auction_date);
    $inspection_date_parsed = parseDate($inspection_date);
    $notice_date_parsed = parseDate($notice_date);
    $emd_deadline_parsed = parseDateTimeFlexible($emd_deadline);
    $auction_start_parsed = parseDateTimeFlexible($auction_start_time);
    $auction_end_parsed = parseDateTimeFlexible($auction_end_time);

    // Image Upload
    $image_url_path = $current_prop['image_url'] ?? null;
    if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] === UPLOAD_ERR_OK) {
        $img_ext = strtolower(pathinfo(basename($_FILES['image_file']['name']), PATHINFO_EXTENSION));
        if (in_array($img_ext, ['jpg','jpeg','png','webp','gif'])) {
            $uploaded = uploadFileToCloud($_FILES['image_file'], 'property_images');
            if ($uploaded) {
                if (!empty($image_url_path)) deleteCloudFileByUrl($image_url_path);
                $image_url_path = $uploaded;
            } else {
                $upload_error = "Failed to upload image to cloud.";
            }
        }
    }
    if (isset($_POST['remove_image']) && $_POST['remove_image'] == '1') {
        if (!empty($image_url_path)) deleteCloudFileByUrl($image_url_path);
        $image_url_path = null;
    }

    // Admin Document Upload
    $admin_document_path = $current_prop['admin_document'] ?? null;
    if (isset($_FILES['admin_document']) && $_FILES['admin_document']['error'] === UPLOAD_ERR_OK) {
        $file_ext = strtolower(pathinfo(basename($_FILES['admin_document']['name']), PATHINFO_EXTENSION));
        if (in_array($file_ext, ['pdf','jpg','jpeg','png'])) {
            $uploaded = uploadFileToCloud($_FILES['admin_document'], 'admin_documents');
            if ($uploaded) {
                if (!empty($admin_document_path)) deleteCloudFileByUrl($admin_document_path);
                $admin_document_path = $uploaded;
            } else {
                $upload_error = $upload_error ?: "Failed to upload document to cloud.";
            }
        }
    }
    if (isset($_POST['remove_admin_document']) && $_POST['remove_admin_document'] == '1') {
        if (!empty($admin_document_path)) deleteCloudFileByUrl($admin_document_path);
        $admin_document_path = null;
    }

    if (empty($upload_error)) {
        $stmt = $pdo->prepare("
            UPDATE properties SET 
                title = ?, description = ?, price = ?, location = ?, city = ?, state = ?, 
                type = ?, bank_name = ?, sqft = ?, possession_type = ?, borrower_name = ?, 
                emd_amount = ?, bid_increment = ?, emd_deadline = ?, auction_start_time = ?, 
                auction_end_time = ?, locality = ?, reserve_price_per_sqft = ?, 
                contact_number = ?, status = ?, auction_date = ?, inspection_date = ?,
                admin_document = ?, image_url = ?, inspection_time = ?, notice_date = ?,
                baanknet_id = ?, notice_link = ?, source = ?, google_location = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $title, $description, $price, $location, $city, $state, $type, $bank_name,
            $sqft, $possession_type, $borrower_name, $emd_amount, $bid_increment,
            $emd_deadline_parsed, $auction_start_parsed, $auction_end_parsed, $locality,
            $reserve_price_per_sqft, $contact_number, $status, $auction_date_parsed,
            $inspection_date_parsed, $admin_document_path, $image_url_path,
            $inspection_time, $notice_date_parsed, $baanknet_id, $notice_link, $source,
            $google_location, $id
        ]);

        // Gallery images upload
        if (!empty($_FILES['images']['name'][0])) {
            $maxOrder = 0;
            try {
                $q = $pdo->prepare("SELECT COALESCE(MAX(display_order), 0) FROM property_images WHERE property_id = ?");
                $q->execute([$id]);
                $maxOrder = (int)$q->fetchColumn();
            } catch (Exception $e) {}

            foreach ($_FILES['images']['name'] as $i => $name) {
                if ($_FILES['images']['error'][$i] !== UPLOAD_ERR_OK) continue;
                $ext = strtolower(pathinfo(basename($name), PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg','jpeg','png','webp','gif'])) continue;

                $single = [
                    'name' => $_FILES['images']['name'][$i],
                    'type' => $_FILES['images']['type'][$i],
                    'tmp_name' => $_FILES['images']['tmp_name'][$i],
                    'error' => $_FILES['images']['error'][$i],
                    'size' => $_FILES['images']['size'][$i],
                ];
                $url = uploadFileToCloud($single, 'property_images');
                if ($url) {
                    $pdo->prepare("INSERT INTO property_images (property_id, image_url, display_order, created_at) VALUES (?, ?, ?, NOW())")
                        ->execute([$id, $url, ++$maxOrder]);
                }
            }
        }

        header("Location: properties.php?msg=updated");
        exit;
    }
}

// Fetch property for display
$stmt = $pdo->prepare("SELECT * FROM properties WHERE id = ?");
$stmt->execute([$id]);
$prop = $stmt->fetch();
if (!$prop) die("Property not found!");

$existing_images = [];
try {
    $img_stmt = $pdo->prepare("SELECT * FROM property_images WHERE property_id = ? ORDER BY display_order ASC, id ASC");
    $img_stmt->execute([$id]);
    $existing_images = $img_stmt->fetchAll();
} catch (Exception $e) {}

$display_auction_date = !empty($prop['auction_date']) ? date('d/m/Y', strtotime($prop['auction_date'])) : '';
$display_inspection_date = !empty($prop['inspection_date']) ? date('d/m/Y', strtotime($prop['inspection_date'])) : '';
$display_notice_date = !empty($prop['notice_date']) ? date('d/m/Y', strtotime($prop['notice_date'])) : '';
$display_emd_deadline = !empty($prop['emd_deadline']) ? date('d/m/Y h:i A', strtotime($prop['emd_deadline'])) : '';
$display_auction_start = !empty($prop['auction_start_time']) ? date('d/m/Y h:i A', strtotime($prop['auction_start_time'])) : '';
$display_auction_end = !empty($prop['auction_end_time']) ? date('d/m/Y h:i A', strtotime($prop['auction_end_time'])) : '';

include 'header.php';
?>

<?php if ($requires_edit_password): ?>
    <!-- PASSWORD PROMPT -->
    <div class="container py-5">
        <div class="card shadow-lg border-0 rounded-4 mx-auto" style="max-width: 500px;">
            <div class="card-header bg-danger text-white p-3 rounded-top-4">
                <h5 class="mb-0"><i class="fas fa-lock me-2"></i> Security Check Required</h5>
            </div>
            <div class="card-body p-5 text-center">
                <i class="fas fa-user-shield fa-4x text-danger mb-3"></i>
                <h4 class="fw-bold mb-3">Edit Protection is Enabled</h4>
                <p class="text-muted mb-4">Please enter your admin login password to edit this property.</p>

                <?php if ($password_error): ?>
                    <div class="alert alert-danger d-inline-block px-4"><?= $password_error ?></div>
                <?php endif; ?>

                <form method="POST">
                    <input type="hidden" name="action" value="verify_edit_password">
                    <div class="mb-3">
                        <input type="password" name="admin_password" class="form-control form-control-lg text-center" placeholder="Enter Admin Password" required autofocus>
                    </div>
                    <button type="submit" class="btn btn-danger btn-lg w-100 rounded-pill mb-2">
                        <i class="fas fa-unlock me-2"></i> Unlock Edit Mode
                    </button>
                    <a href="properties.php" class="btn btn-light border w-100 rounded-pill py-2">Cancel</a>
                </form>
            </div>
        </div>
    </div>
<?php else: ?>

<!-- EDIT FORM -->
<div class="container mt-4 mb-5">
    <div class="card shadow-lg border-0 rounded-4">
        <div class="card-header bg-primary text-white p-3 rounded-top-4 d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="fas fa-edit me-2"></i> Edit Property #<?= $id ?></h5>
            <a href="properties.php?lock_edit=1" class="btn btn-sm btn-light text-danger fw-bold rounded-pill">
                <i class="fas fa-lock me-1"></i> Lock Edit Mode
            </a>
        </div>
        <div class="card-body p-4">

            <?php if (!empty($upload_error)): ?>
                <div class="alert alert-danger">⚠️ <?= htmlspecialchars($upload_error) ?></div>
            <?php endif; ?>

            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="update_property">

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Title *</label>
                        <input type="text" name="title" class="form-control" required value="<?= htmlspecialchars($prop['title'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Address / Location *</label>
                        <input type="text" name="location" class="form-control" required value="<?= htmlspecialchars($prop['location'] ?? '') ?>">
                    </div>

                    <div class="col-md-3">
                        <label class="form-label fw-bold">Reserve Price (₹) *</label>
                        <input type="number" name="price" class="form-control" required step="0.01" value="<?= htmlspecialchars($prop['price'] ?? '') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-bold">Price per Sq Ft</label>
                        <input type="number" name="reserve_price_per_sqft" class="form-control" step="0.01" value="<?= htmlspecialchars($prop['reserve_price_per_sqft'] ?? '') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-bold">Area (Sq Ft)</label>
                        <input type="number" name="sqft" class="form-control" value="<?= htmlspecialchars($prop['sqft'] ?? '') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-bold">Property Type</label>
                        <?php $currentType = $prop['type'] ?? ''; ?>
                        <select name="type" class="form-control">
                            <option value="">-- Select Type --</option>
                            <?php foreach (['Flat','Plot','Shop','Land','House','Land & Building','Car/Vehicle','Commercial','Office','Row House','Bungalow','Other'] as $pt): ?>
                                <option value="<?= htmlspecialchars($pt) ?>" <?= ($currentType === $pt) ? 'selected' : '' ?>><?= htmlspecialchars($pt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-bold">Borrower Name</label>
                        <input type="text" name="borrower_name" class="form-control" value="<?= htmlspecialchars($prop['borrower_name'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Bank Name</label>
                        <input type="text" name="bank_name" class="form-control" value="<?= htmlspecialchars($prop['bank_name'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Possession</label>
                        <?php $currentPoss = $prop['possession_type'] ?? ''; ?>
                        <select name="possession_type" class="form-control">
                            <option value="Physical" <?= $currentPoss == 'Physical' ? 'selected' : '' ?>>Physical</option>
                            <option value="Symbolic" <?= $currentPoss == 'Symbolic' ? 'selected' : '' ?>>Symbolic</option>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-bold">Locality</label>
                        <input type="text" name="locality" class="form-control" value="<?= htmlspecialchars($prop['locality'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">City *</label>
                        <input type="text" name="city" class="form-control" required value="<?= htmlspecialchars($prop['city'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">State</label>
                        <input type="text" name="state" class="form-control" value="<?= htmlspecialchars($prop['state'] ?? '') ?>">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-bold">EMD Amount (₹)</label>
                        <input type="number" name="emd_amount" class="form-control" step="0.01" value="<?= htmlspecialchars($prop['emd_amount'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">BID Increment (₹)</label>
                        <input type="number" name="bid_increment" class="form-control" step="0.01" value="<?= htmlspecialchars($prop['bid_increment'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">EMD Deadline</label>
                        <input type="text" name="emd_deadline" class="form-control" value="<?= htmlspecialchars($display_emd_deadline) ?>">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-bold">Auction Start</label>
                        <input type="text" name="auction_start_time" class="form-control" value="<?= htmlspecialchars($display_auction_start) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Auction End</label>
                        <input type="text" name="auction_end_time" class="form-control" value="<?= htmlspecialchars($display_auction_end) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Auction Date (DD/MM/YYYY) *</label>
                        <input type="text" name="auction_date" class="form-control" required value="<?= htmlspecialchars($display_auction_date) ?>">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-bold">Inspection Date</label>
                        <input type="text" name="inspection_date" class="form-control" value="<?= htmlspecialchars($display_inspection_date) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Inspection Time</label>
                        <input type="text" name="inspection_time" class="form-control" placeholder="e.g. 11am to 4pm" value="<?= htmlspecialchars($prop['inspection_time'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Notice Date</label>
                        <input type="text" name="notice_date" class="form-control" placeholder="DD/MM/YYYY" value="<?= htmlspecialchars($display_notice_date) ?>">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-bold">Baanknet Property ID</label>
                        <input type="text" name="baanknet_id" class="form-control" value="<?= htmlspecialchars($prop['baanknet_id'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Source</label>
                        <input type="text" name="source" class="form-control" value="<?= htmlspecialchars($prop['source'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Bank Official Notice Link</label>
                        <input type="url" name="notice_link" class="form-control" value="<?= htmlspecialchars($prop['notice_link'] ?? '') ?>">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-bold">Contact Number</label>
                        <input type="text" name="contact_number" class="form-control" value="<?= htmlspecialchars($prop['contact_number'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Status</label>
                        <?php $currentStatus = $prop['status'] ?? 'available'; ?>
                        <select name="status" class="form-control">
                            <option value="available" <?= $currentStatus == 'available' ? 'selected' : '' ?>>Available</option>
                            <option value="sold" <?= $currentStatus == 'sold' ? 'selected' : '' ?>>Sold</option>
                            <option value="pending" <?= $currentStatus == 'pending' ? 'selected' : '' ?>>Pending</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Google Map Link</label>
                        <input type="text" name="google_location" class="form-control" value="<?= htmlspecialchars($prop['google_location'] ?? '') ?>">
                    </div>

                    <!-- MAIN IMAGE -->
                    <div class="col-md-6">
                        <label class="form-label fw-bold text-primary"><i class="fas fa-image me-1"></i> Main / Cover Image</label>
                        <?php if(!empty($prop['image_url'])): ?>
                            <div class="mb-2 p-2 border rounded bg-light d-flex align-items-center gap-3">
                                <img src="<?= htmlspecialchars($prop['image_url']) ?>" style="width:70px;height:70px;object-fit:cover;border-radius:8px;">
                                <div class="form-check">
                                    <input type="checkbox" name="remove_image" value="1" class="form-check-input" id="remove_image">
                                    <label class="form-check-label text-danger small fw-bold" for="remove_image">Remove Current Image</label>
                                </div>
                            </div>
                        <?php endif; ?>
                        <input type="file" name="image_file" class="form-control" accept="image/*">
                        <small class="text-muted">Leave empty to keep current image.</small>
                    </div>

                    <!-- GALLERY -->
                    <div class="col-md-6">
                        <label class="form-label fw-bold text-success"><i class="fas fa-images me-1"></i> Add Gallery Images</label>
                        <input type="file" name="images[]" class="form-control" accept="image/*" multiple>
                        <small class="text-muted">Select multiple images to add to existing gallery.</small>
                        <?php if (!empty($existing_images)): ?>
                            <div class="mt-2 d-flex flex-wrap gap-2">
                                <?php foreach($existing_images as $img): ?>
                                    <img src="<?= htmlspecialchars($img['image_url']) ?>" style="width:55px;height:55px;object-fit:cover;border-radius:6px;border:1px solid #ddd;">
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- ADMIN DOCUMENT -->
                    <div class="col-12">
                        <label class="form-label fw-bold text-danger"><i class="fas fa-file-pdf me-1"></i> Admin Document (PDF/JPG/PNG)</label>
                        <?php if(!empty($prop['admin_document'])): ?>
                            <div class="mb-2 p-2 border rounded bg-light d-flex align-items-center gap-3">
                                <i class="fas fa-file-pdf text-danger fs-3"></i>
                                <a href="<?= htmlspecialchars($prop['admin_document']) ?>" target="_blank" class="fw-bold">View Current Document</a>
                                <div class="form-check ms-auto">
                                    <input type="checkbox" name="remove_admin_document" value="1" class="form-check-input" id="remove_admin_document">
                                    <label class="form-check-label text-danger small fw-bold" for="remove_admin_document">Remove Document</label>
                                </div>
                            </div>
                        <?php endif; ?>
                        <input type="file" name="admin_document" class="form-control" accept=".pdf,.jpg,.jpeg,.png">
                    </div>

                    <div class="col-12">
                        <label class="form-label fw-bold">Description</label>
                        <textarea name="description" class="form-control" rows="4"><?= htmlspecialchars($prop['description'] ?? '') ?></textarea>
                    </div>

                    <div class="col-12 mt-4">
                        <button type="submit" class="btn btn-success btn-lg rounded-pill px-5">
                            <i class="fas fa-save me-2"></i> Update Property
                        </button>
                        <a href="properties.php" class="btn btn-secondary btn-lg rounded-pill px-4 ms-2">Cancel</a>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<?php endif; ?>

<?php include 'footer.php'; ?>
