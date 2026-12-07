<?php
// 🔥 सबसे ऊपर वार्निंग छुपाने का कोड (ताकि भद्दी एरर न दिखे)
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

// 🔥 सर्वर लिमिट चेक (अगर 8MB से बड़ी फाइल आई तो सीधे यहाँ रुक जाएगा)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && isset($_SERVER['CONTENT_LENGTH']) && $_SERVER['CONTENT_LENGTH'] > 0) {
    $max_size = ini_get('post_max_size');
    $upload_error = "❌ <b>File is too large!</b> Your server allows a maximum of <b>{$max_size}</b> at a time. Please compress your PDF or image and try again.";
} 
elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status = trim($_POST['status'] ?? 'active');
    
    $pdf_url_path = $edit_mode ? ($proj['pdf_url'] ?? null) : null;
    $image_url_path = $edit_mode ? ($proj['image_url'] ?? null) : null;

    // Image Upload
    if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $img_ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            if (!in_array($img_ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'])) {
                $upload_error .= "❌ Invalid image format. Only JPG, PNG, WEBP, GIF allowed.<br>";
            } elseif ($_FILES['image']['size'] > 8 * 1024 * 1024) {
                $upload_error .= "❌ Image too large. Max 8MB allowed by server.<br>";
            } else {
                $uploaded = uploadFileToCloud($_FILES['image'], 'dholera_images');
                if ($uploaded) {
                    if ($edit_mode && !empty($proj['image_url'])) deleteCloudFileByUrl($proj['image_url']);
                    $image_url_path = $uploaded;
                } else {
                    $err_detail = $GLOBALS['supabase_last_error'] ?? 'Unknown error';
                    $upload_error .= "❌ Image upload failed. Details: <code style='color:red;'>" . htmlspecialchars($err_detail) . "</code><br>";
                }
            }
        }
    }
    
    // Remove Image
    if (isset($_POST['remove_image']) && $_POST['remove_image'] == '1') {
        if ($edit_mode && !empty($proj['image_url'])) deleteCloudFileByUrl($proj['image_url']);
        $image_url_path = null;
    }

    // PDF Upload
    if (isset($_FILES['pdf']) && $_FILES['pdf']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['pdf']['error'] === UPLOAD_ERR_OK) {
            $pdf_ext = strtolower(pathinfo($_FILES['pdf']['name'], PATHINFO_EXTENSION));
            if ($pdf_ext !== 'pdf') {
                $upload_error .= "❌ Invalid document format. Only PDF allowed.<br>";
            } elseif ($_FILES['pdf']['size'] > 8 * 1024 * 1024) {
                $upload_error .= "❌ PDF too large. Max 8MB allowed by server. Please compress it.<br>";
            } else {
                $uploaded = uploadFileToCloud($_FILES['pdf'], 'dholera_pdfs');
                if ($uploaded) {
                    if ($edit_mode && !empty($proj['pdf_url'])) deleteCloudFileByUrl($proj['pdf_url']);
                    $pdf_url_path = $uploaded;
                } else {
                    $err_detail = $GLOBALS['supabase_last_error'] ?? 'Unknown error';
                    $upload_error .= "❌ PDF upload failed. Details: <code style='color:red;'>" . htmlspecialchars($err_detail) . "</code><br>";
                }
            }
        }
    }

    // Remove PDF
    if (isset($_POST['remove_pdf']) && $_POST['remove_pdf'] == '1') {
        if ($edit_mode && !empty($proj['pdf_url'])) deleteCloudFileByUrl($proj['pdf_url']);
        $pdf_url_path = null;
    }

    $action = $_POST['action'];

    if (empty($upload_error)) {
        if ($action === 'add') {
            $stmt = $pdo->prepare("INSERT INTO dholera_projects (title, description, pdf_url, image_url, status) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$title, $description, $pdf_url_path, $image_url_path, $status]);
            header("Location: dholera_properties.php?msg=added");
            exit;
        } elseif ($action === 'edit' && isset($_POST['id'])) {
            $id = (int)$_POST['id'];
            $stmt = $pdo->prepare("UPDATE dholera_projects SET title=?, description=?, pdf_url=?, image_url=?, status=? WHERE id=?");
            $stmt->execute([$title, $description, $pdf_url_path, $image_url_path, $status, $id]);
            header("Location: dholera_properties.php?msg=updated");
            exit;
        }
    }
}

// बाकी का कोड (Edit mode setup, fetch projects)
$edit_mode = false;
$proj = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $edit_id = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT * FROM dholera_projects WHERE id = ?");
    $stmt->execute([$edit_id]);
    $proj = $stmt->fetch();
    if ($proj) $edit_mode = true;
}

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

$projects = $pdo->query("SELECT * FROM dholera_projects ORDER BY id DESC")->fetchAll();

include 'header.php';
?>

