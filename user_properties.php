<?php
// ============================================================
// 🏠 My Properties – User Panel (Unlimited + Auto Messages)
// ============================================================

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

if(!isset($_SESSION['user_id']) || $_SESSION['role'] == 'admin') { 
    header("Location: login.php"); 
    exit; 
}

$user_id = $_SESSION['user_id'];

// 🔥 Fetch Global Visibility Settings
$vis_settings = [];
$vis_stmt = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'prop_vis_%'");
while ($row = $vis_stmt->fetch()) {
    $vis_settings[$row['setting_key']] = $row['setting_value'];
}
// Helper function for visibility
function isVisible($key, $settings) {
    return (isset($settings[$key]) && $settings[$key] == '1');
}

include 'header.php';

// ---- Show messages ----
if (isset($_GET['msg'])) {
    if ($_GET['msg'] == 'auto_approved') {
        echo "<div class='alert alert-success alert-dismissible fade show'><i class='fas fa-check-circle'></i> ✅ Your property has been auto-approved and is now visible to all.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    } elseif ($_GET['msg'] == 'auto_rejected') {
        echo "<div class='alert alert-danger alert-dismissible fade show'><i class='fas fa-times-circle'></i> ❌ Your property was rejected because the description contains a mobile number. Please remove it and try again.<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    } elseif ($_GET['msg'] == 'added') {
        echo "<div class='alert alert-success alert-dismissible fade show'><i class='fas fa-check-circle'></i> ✅ Property added successfully!<button type='button' class='btn-close' data-bs-dismiss='alert'></button></div>";
    }
}

// Fetch user's properties
$stmt = $pdo->prepare("SELECT * FROM user_properties WHERE user_id = ? ORDER BY created_at DESC");
$stmt->execute([$user_id]);
$props = $stmt->fetchAll();
$total_props = count($props);
?>

<style>
    .property-card {
        border-radius: 16px;
        overflow: hidden;
        box-shadow: 0 4px 15px rgba(0,0,0,0.05);
        transition: 0.3s;
        background: white;
    }
    .property-card:hover { transform: translateY(-5px); box-shadow: 0 10px 30px rgba(0,0,0,0.1); }
    .property-card img { height: 180px; width: 100%; object-fit: cover; }
    .badge-pending { background: #f59e0b; }
    .badge-approved { background: #10b981; }
    .badge-rejected { background: #ef4444; }
</style>

<div class="container-fluid mt-3">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4 class="fw-bold"><i class="fas fa-building me-2 text-primary"></i>My Properties</h4>
        <div>
            <span class="badge bg-secondary me-2 fs-6 rounded-pill px-3 py-2">Total: <?= $total_props ?></span>
            <a href="add_user_property.php" class="btn btn-primary btn-sm rounded-pill px-3"><i class="fas fa-plus me-1"></i> Add Property</a>
        </div>
    </div>

    <?php if($total_props > 0): ?>
        <div class="row">
            <?php foreach($props as $p): 
                $status_class = $p['status'] == 'approved' ? 'approved' : ($p['status'] == 'pending' ? 'pending' : 'rejected');
            ?>
                <div class="col-md-4 mb-4">
                    <div class="property-card h-100">
                        <?php if($p['image_url']): ?>
                            <img src="<?= htmlspecialchars($p['image_url']) ?>" alt="<?= htmlspecialchars($p['title']) ?>" 
                                 onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                            <div style="display:none; height:180px; background:#f1f5f9; align-items:center; justify-content:center; color:#94a3b8;">
                                <i class="fas fa-image fa-3x"></i>
                            </div>
                        <?php else: ?>
                            <div style="height:180px; background:#f1f5f9; display:flex; align-items:center; justify-content:center; color:#94a3b8;">
                                <i class="fas fa-image fa-3x"></i>
                            </div>
                        <?php endif; ?>
                        <div class="p-3 d-flex flex-column h-100">
                            <h5 class="fw-bold text-dark"><?= htmlspecialchars($p['title']) ?></h5>
                            
                            <p class="text-muted small mb-2">
                                <?php if(isVisible('prop_vis_locality', $vis_settings)): ?>
                                    <?= htmlspecialchars($p['city']) ?>, <?= htmlspecialchars($p['state']) ?>
                                <?php else: ?>
                                    <?= htmlspecialchars($p['state']) ?>
                                <?php endif; ?>
                                
                                <?php if(!empty($p['sqft'])): ?> | Area: <?= $p['sqft'] ?> Sq Ft <?php endif; ?>
                                <?php if(!empty($p['construction_sqft'])): ?> | Built-up: <?= $p['construction_sqft'] ?> Sq Ft <?php endif; ?>
                            </p>
                            
                            <div class="d-flex justify-content-between align-items-center mt-auto">
                                <span class="fw-bold text-success fs-5">₹ <?= indianCurrencyFormat($p['price']) ?></span>
                                <span class="badge badge-<?= $status_class ?> rounded-pill px-3 py-2"><?= ucfirst($p['status']) ?></span>
                            </div>
                            
                            <?php if($p['status'] == 'rejected' && $p['admin_remarks']): ?>
                                <div class="text-danger small mt-2 p-2 bg-danger bg-opacity-10 rounded border border-danger"><b>Reason:</b> <?= htmlspecialchars($p['admin_remarks']) ?></div>
                            <?php endif; ?>
                            
                            <div class="mt-3 d-flex gap-2">
                                <a href="edit_user_property.php?id=<?= $p['id'] ?>" class="btn btn-sm btn-outline-primary rounded-pill flex-grow-1">Edit</a>
                                <a href="delete_user_property.php?id=<?= $p['id'] ?>" class="btn btn-sm btn-outline-danger rounded-pill flex-grow-1" onclick="return confirm('Delete this property?')">Delete</a>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="alert alert-info text-center py-5 shadow-sm" style="border-radius: 20px;">
            <i class="fas fa-home fa-3x mb-3 text-primary opacity-50"></i>
            <h5 class="fw-bold">You haven't added any properties yet.</h5>
            <p class="text-muted">Click the button below to list your first property.</p>
            <a href="add_user_property.php" class="btn btn-primary rounded-pill px-4 mt-2">Add Your First Property</a>
        </div>
    <?php endif; ?>
</div>

<?php include 'footer.php'; ?>
