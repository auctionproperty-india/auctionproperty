<?php
ini_set('display_errors', 0);
error_reporting(0);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

// सिक्योरिटी चेक
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] != 'admin' && $_SESSION['role'] != 'sub_admin')) {
    header("Location: login.php");
    exit;
}

$is_admin = ($_SESSION['role'] == 'admin' || $_SESSION['role'] == 'sub_admin');
$upload_error = '';
$msg = $_GET['msg'] ?? '';

// 🔥 सर्वर लिमिट चेक 
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && isset($_SERVER['CONTENT_LENGTH']) && $_SERVER['CONTENT_LENGTH'] > 0) {
    $max_size = ini_get('post_max_size');
    $upload_error = "❌ <b>File is too large!</b> Your server allows a maximum of <b>{$max_size}</b> at a time. Please compress your PDF or image and try again.";
} 
elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status = trim($_POST['status'] ?? 'active');
    
    $edit_mode = (isset($_POST['action']) && $_POST['action'] === 'edit');
    $id = $edit_mode ? (int)$_POST['id'] : 0;
    
    // डिफ़ॉल्ट रूप से पुरानी फाइल्स को सेव रखें 
    $pdf_url_path = null;
    $image_url_path = null;

    if ($edit_mode) {
        $stmt = $pdo->prepare("SELECT pdf_url, image_url FROM dholera_projects WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if ($existing) {
            $pdf_url_path = $existing['pdf_url'];
            $image_url_path = $existing['image_url'];
        }
    }

    // ============================================================
    // Image Upload
    // ============================================================
    if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $img_ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            if (!in_array($img_ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'])) {
                $upload_error .= "❌ Invalid image format. Only JPG, PNG, WEBP, GIF allowed.<br>";
            } elseif ($_FILES['image']['size'] > 8 * 1024 * 1024) {
                $upload_error .= "❌ Image too large. Max 8MB allowed.<br>";
            } else {
                $uploaded = uploadFileToCloud($_FILES['image'], 'dholera_images');
                if ($uploaded) {
                    if ($edit_mode && !empty($image_url_path)) deleteCloudFileByUrl($image_url_path);
                    $image_url_path = $uploaded;
                } else {
                    $err_detail = $GLOBALS['supabase_last_error'] ?? 'Unknown error';
                    $upload_error .= "❌ Image upload failed. Details: <code>" . htmlspecialchars($err_detail) . "</code><br>";
                }
            }
        }
    }
    
    // Remove Image explicitly
    if (isset($_POST['remove_image']) && $_POST['remove_image'] == '1') {
        if ($edit_mode && !empty($image_url_path)) deleteCloudFileByUrl($image_url_path);
        $image_url_path = null;
    }

    // ============================================================
    // PDF Upload
    // ============================================================
    if (isset($_FILES['pdf']) && $_FILES['pdf']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['pdf']['error'] === UPLOAD_ERR_OK) {
            $pdf_ext = strtolower(pathinfo($_FILES['pdf']['name'], PATHINFO_EXTENSION));
            if ($pdf_ext !== 'pdf') {
                $upload_error .= "❌ Invalid document format. Only PDF allowed.<br>";
            } elseif ($_FILES['pdf']['size'] > 8 * 1024 * 1024) {
                $upload_error .= "❌ PDF too large. Max 8MB allowed.<br>";
            } else {
                $uploaded = uploadFileToCloud($_FILES['pdf'], 'dholera_pdfs');
                if ($uploaded) {
                    if ($edit_mode && !empty($pdf_url_path)) deleteCloudFileByUrl($pdf_url_path);
                    $pdf_url_path = $uploaded;
                } else {
                    $err_detail = $GLOBALS['supabase_last_error'] ?? 'Unknown error';
                    $upload_error .= "❌ PDF upload failed. Details: <code>" . htmlspecialchars($err_detail) . "</code><br>";
                }
            }
        } else {
            $upload_error .= "❌ PDF upload error (Code: " . $_FILES['pdf']['error'] . "). File might be too large for server.<br>";
        }
    }

    // Remove PDF explicitly
    if (isset($_POST['remove_pdf']) && $_POST['remove_pdf'] == '1') {
        if ($edit_mode && !empty($pdf_url_path)) deleteCloudFileByUrl($pdf_url_path);
        $pdf_url_path = null;
    }

    // 🔥 अगर कोई अपलोड एरर नहीं है, तभी डेटाबेस में सेव करें
    if (empty($upload_error)) {
        if ($_POST['action'] === 'add') {
            $stmt = $pdo->prepare("INSERT INTO dholera_projects (title, description, pdf_url, image_url, status) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$title, $description, $pdf_url_path, $image_url_path, $status]);
            header("Location: dholera_properties.php?msg=added");
            exit;
        } elseif ($_POST['action'] === 'edit' && $id > 0) {
            $stmt = $pdo->prepare("UPDATE dholera_projects SET title=?, description=?, pdf_url=?, image_url=?, status=? WHERE id=?");
            $stmt->execute([$title, $description, $pdf_url_path, $image_url_path, $status, $id]);
            header("Location: dholera_properties.php?msg=updated");
            exit;
        }
    }
}

