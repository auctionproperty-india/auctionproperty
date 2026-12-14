<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] != 'admin') {
    header("Location: login.php");
    exit;
}

$message = '';
$fields = [
    'prop_vis_contact' => 'Contact Number',
    'prop_vis_borrower' => 'Borrower Name',
    'prop_vis_bank' => 'Bank Name',
    'prop_vis_locality' => 'Locality',
    'prop_vis_baanknet_id' => 'Baanknet Property ID',
    'prop_vis_notice_link' => 'Bank Official Notice Link'
];

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    foreach ($fields as $key => $label) {
        $val = isset($_POST[$key]) ? '1' : '0';
        
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        if ($stmt->fetchColumn() > 0) {
            $update = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = ?");
            $update->execute([$val, $key]);
        } else {
            $insert = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)");
            $insert->execute([$key, $val]);
        }
    }
    $message = "✅ Visibility settings updated successfully!";
}

// Fetch current settings
$settings_data = [];
foreach ($fields as $key => $label) {
    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    $settings_data[$key] = $stmt->fetchColumn() ?: '1'; // Default to show
}

include 'header.php';
?>

<div class="container mt-4 mb-5">
    <div class="card shadow-sm border-0 rounded-4">
        <div class="card-header bg-primary text-white p-3 rounded-top-4">
            <h4 class="mb-0"><i class="fas fa-eye-slash me-2"></i> Property Details Visibility (Hide / Show)</h4>
        </div>
        <div class="card-body p-4">
            <?php if($message): ?>
                <div class="alert alert-success alert-dismissible fade show">
                    <?= $message ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <p class="text-muted mb-4">यहाँ से आप तय कर सकते हैं कि यूजर को प्रॉपर्टी की कौन-सी डिटेल्स दिखेंगी और कौन-सी छुपेंगी। जिस चीज़ के आगे टिक करेंगे वह दिखेगी, और जिसे अन-चेक करेंगे वह यूजर से छुप जाएगी। (यह सेटिंग सभी प्रॉपर्टीज़ पर लागू होगी)</p>

            <form method="POST">
                <div class="row g-4">
                    <?php foreach ($fields as $key => $label): ?>
                        <div class="col-md-6">
                            <div class="p-3 border rounded-3 d-flex justify-content-between align-items-center bg-light">
                                <span class="fw-bold text-dark"><?= $label ?></span>
                                <div class="form-check form-switch fs-4 mb-0">
                                    <input class="form-check-input" type="checkbox" name="<?= $key ?>" id="<?= $key ?>" value="1" <?= ($settings_data[$key] == '1') ? 'checked' : '' ?>>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                
                <div class="mt-5">
                    <button type="submit" class="btn btn-primary px-5 py-2 fw-bold rounded-pill shadow"><i class="fas fa-save me-2"></i> Save Settings</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>
