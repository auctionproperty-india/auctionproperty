<?php
// ============================================================
// 📢 Admin Notification Manager (Permanent Cloud Storage Fix)
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

// Only Admin can access
if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'admin') {
    header("Location: login.php");
    exit;
}

$message = '';
$error = '';

// Fetch existing notification
$stmt = $pdo->query("SELECT * FROM admin_notifications ORDER BY id DESC LIMIT 1");
$notification = $stmt->fetch();

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $title = trim($_POST['title']);
    $message_text = trim($_POST['message']);
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    
    // पुरानी इमेज को डिफ़ॉल्ट रूप से सेव रखें
    $image_url = $notification['image_url'] ?? ''; 

    // 🔥 Image Upload to Supabase via Base64 (No size limit issue)
    if (isset($_POST['image_base64']) && !empty($_POST['image_base64'])) {
        $uploaded_url = uploadBase64ToCloud($_POST['image_base64'], 'admin_notifications');
        
        if ($uploaded_url) {
            // अगर पुरानी इमेज क्लाउड में थी, तो उसे डिलीट करें
            if (!empty($notification['image_url']) && strpos($notification['image_url'], 'http') === 0) {
                deleteCloudFileByUrl($notification['image_url']);
            }
            $image_url = $uploaded_url;
        } else {
            $err_detail = $GLOBALS['supabase_last_error'] ?? 'Check Supabase keys.';
            $error = "❌ Cloud image upload failed. Details: " . htmlspecialchars($err_detail);
        }
    }

    if (empty($title)) {
        $error = "❌ Title is required.";
    } elseif (empty($error)) {
        if ($notification) {
            // Update existing
            $update = $pdo->prepare("UPDATE admin_notifications SET title = ?, message = ?, image_url = ?, is_active = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
            $update->execute([$title, $message_text, $image_url, $is_active, $notification['id']]);
            $message = "✅ Notification updated successfully!";
        } else {
            // Insert new
            $insert = $pdo->prepare("INSERT INTO admin_notifications (title, message, image_url, is_active) VALUES (?, ?, ?, ?)");
            $insert->execute([$title, $message_text, $image_url, $is_active]);
            $message = "✅ Notification created successfully!";
        }
        
        // Refresh data
        $stmt = $pdo->query("SELECT * FROM admin_notifications ORDER BY id DESC LIMIT 1");
        $notification = $stmt->fetch();
    }
}
?>
<!DOCTYPE html>
<html lang="hi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin – Notification Manager</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-light">
    <div class="container mt-5 mb-5">
        <div class="card shadow-sm border-0 rounded-4 p-4">
            <h3 class="mb-4 text-primary fw-bold"><i class="fas fa-bullhorn me-2"></i>Manage Dashboard Popup Notification</h3>
            
            <?php if($message): ?>
                <div class="alert alert-success alert-dismissible fade show">
                    <?= $message ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            
            <?php if($error): ?>
                <div class="alert alert-danger alert-dismissible fade show">
                    <?= $error ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- 🔥 Form को AJAX के लिए ID दिया गया है -->
            <form method="POST" id="notificationForm">
                <div class="mb-3">
                    <label class="form-label fw-bold">Title <span class="text-danger">*</span></label>
                    <input type="text" name="title" class="form-control form-control-lg bg-light" value="<?= htmlspecialchars($notification['title'] ?? '') ?>" required>
                </div>
                
                <div class="mb-3">
                    <label class="form-label fw-bold">Message</label>
                    <textarea name="message" class="form-control bg-light" rows="4"><?= htmlspecialchars($notification['message'] ?? '') ?></textarea>
                </div>
                
                <div class="mb-3">
                    <label class="form-label fw-bold">Image (optional)</label>
                    <input type="file" name="image" id="imageInput" class="form-control bg-light" accept="image/*" onchange="document.getElementById('imgNameDisplay').innerHTML = '<span class=\'text-success fw-bold\'>Selected: ' + this.files[0].name + '</span>';">
                    <small class="text-muted" id="imgNameDisplay">JPG, PNG, WEBP (Max 5MB) - Saved to Cloud Permanently</small>
                    
                    <?php if(!empty($notification['image_url'])): ?>
                        <div class="mt-3 p-3 bg-white border rounded-3 d-inline-block shadow-sm">
                            <img src="<?= htmlspecialchars($notification['image_url']) ?>" style="max-height:120px; border-radius:8px; object-fit:cover;">
                            <div class="small text-muted mt-2"><i class="fas fa-cloud"></i> Current Image (Upload new to replace)</div>
                        </div>
                    <?php endif; ?>
                </div>
                
                <div class="mb-4 form-check form-switch">
                    <input type="checkbox" name="is_active" class="form-check-input" id="activeCheck" <?= (isset($notification['is_active']) && $notification['is_active']) ? 'checked' : '' ?>>
                    <label class="form-check-label fw-bold text-dark" for="activeCheck">Active (Show on user dashboard)</label>
                </div>
                
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary px-4 fw-bold" id="submitBtn"><i class="fas fa-save me-1"></i> Save Notification</button>
                    <a href="admin_dashboard.php" class="btn btn-outline-secondary fw-bold">Back to Dashboard</a>
                </div>
            </form>
        </div>

        <!-- Preview Section -->
        <div class="mt-4">
            <h5 class="fw-bold text-muted"><i class="fas fa-eye me-1"></i> Live Preview:</h5>
            <?php if($notification && $notification['is_active']): ?>
                <div class="alert alert-info border-2 shadow-sm rounded-4 mt-2">
                    <h4 class="fw-bold text-dark"><?= htmlspecialchars($notification['title']) ?></h4>
                    <p class="mb-3"><?= nl2br(htmlspecialchars($notification['message'] ?? '')) ?></p>
                    <?php if(!empty($notification['image_url'])): ?>
                        <img src="<?= htmlspecialchars($notification['image_url']) ?>" style="max-height:250px; width:100%; object-fit:cover; border-radius:12px;">
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="alert alert-secondary mt-2">No active notification.</div>
            <?php endif; ?>
        </div>
    </div>
    
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

    <!-- 🔥 AJAX स्क्रिप्ट जो इमेज को Base64 में बदलकर भेजेगी -->
    <script>
    document.getElementById('notificationForm').addEventListener('submit', async function(e) {
        e.preventDefault();
        const form = this;
        const submitBtn = document.getElementById('submitBtn');
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Uploading...';

        const formData = new FormData(form);
        const imageInput = document.getElementById('imageInput');

        if (imageInput.files.length > 0) {
            // इमेज को Base64 में बदलें
            const imgBase64 = await toBase64(imageInput.files[0]);
            formData.append('image_base64', imgBase64);
        }

        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                body: formData
            });
            window.location.reload(); // पेज रीलोड करें ताकि नई इमेज दिखे
        } catch (error) {
            alert('Upload failed. Please check internet.');
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="fas fa-save me-1"></i> Save Notification';
        }
    });

    function toBase64(file) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.readAsDataURL(file);
            reader.onload = () => resolve(reader.result);
            reader.onerror = error => reject(error);
        });
    }
    </script>
</body>
</html>