<style>
    .page-header-compact { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; flex-wrap: wrap; gap: 10px; }
    .page-header-compact h1 { font-size: 1.3rem; font-weight: 800; margin: 0; color: #0f172a; }
    .page-header-compact .count-badge { background: #2563eb; color: #fff; font-size: 0.72rem; padding: 3px 10px; border-radius: 20px; font-weight: 700; margin-left: 6px; }
    .compact-table-wrapper { background: #fff; border-radius: 14px; overflow-x: auto; box-shadow: 0 4px 20px rgba(0,0,0,0.05); border: 1px solid #e2e8f0; }
    .compact-table { width: 100%; min-width: 800px; margin: 0; font-size: 0.85rem; border-collapse: separate; border-spacing: 0; }
    .compact-table thead th { background: #1e293b; color: #fff; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; padding: 12px 10px; text-align: left; }
    .compact-table tbody td { padding: 10px; vertical-align: middle; border-bottom: 1px solid #f1f5f9; color: #1e293b; }
    .custom-upload-box { border: 2px dashed #cbd5e1; border-radius: 12px; padding: 18px; text-align: center; background: #f8fafc; cursor: pointer; transition: 0.2s; }
    .custom-upload-box:hover { border-color: #2563eb; background: #eff6ff; }
    .custom-upload-box input[type="file"] { display: none; }
</style>

<div class="container-fluid mt-3">
    <div class="page-header-compact">
        <h1>
            🏙️ Dholera Smart City Projects 
            <span class="count-badge"><?= count($projects) ?></span>
        </h1>
        <a href="?add=1" class="btn btn-primary btn-sm rounded-pill px-3 <?= isset($_GET['add']) ? 'disabled' : '' ?>">
            <i class="fas fa-plus-circle me-1"></i> Add New Project
        </a>
    </div>

    <?php if ($msg): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3" style="font-size:0.85rem;">
            <?php 
                if($msg === 'added') echo "✅ Project added successfully!";
                if($msg === 'updated') echo "✅ Project updated successfully!";
                if($msg === 'deleted') echo "✅ Project deleted successfully!";
            ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($upload_error): ?>
        <div class="alert alert-danger py-3 px-3 shadow-sm" style="font-size:0.9rem; border-radius:12px;">
            <h6 class="fw-bold mb-1"><i class="fas fa-exclamation-triangle"></i> Upload Error!</h6>
            <?= $upload_error ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['add']) || $edit_mode): ?>
    <div class="card shadow-lg rounded-4 mb-4 border-0">
        <div class="card-header bg-primary text-white p-3 rounded-top-4">
            <h5 class="mb-0"><i class="fas fa-<?= $edit_mode ? 'edit' : 'plus' ?> me-2"></i> <?= $edit_mode ? 'Edit Dholera Project' : 'Add New Dholera Project' ?></h5>
        </div>
        <div class="card-body p-4">
            <form method="POST" enctype="multipart/form-data" id="projectForm">
                <input type="hidden" name="action" value="<?= $edit_mode ? 'edit' : 'add' ?>">
                <?php if ($edit_mode): ?>
                    <input type="hidden" name="id" value="<?= $proj['id'] ?>">
                <?php endif; ?>

                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label fw-bold">Project Title *</label>
                        <input type="text" name="title" class="form-control" required value="<?= htmlspecialchars($_POST['title'] ?? ($edit_mode ? $proj['title'] : '')) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Status</label>
                        <select name="status" class="form-control">
                            <option value="active" <?= (($_POST['status'] ?? ($edit_mode ? $proj['status'] : '')) == 'active') ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= (($_POST['status'] ?? ($edit_mode ? $proj['status'] : '')) == 'inactive') ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>

                    <div class="col-12">
                        <label class="form-label fw-bold">Description</label>
                        <textarea name="description" class="form-control" rows="4"><?= htmlspecialchars($_POST['description'] ?? ($edit_mode ? $proj['description'] : '')) ?></textarea>
                    </div>

                    <!-- Image Upload -->
                    <div class="col-md-6">
                        <label class="form-label fw-bold text-primary"><i class="fas fa-image me-1"></i> Cover Image</label>
                        <div class="custom-upload-box" onclick="document.getElementById('imgInput').click();">
                            <i class="fas fa-cloud-upload-alt fa-2x text-muted mb-2"></i>
                            <div class="fw-bold text-dark">Click to upload Image</div>
                            <div class="small text-muted mt-1" id="imgNameDisplay">Max 8MB (JPG, PNG)</div>
                            <input type="file" name="image" id="imgInput" accept="image/*" onchange="checkImgSize(this)">
                        </div>
                        <?php if ($edit_mode && !empty($proj['image_url'])): ?>
                            <div class="mt-2 d-flex align-items-center gap-2 p-2 rounded border" style="background:#f0fdf4;">
                                <img src="<?= htmlspecialchars($proj['image_url']) ?>" style="width:50px; height:50px; object-fit:cover; border-radius:6px;">
                                <div class="form-check">
                                    <input type="checkbox" name="remove_image" value="1" class="form-check-input" id="rm_img">
                                    <label class="form-check-label text-danger fw-bold small" for="rm_img">Remove Current Image</label>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- PDF Upload -->
                    <div class="col-md-6">
                        <label class="form-label fw-bold text-danger"><i class="fas fa-file-pdf me-1"></i> Project PDF / Brochure</label>
                        <div class="custom-upload-box" onclick="document.getElementById('pdfInput').click();">
                            <i class="fas fa-file-upload fa-2x text-muted mb-2"></i>
                            <div class="fw-bold text-dark">Click to upload PDF</div>
                            <div class="small text-muted mt-1" id="pdfNameDisplay">Max 8MB (PDF only)</div>
                            <input type="file" name="pdf" id="pdfInput" accept=".pdf" onchange="checkPdfSize(this)">
                        </div>
                        <?php if ($edit_mode && !empty($proj['pdf_url'])): ?>
                            <div class="mt-2 d-flex align-items-center gap-2 p-2 rounded border" style="background:#fef2f2;">
                                <i class="fas fa-file-pdf text-danger fs-4"></i>
                                <div class="flex-grow-1">
                                    <a href="<?= htmlspecialchars($proj['pdf_url']) ?>" target="_blank" class="text-decoration-none fw-bold small">View Current PDF</a>
                                </div>
                                <div class="form-check">
                                    <input type="checkbox" name="remove_pdf" value="1" class="form-check-input" id="rm_pdf">
                                    <label class="form-check-label text-danger fw-bold small" for="rm_pdf">Remove</label>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="col-12 mt-4">
                        <button type="submit" class="btn btn-primary btn-lg w-100 rounded-pill shadow" id="submitBtn">
                            <i class="fas fa-save me-2"></i> <?= $edit_mode ? 'Update Project' : 'Save Project' ?>
                        </button>
                        <a href="dholera_properties.php" class="btn btn-outline-secondary w-100 mt-2 rounded-pill">Cancel</a>
                    </div>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- LIST TABLE -->
    <div class="compact-table-wrapper mt-3">
        <table class="compact-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Image</th>
                    <th>Project Title</th>
                    <th>PDF</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if(count($projects) > 0): ?>
                    <?php foreach ($projects as $row): ?>
                    <tr>
                        <td class="fw-bold text-primary">#<?= $row['id'] ?></td>
                        <td>
                            <?php if($row['image_url']): ?>
                                <img src="<?= htmlspecialchars($row['image_url']) ?>" style="width:60px; height:40px; object-fit:cover; border-radius:6px;">
                            <?php else: ?>
                                <span class="badge bg-secondary">No Img</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="fw-bold text-dark"><?= htmlspecialchars($row['title']) ?></div>
                            <div class="text-muted small text-truncate" style="max-width: 300px;"><?= htmlspecialchars($row['description']) ?></div>
                        </td>
                        <td>
                            <?php if($row['pdf_url']): ?>
                                <a href="<?= htmlspecialchars($row['pdf_url']) ?>" target="_blank" class="btn btn-sm btn-outline-danger">
                                    <i class="fas fa-file-pdf"></i> View PDF
                                </a>
                            <?php else: ?>
                                <span class="text-muted small">No PDF</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge bg-<?= $row['status'] == 'active' ? 'success' : 'secondary' ?>">
                                <?= ucfirst($row['status']) ?>
                            </span>
                        </td>
                        <td>
                            <a href="?edit=<?= $row['id'] ?>" class="btn btn-sm btn-primary"><i class="fas fa-edit"></i></a>
                            <a href="?delete=<?= $row['id'] ?>" class="btn btn-sm btn-danger" onclick="return confirm('क्या आप इस प्रोजेक्ट को डिलीट करना चाहते हैं?\n\nPDF और इमेज क्लाउड से भी हट जाएंगे!')"><i class="fas fa-trash"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center py-4 text-muted">कोई प्रोजेक्ट नहीं मिला। ऊपर 'Add New Project' पर क्लिक करें।</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 🔥 JavaScript फाइल साइज़ चेक -->
<script>
const MAX_SIZE = 8 * 1024 * 1024; // 8MB

function checkImgSize(input) {
    const display = document.getElementById('imgNameDisplay');
    if (input.files && input.files[0]) {
        if (input.files[0].size > MAX_SIZE) {
            alert("❌ Error: Image is too large! Max limit is 8MB. Please compress it.");
            input.value = ''; 
            display.innerHTML = 'Max 8MB (JPG, PNG)';
        } else {
            display.innerHTML = "<span class='text-success fw-bold'>Selected: " + input.files[0].name + "</span>";
        }
    }
}

function checkPdfSize(input) {
    const display = document.getElementById('pdfNameDisplay');
    if (input.files && input.files[0]) {
        if (input.files[0].size > MAX_SIZE) {
            alert("❌ Error: PDF is too large! Max limit is 8MB. Please compress it using iLovePDF or Smallpdf.");
            input.value = '';
            display.innerHTML = 'Max 8MB (PDF only)';
        } else {
            display.innerHTML = "<span class='text-success fw-bold'>Selected: " + input.files[0].name + "</span>";
        }
    }
}
</script>

<?php include 'footer.php'; ?>