// ============================================================
// DELETE & FETCH
// ============================================================
if (isset($_GET['delete']) && is_numeric($_GET['delete']) && $is_admin) {
    $delete_id = (int)$_GET['delete'];
    $stmt = $pdo->prepare("SELECT pdf_url, image_url FROM dholera_projects WHERE id = ?");
    $stmt->execute([$delete_id]);
    $row_to_del = $stmt->fetch();
    if ($row_to_del) {
        if (!empty($row_to_del['pdf_url'])) deleteCloudFileByUrl($row_to_del['pdf_url']);
        if (!empty($row_to_del['image_url'])) deleteCloudFileByUrl($row_to_del['image_url']);
    }
    $pdo->prepare("DELETE FROM dholera_projects WHERE id = ?")->execute([$delete_id]);
    header("Location: dholera_properties.php?msg=deleted");
    exit;
}

$edit_mode = false;
$proj = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $edit_id = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT * FROM dholera_projects WHERE id = ?");
    $stmt->execute([$edit_id]);
    $proj = $stmt->fetch();
    if ($proj) $edit_mode = true;
}

$projects = $pdo->query("SELECT * FROM dholera_projects ORDER BY id DESC")->fetchAll();

include 'header.php';
?>

<style>
    .page-header-compact { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 10px; }
    .page-header-compact h1 { font-size: 1.4rem; font-weight: 800; margin: 0; color: #0f172a; }
    .page-header-compact .count-badge { background: linear-gradient(135deg, #1e3a8a, #3b82f6); color: #fff; font-size: 0.8rem; padding: 4px 12px; border-radius: 20px; font-weight: 700; margin-left: 10px; }
    
    .premium-card { background: #ffffff; border-radius: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.05); border: 1px solid #e2e8f0; overflow: hidden; }
    .premium-card .card-header { background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%); padding: 20px 25px; color: #fff; border: none; }
    .premium-card .card-header h5 { margin: 0; font-weight: 700; font-size: 1.1rem; }
    
    .custom-upload-box { border: 2px dashed #cbd5e1; border-radius: 16px; padding: 25px 15px; text-align: center; background: #f8fafc; cursor: pointer; transition: 0.3s; }
    .custom-upload-box:hover { border-color: #3b82f6; background: #eff6ff; }
    .custom-upload-box input[type="file"] { display: none; }
    
    .compact-table-wrapper { background: #fff; border-radius: 16px; overflow-x: auto; box-shadow: 0 10px 30px rgba(0,0,0,0.05); border: 1px solid #e2e8f0; margin-top: 30px; }
    .compact-table { width: 100%; min-width: 800px; margin: 0; font-size: 0.85rem; border-collapse: separate; border-spacing: 0; }
    .compact-table thead th { background: #1e293b; color: #fff; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; padding: 15px 12px; text-align: left; border: none; }
    .compact-table tbody td { padding: 15px 12px; vertical-align: middle; border-bottom: 1px solid #f1f5f9; color: #1e293b; }
    
    .btn-action { width: 32px; height: 32px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; font-size: 0.9rem; transition: 0.2s; border: none; }
    .btn-action:hover { transform: translateY(-2px); }
</style>

<div class="container-fluid mt-3">
    <div class="page-header-compact">
        <h1>
            🏙️ Dholera Smart City Projects 
            <span class="count-badge"><?= count($projects) ?></span>
        </h1>
        <a href="?add=1" class="btn btn-primary rounded-pill px-4 py-2 shadow-sm fw-bold <?= isset($_GET['add']) ? 'disabled' : '' ?>" style="background: linear-gradient(135deg, #1e3a8a, #3b82f6); border:none;">
            <i class="fas fa-plus-circle me-1"></i> Add New Project
        </a>
    </div>

    <?php if ($msg): ?>
        <div class="alert alert-success alert-dismissible fade show py-3 px-4 shadow-sm" style="border-radius: 12px; font-weight: 600;">
            <?php 
                if($msg === 'added') echo "✅ Project added successfully!";
                if($msg === 'updated') echo "✅ Project updated successfully!";
                if($msg === 'deleted') echo "✅ Project deleted successfully!";
            ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($upload_error): ?>
        <div class="alert alert-danger py-3 px-4 shadow-sm" style="border-radius: 12px; font-size:0.9rem;">
            <h6 class="fw-bold mb-1"><i class="fas fa-exclamation-triangle"></i> Upload Error!</h6>
            <?= $upload_error ?>
        </div>
    <?php endif; ?>

    <!-- ADD / EDIT FORM -->
    <?php if (isset($_GET['add']) || $edit_mode): ?>
    <div class="premium-card mb-5">
        <div class="card-header">
            <h5><i class="fas fa-<?= $edit_mode ? 'edit' : 'plus' ?> me-2"></i> <?= $edit_mode ? 'Edit Dholera Project' : 'Add New Dholera Project' ?></h5>
        </div>
        <div class="card-body p-4 p-md-5">
            <form method="POST" enctype="multipart/form-data" id="projectForm">
                <input type="hidden" name="action" value="<?= $edit_mode ? 'edit' : 'add' ?>">
                <?php if ($edit_mode): ?>
                    <input type="hidden" name="id" value="<?= $proj['id'] ?>">
                <?php endif; ?>

                <div class="row g-4">
                    <div class="col-md-8">
                        <label class="form-label fw-bold text-dark">Project Title <span class="text-danger">*</span></label>
                        <input type="text" name="title" class="form-control form-control-lg bg-light" required value="<?= htmlspecialchars($_POST['title'] ?? ($edit_mode ? $proj['title'] : '')) ?>" style="border-radius: 12px; font-size: 1rem;">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold text-dark">Status</label>
                        <select name="status" class="form-select form-select-lg bg-light" style="border-radius: 12px; font-size: 1rem;">
                            <option value="active" <?= (($_POST['status'] ?? ($edit_mode ? $proj['status'] : '')) == 'active') ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= (($_POST['status'] ?? ($edit_mode ? $proj['status'] : '')) == 'inactive') ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>

                    <div class="col-12">
                        <label class="form-label fw-bold text-dark">Detailed Description</label>
                        <textarea name="description" class="form-control bg-light" rows="5" style="border-radius: 12px; font-size: 0.95rem; line-height: 1.6;"><?= htmlspecialchars($_POST['description'] ?? ($edit_mode ? $proj['description'] : '')) ?></textarea>
                    </div>

                    <!-- Image Upload -->
                    <div class="col-md-6">
                        <label class="form-label fw-bold text-primary"><i class="fas fa-image me-1"></i> Cover Image (Thumbnail)</label>
                        <div class="custom-upload-box" onclick="document.getElementById('imgInput').click();">
                            <i class="fas fa-cloud-upload-alt fa-3x text-primary mb-3"></i>
                            <div class="fw-bold text-dark fs-6">Click to upload Image</div>
                            <div class="small text-muted mt-1" id="imgNameDisplay">Recommended: 800x600px, Max 8MB</div>
                            <input type="file" name="image" id="imgInput" accept="image/*" onchange="checkImgSize(this)">
                        </div>
                        <?php if ($edit_mode && !empty($proj['image_url'])): ?>
                            <div class="mt-3 d-flex align-items-center gap-3 p-3 rounded-3" style="background:#f0fdf4; border: 1px solid #bbf7d0;">
                                <img src="<?= htmlspecialchars($proj['image_url']) ?>" style="width:60px; height:60px; object-fit:cover; border-radius:8px; box-shadow: 0 2px 5px rgba(0,0,0,0.1);">
                                <div class="form-check">
                                    <input type="checkbox" name="remove_image" value="1" class="form-check-input" id="rm_img">
                                    <label class="form-check-label text-danger fw-bold small" for="rm_img">Remove Current Image</label>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- PDF Upload -->
                    <div class="col-md-6">
                        <label class="form-label fw-bold text-danger"><i class="fas fa-file-pdf me-1"></i> Project Brochure (PDF)</label>
                        <div class="custom-upload-box" onclick="document.getElementById('pdfInput').click();">
                            <i class="fas fa-file-pdf fa-3x text-danger mb-3"></i>
                            <div class="fw-bold text-dark fs-6">Click to upload PDF</div>
                            <div class="small text-muted mt-1" id="pdfNameDisplay">Max 8MB (PDF only)</div>
                            <input type="file" name="pdf" id="pdfInput" accept=".pdf" onchange="checkPdfSize(this)">
                        </div>
                        <?php if ($edit_mode && !empty($proj['pdf_url'])): ?>
                            <div class="mt-3 d-flex align-items-center gap-3 p-3 rounded-3" style="background:#fef2f2; border: 1px solid #fecaca;">
                                <i class="fas fa-file-pdf text-danger fs-2"></i>
                                <div class="flex-grow-1">
                                    <a href="<?= htmlspecialchars($proj['pdf_url']) ?>" target="_blank" class="text-decoration-none fw-bold text-dark">View Current PDF</a>
                                </div>
                                <div class="form-check">
                                    <input type="checkbox" name="remove_pdf" value="1" class="form-check-input" id="rm_pdf">
                                    <label class="form-check-label text-danger fw-bold small" for="rm_pdf">Remove</label>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="col-12 mt-5">
                        <button type="submit" class="btn btn-primary btn-lg w-100 rounded-pill shadow-sm fw-bold" id="submitBtn" style="background: linear-gradient(135deg, #1e3a8a, #3b82f6); border:none; padding: 15px;">
                            <i class="fas fa-save me-2"></i> <?= $edit_mode ? 'Update Project Details' : 'Publish Project' ?>
                        </button>
                        <a href="dholera_properties.php" class="btn btn-light border w-100 mt-3 rounded-pill py-2 fw-bold text-muted">Cancel</a>
                    </div>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- LIST TABLE -->
    <div class="compact-table-wrapper">
        <table class="compact-table">
            <thead>
                <tr>
                    <th width="5%">ID</th>
                    <th width="10%">Image</th>
                    <th width="40%">Project Details</th>
                    <th width="10%">Brochure</th>
                    <th width="10%">Status</th>
                    <th width="15%" class="text-center">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if(count($projects) > 0): ?>
                    <?php foreach ($projects as $row): ?>
                    <tr>
                        <td class="fw-bold text-primary">#<?= $row['id'] ?></td>
                        <td>
                            <?php if($row['image_url']): ?>
                                <img src="<?= htmlspecialchars($row['image_url']) ?>" style="width:70px; height:50px; object-fit:cover; border-radius:8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1);">
                            <?php else: ?>
                                <span class="badge bg-secondary py-2 px-3 rounded-pill">No Image</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="fw-bold text-dark fs-6 mb-1"><?= htmlspecialchars($row['title']) ?></div>
                            <div class="text-muted small text-truncate" style="max-width: 400px;"><?= htmlspecialchars($row['description']) ?></div>
                        </td>
                        <td>
                            <?php if($row['pdf_url']): ?>
                                <a href="<?= htmlspecialchars($row['pdf_url']) ?>" target="_blank" class="btn btn-sm btn-outline-danger rounded-pill fw-bold px-3">
                                    <i class="fas fa-file-pdf me-1"></i> View
                                </a>
                            <?php else: ?>
                                <span class="text-muted small fw-bold">No PDF</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge <?= $row['status'] == 'active' ? 'bg-success' : 'bg-secondary' ?> rounded-pill px-3 py-2">
                                <?= ucfirst($row['status']) ?>
                            </span>
                        </td>
                        <td class="text-center">
                            <a href="?edit=<?= $row['id'] ?>" class="btn btn-action btn-primary me-1" title="Edit"><i class="fas fa-edit"></i></a>
                            <a href="?delete=<?= $row['id'] ?>" class="btn btn-action btn-danger" onclick="return confirm('Are you sure you want to delete this project?')" title="Delete"><i class="fas fa-trash"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center py-5 text-muted">
                            <i class="fas fa-folder-open fa-3x mb-3 opacity-50"></i>
                            <h5 class="fw-bold">No projects found</h5>
                            <p>Click 'Add New Project' to create your first Dholera project.</p>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const MAX_SIZE = 8 * 1024 * 1024; // 8MB

function checkImgSize(input) {
    const display = document.getElementById('imgNameDisplay');
    if (input.files && input.files[0]) {
        if (input.files[0].size > MAX_SIZE) {
            alert("❌ Error: Image is too large! Max limit is 8MB. Please compress it.");
            input.value = ''; 
            display.innerHTML = 'Recommended: 800x600px, Max 8MB';
        } else {
            display.innerHTML = "<span class='text-success fw-bold'><i class='fas fa-check-circle'></i> " + input.files[0].name + "</span>";
        }
    }
}

function checkPdfSize(input) {
    const display = document.getElementById('pdfNameDisplay');
    if (input.files && input.files[0]) {
        if (input.files[0].size > MAX_SIZE) {
            alert("❌ Error: PDF is too large! Max limit is 8MB. Please compress it using iLovePDF.");
            input.value = '';
            display.innerHTML = 'Max 8MB (PDF only)';
        } else {
            display.innerHTML = "<span class='text-success fw-bold'><i class='fas fa-check-circle'></i> " + input.files[0].name + "</span>";
        }
    }
}
</script>

<?php include 'footer.php'; ?>
