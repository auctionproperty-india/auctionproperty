<?php
// ============================================================
// functions.php – Complete with Pending MLM Logic & Security
// ============================================================

// ---- Currency ----
function indianCurrencyFormat($number) {
    if ($number === null || $number === '') return '0';
    $number = (float) $number;
    $num = (string) floor($number);
    $len = strlen($num);
    if ($len <= 3) return $num;
    $last = substr($num, -3);
    $rest = substr($num, 0, $len - 3);
    $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
    return $rest . ',' . $last;
}

// ---- Subscription ----
function hasActiveSubscription($pdo, $user_id, $property_id = null) {
    if($property_id) {
        $stmt = $pdo->prepare("SELECT * FROM subscriptions WHERE user_id = ? AND property_id = ? AND status = 'active' AND end_date >= CURRENT_DATE");
        $stmt->execute([$user_id, $property_id]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM subscriptions WHERE user_id = ? AND status = 'active' AND end_date >= CURRENT_DATE");
        $stmt->execute([$user_id]);
    }
    return $stmt->rowCount() > 0;
}

function userHasActiveSubscription($pdo, $user_id) {
    if(!$user_id) return false;
    $stmt = $pdo->prepare("
        SELECT id FROM subscriptions 
        WHERE user_id = ? 
        AND status = 'active' 
        AND (end_date IS NULL OR end_date >= CURRENT_DATE)
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    return $stmt->rowCount() > 0;
}

// ---- Permission Helpers ----
function getUserPermissions($user_id, $pdo) {
    try {
        $stmt = $pdo->prepare("SELECT permissions, is_super_admin FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();
        if(!$user) return [];

        $modules = ['properties', 'users', 'packages', 'subscriptions', 'settings', 'referrals', 'accounting', 'activity_logs', 'kyc', 'support'];

        if(!empty($user['is_super_admin']) && $user['is_super_admin']) {
            $full = [];
            foreach($modules as $m) $full[$m] = ['view' => true, 'edit' => true];
            return $full;
        }

        if(empty($user['permissions'])) {
            $default = [];
            foreach($modules as $m) $default[$m] = ['view' => false, 'edit' => false];
            return $default;
        }

        $perms = json_decode($user['permissions'], true);
        if(!is_array($perms)) $perms = [];

        $new_perms = [];
        foreach($modules as $mod) {
            if(isset($perms[$mod])) {
                if(is_array($perms[$mod])) {
                    $new_perms[$mod] = [
                        'view' => isset($perms[$mod]['view']) ? (bool)$perms[$mod]['view'] : false,
                        'edit' => isset($perms[$mod]['edit']) ? (bool)$perms[$mod]['edit'] : false
                    ];
                } else {
                    $val = (bool)$perms[$mod];
                    $new_perms[$mod] = ['view' => $val, 'edit' => $val];
                }
            } else {
                $new_perms[$mod] = ['view' => false, 'edit' => false];
            }
        }
        return $new_perms;
    } catch (Exception $e) {
        return [];
    }
}

function hasViewPermission($permission, $pdo) {
    if(!isset($_SESSION['user_id'])) return false;
    $perms = getUserPermissions($_SESSION['user_id'], $pdo);
    return isset($perms[$permission]['view']) && $perms[$permission]['view'] === true;
}

function hasEditPermission($permission, $pdo) {
    if(!isset($_SESSION['user_id'])) return false;
    $perms = getUserPermissions($_SESSION['user_id'], $pdo);
    return isset($perms[$permission]['edit']) && $perms[$permission]['edit'] === true;
}

// ---- Referral System ----
function generateReferralCode() { return strtoupper(substr(md5(uniqid()), 0, 8)); }
function getReferrerIdByCode($pdo, $code) {
    if(empty($code)) return null;
    $stmt = $pdo->prepare("SELECT id FROM users WHERE referral_code = ?");
    $stmt->execute([$code]);
    $user = $stmt->fetch();
    return $user ? $user['id'] : null;
}
function getReferralLink($user_id) {
    $pdo = $GLOBALS['pdo'];
    $stmt = $pdo->prepare("SELECT referral_code FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $code = $stmt->fetchColumn();
    if(!$code) { $new_code = generateReferralCode(); $pdo->prepare("UPDATE users SET referral_code = ? WHERE id = ?")->execute([$new_code, $user_id]); $code = $new_code; }
    return $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . '/register.php?ref=' . $code;
}
function getReferralEarnings($pdo, $user_id, $status = null) {
    $sql = "SELECT e.*, u.name as referred_name, p.name as package_name FROM user_referral_earnings e JOIN users u ON e.referred_user_id = u.id JOIN packages p ON e.package_id = p.id WHERE e.user_id = ?";
    if($status) $sql .= " AND e.status = ?";
    $sql .= " ORDER BY e.created_at DESC";
    $stmt = $pdo->prepare($sql);
    if($status) $stmt->execute([$user_id, $status]);
    else $stmt->execute([$user_id]);
    return $stmt->fetchAll();
}
function getReferredUsers($pdo, $user_id) {
    $sql = "SELECT u.id, u.name, u.email, u.created_at as reg_date, (SELECT s.start_date FROM subscriptions s WHERE s.user_id = u.id AND s.status = 'active' ORDER BY s.id LIMIT 1) as activation_date FROM users u WHERE u.referred_by = ? ORDER BY u.created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$user_id]);
    return $stmt->fetchAll();
}
function getReferrerName($pdo, $user_id) {
    $stmt = $pdo->prepare("SELECT u.name FROM users u JOIN users r ON u.id = r.referred_by WHERE r.id = ?");
    $stmt->execute([$user_id]);
    return $stmt->fetchColumn() ?: 'N/A';
}
function calculateReferralNet($amount, $tds_percent, $admin_charge_percent) {
    $tds = ($amount * $tds_percent) / 100;
    $admin_charge = ($amount * $admin_charge_percent) / 100;
    $net = $amount - $tds - $admin_charge;
    return ['tds' => $tds, 'admin_charge' => $admin_charge, 'net' => $net];
}
function changeReferrer($pdo, $user_id, $new_referrer_id) {
    if($user_id == $new_referrer_id) return false;
    $pdo->prepare("UPDATE users SET referred_by = ?, manual_referral_updated = TRUE WHERE id = ?")->execute([$new_referrer_id, $user_id]);
    return true;
}

// ---- Accounting ----
function addAccountEntry($pdo, $type, $amount, $description, $category, $entry_date = null) {
    if($entry_date === null) $entry_date = date('Y-m-d');
    $sql = sprintf(
        "INSERT INTO account_entries (type, amount, description, category, entry_date) VALUES (%s, %s, %s, %s, %s)",
        $pdo->quote($type),
        (float)$amount,
        $pdo->quote($description),
        $pdo->quote($category),
        $pdo->quote($entry_date)
    );
    return $pdo->exec($sql) !== false;
}

function getAccountBalance($pdo) {
    $income = $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM account_entries WHERE type = 'income'")->fetchColumn();
    $expense = $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM account_entries WHERE type = 'expense'")->fetchColumn();
    return ['income' => $income, 'expense' => $expense, 'balance' => $income - $expense];
}
function getAccountEntries($pdo, $limit = 100) {
    $stmt = $pdo->query("SELECT * FROM account_entries ORDER BY entry_date DESC, id DESC LIMIT $limit");
    return $stmt->fetchAll();
}

// ---- Wallet ----
function getUserWalletBalance($pdo, $user_id) {
    $stmt = $pdo->prepare("SELECT wallet_balance FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    return (float) $stmt->fetchColumn();
}

function creditWallet($pdo, $user_id, $amount, $description, $reference_id = null, $batch_id = null) {
    if($amount <= 0) return false;
    $stmt = $pdo->prepare("UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?");
    $stmt->execute([$amount, $user_id]);
    $stmt = $pdo->prepare("INSERT INTO wallet_transactions (user_id, amount, type, description, reference_id, batch_id) VALUES (?, ?, 'credit', ?, ?, ?)");
    return $stmt->execute([$user_id, $amount, $description, $reference_id, $batch_id]);
}

function debitWallet($pdo, $user_id, $amount, $description, $reference_id = null) {
    if($amount <= 0) return false;
    $balance = getUserWalletBalance($pdo, $user_id);
    if($balance < $amount) return false;
    $stmt = $pdo->prepare("UPDATE users SET wallet_balance = wallet_balance - ? WHERE id = ?");
    $stmt->execute([$amount, $user_id]);
    $stmt = $pdo->prepare("INSERT INTO wallet_transactions (user_id, amount, type, description, reference_id) VALUES (?, ?, 'debit', ?, ?)");
    return $stmt->execute([$user_id, $amount, $description, $reference_id]);
}

// ===== 🔥 4K Social Image Generator =====
function generateSocialCard($property) {
    if (!extension_loaded('gd')) return $property['image_url'] ?? '';
    $font_path = __DIR__ . '/fonts/Inter.ttf';
    $font_exists = file_exists($font_path);

    try {
        $width = 1920;
        $height = 1080;
        $img = imagecreatetruecolor($width, $height);
        if (!$img) return $property['image_url'] ?? '';

        $dark_blue = imagecolorallocate($img, 15, 23, 42);
        imagefilledrectangle($img, 0, 0, $width, $height, $dark_blue);
        for ($i = 0; $i < $height; $i += 10) {
            $ratio = $i / $height;
            $r = (int)(15 + (30 - 15) * $ratio);
            $g = (int)(23 + (58 - 23) * $ratio);
            $b = (int)(42 + (138 - 42) * $ratio);
            $col = imagecolorallocate($img, $r, $g, $b);
            imagefilledrectangle($img, 0, $i, $width, $i + 10, $col);
        }

        $white = imagecolorallocate($img, 255, 255, 255);
        $gold = imagecolorallocate($img, 251, 191, 36);
        $light_gray = imagecolorallocate($img, 200, 210, 220);
        $dark_bg = imagecolorallocate($img, 15, 23, 42);

        if (!$font_exists) {
            $f_size = 5;
            $lines = [
                strtoupper($property['title'] ?? 'PROPERTY'),
                "BANK: " . ($property['bank_name'] ?? 'N/A'),
                "PRICE: ₹ " . indianCurrencyFormat($property['price'] ?? 0),
                "CITY: " . ($property['city'] ?? ''),
                "CONTACT: " . ($property['contact_number'] ?? 'N/A')
            ];
            $y = 200;
            foreach ($lines as $line) {
                $x = (int)(($width - (strlen($line) * imagefontwidth($f_size))) / 2);
                imagestring($img, $f_size, $x, $y, $line, $white);
                $y += 100;
            }
            return saveImage($img);
        }

        $font_regular = $font_path;
        $title = strtoupper($property['title'] ?? 'PRIME PROPERTY');
        $title_size = 120;
        $title_box = imagettfbbox($title_size, 0, $font_regular, $title);
        $title_width = $title_box[2] - $title_box[0];
        $x = (int)(($width - $title_width) / 2);
        imagettftext($img, $title_size, 0, $x, 250, $gold, $font_regular, $title);

        $bank = strtoupper($property['bank_name'] ?? 'BANK AUCTION');
        $bank_size = 70;
        $bank_box = imagettfbbox($bank_size, 0, $font_regular, $bank);
        $bank_w = ($bank_box[2] - $bank_box[0]) + 120;
        $bank_h = 100;
        $bank_x = (int)(($width - $bank_w) / 2);
        imagefilledrectangle($img, $bank_x, 320, $bank_x + $bank_w, 320 + $bank_h, $gold);
        $txt_x = $bank_x + 60;
        $txt_y = 320 + 80;
        imagettftext($img, $bank_size, 0, $txt_x, $txt_y, $dark_bg, $font_regular, $bank);

        $type = $property['type'] ?? 'N/A';
        $possession = $property['possession_type'] ?? 'N/A';
        $info_line = "TYPE: $type   |   POSSESSION: $possession";
        $info_size = 50;
        $info_box = imagettfbbox($info_size, 0, $font_regular, $info_line);
        $info_w = $info_box[2] - $info_box[0];
        $x = (int)(($width - $info_w) / 2);
        imagettftext($img, $info_size, 0, $x, 520, $white, $font_regular, $info_line);

        $city = $property['city'] ?? '';
        $locality = $property['locality'] ?? '';
        $state = $property['state'] ?? '';
        $loc_str = "$city, $locality, $state";
        $loc_size = 44;
        $loc_box = imagettfbbox($loc_size, 0, $font_regular, $loc_str);
        $loc_w = $loc_box[2] - $loc_box[0];
        $x = (int)(($width - $loc_w) / 2);
        imagettftext($img, $loc_size, 0, $x, 620, $light_gray, $font_regular, $loc_str);

        $address = $property['location'] ?? '';
        $addr_size = 40;
        $addr_box = imagettfbbox($addr_size, 0, $font_regular, $address);
        $addr_w = $addr_box[2] - $addr_box[0];
        if ($addr_w > $width - 200) {
            $address = substr($address, 0, 80) . '...';
            $addr_box = imagettfbbox($addr_size, 0, $font_regular, $address);
            $addr_w = $addr_box[2] - $addr_box[0];
        }
        $x = (int)(($width - $addr_w) / 2);
        imagettftext($img, $addr_size, 0, $x, 720, $white, $font_regular, $address);

        $price = "RESERVE PRICE: ₹ " . indianCurrencyFormat($property['price'] ?? 0);
        $emd = "EMD: ₹ " . indianCurrencyFormat($property['emd_amount'] ?? 0);
        $bid = "BID INCREMENT: ₹ " . indianCurrencyFormat($property['bid_increment'] ?? 0);
        $area = "AREA: " . ($property['sqft'] ?? 0) . " Sq Ft";
        $items = [$price, $emd, $bid, $area];
        $cols = 4;
        $box_w = 700;
        $box_h = 150;
        $gap = 40;
        $start_x = (int)(($width - ($box_w * $cols + $gap * ($cols - 1))) / 2);
        $box_y = 800;
        foreach ($items as $i => $text) {
            $x_pos = $start_x + ($i * ($box_w + $gap));
            $box_color = imagecolorallocate($img, 30, 50, 80);
            imagefilledrectangle($img, $x_pos, $box_y, $x_pos + $box_w, $box_y + $box_h, $box_color);
            imagerectangle($img, $x_pos, $box_y, $x_pos + $box_w, $box_y + $box_h, $gold);
            $parts = explode(':', $text);
            $label = $parts[0] . ':';
            $value = isset($parts[1]) ? trim($parts[1]) : '';
            $label_size = 32;
            $value_size = 44;
            $label_box = imagettfbbox($label_size, 0, $font_regular, $label);
            $label_w = $label_box[2] - $label_box[0];
            $lx = (int)($x_pos + ($box_w - $label_w) / 2);
            imagettftext($img, $label_size, 0, $lx, $box_y + 50, $light_gray, $font_regular, $label);
            $value_box = imagettfbbox($value_size, 0, $font_regular, $value);
            $value_w = $value_box[2] - $value_box[0];
            $vx = (int)($x_pos + ($box_w - $value_w) / 2);
            imagettftext($img, $value_size, 0, $vx, $box_y + 120, $white, $font_regular, $value);
        }

        $start = $property['auction_start_time'] ?? 'N/A';
        $end = $property['auction_end_time'] ?? 'N/A';
        $deadline = $property['emd_deadline'] ?? 'N/A';
        $auction_date = $property['auction_date'] ?? '';
        if (!empty($auction_date)) {
            $auction_date = date('d M Y', strtotime($auction_date));
        }
        $date_line = "START: $start   |   END: $end   |   EMD DEADLINE: $deadline   |   AUCTION DATE: $auction_date";
        $date_size = 40;
        $date_box = imagettfbbox($date_size, 0, $font_regular, $date_line);
        $date_w = $date_box[2] - $date_box[0];
        if ($date_w > $width - 100) {
            $date_line = "START: $start   |   END: $end";
            $date_box = imagettfbbox($date_size, 0, $font_regular, $date_line);
            $date_w = $date_box[2] - $date_box[0];
        }
        $x = (int)(($width - $date_w) / 2);
        imagettftext($img, $date_size, 0, $x, 1050, $white, $font_regular, $date_line);

        $borrower = "BORROWER: " . ($property['borrower_name'] ?? 'N/A');
        $contact = "CONTACT: " . ($property['contact_number'] ?? 'N/A');
        $info_size2 = 44;
        $borrower_box = imagettfbbox($info_size2, 0, $font_regular, $borrower);
        $borrower_w = $borrower_box[2] - $borrower_box[0];
        $x = (int)(($width - $borrower_w) / 2);
        imagettftext($img, $info_size2, 0, $x, 1200, $gold, $font_regular, $borrower);
        $contact_box = imagettfbbox($info_size2, 0, $font_regular, $contact);
        $contact_w = $contact_box[2] - $contact_box[0];
        $x = (int)(($width - $contact_w) / 2);
        imagettftext($img, $info_size2, 0, $x, 1280, $white, $font_regular, $contact);

        $brand = "🔹 PRIME PROPERTY";
        $brand_size = 50;
        $brand_box = imagettfbbox($brand_size, 0, $font_regular, $brand);
        $brand_w = $brand_box[2] - $brand_box[0];
        $x = (int)(($width - $brand_w) / 2);
        imagettftext($img, $brand_size, 0, $x, 1900, $gold, $font_regular, $brand);

        return saveImage($img);

    } catch (Exception $e) {
        return $property['image_url'] ?? '';
    }
}

function saveImage($img) {
    $upload_dir = 'uploads/';
    if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
    $filename = 'social_' . time() . '_' . bin2hex(random_bytes(6)) . '.png';
    $path = $upload_dir . $filename;
    imagepng($img, $path, 0);
    imagedestroy($img);
    return $path;
}

// ============================================================
// 📧 SEND EMAIL VIA BREVO HTTP API (Bypasses SMTP Block)
// ============================================================
if (!function_exists('sendEmailViaBrevo')) {
    function sendEmailViaBrevo($to, $subject, $body, $from_email = null, $from_name = null) {
        $api_key = getenv('BREVO_API_KEY') ?: '';
        if (empty($api_key)) {
            error_log("Brevo API Key missing");
            return false;
        }

        if (!$from_email) $from_email = getenv('SMTP_FROM_EMAIL') ?: 'backoffice.primepropertyindia@gmail.com';
        if (!$from_name) $from_name = getenv('SMTP_FROM_NAME') ?: 'Prime Property India';

        $data = [
            "sender" => ["name" => $from_name, "email" => $from_email],
            "to" => [["email" => $to]],
            "subject" => $subject,
            "htmlContent" => $body
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, 'https://api.brevo.com/v3/smtp/email');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'accept: application/json',
            'api-key: ' . $api_key,
            'content-type: application/json'
        ]);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http_code === 201 || $http_code === 200) {
            return true;
        } else {
            error_log("Brevo API Error: HTTP $http_code - $response");
            return false;
        }
    }
}

// Old fallback (kept for compatibility)
function sendEmailSMTP($to, $subject, $body, $from_email = null, $from_name = null) {
    return sendEmailViaBrevo($to, $subject, $body, $from_email, $from_name);
}

// ============================================================
// 📧 CENTRAL EMAIL TRIGGER SYSTEM (Dynamic & Editable)
// ============================================================
if (!function_exists('sendSystemEmail')) {
    function sendSystemEmail($event_type, $to_email, $data = []) {
        global $pdo;

        // 1. Check if Admin has enabled this email
        $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
        $stmt->execute(["email_on_{$event_type}"]);
        $toggle_val = $stmt->fetchColumn();
        
        // 🔥 FIX: PostgreSQL returns '1', 't', 'true', 1. We use loose comparison to catch all.
        if ($toggle_val != '1' && $toggle_val != 1 && $toggle_val != 'true' && $toggle_val != 't') {
            error_log("Email toggle for $event_type is OFF in DB. Value: " . var_export($toggle_val, true));
            return false;
        }

        // 2. Fetch Subject & Body Template
        $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key IN (?, ?)");
        $stmt->execute(["tpl_{$event_type}_subject", "tpl_{$event_type}_body"]);
        $tpl = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $subject = $tpl["tpl_{$event_type}_subject"] ?? "";
        $body = $tpl["tpl_{$event_type}_body"] ?? "";

        if (empty($subject)) $subject = "Notification from Prime Property";
        if (empty($body)) $body = "You have a new notification.";

        // 3. Replace Placeholders
        foreach ($data as $key => $value) {
            $subject = str_replace("{{$key}}", $value, $subject);
            $body = str_replace("{{$key}}", $value, $body);
        }

        // 4. Wrap in HTML Container
        $html_body = "
        <div style='font-family: Arial, sans-serif; background: #f4f7fc; padding: 20px;'>
            <div style='max-width: 600px; margin: 0 auto; background: #fff; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.1);'>
                <div style='background: #0f172a; padding: 20px; text-align: center;'>
                    <h2 style='color: #fbbf24; margin: 0;'>PRIME PROPERTY INDIA</h2>
                </div>
                <div style='padding: 30px; color: #334155; line-height: 1.6;'>
                    {$body}
                </div>
                <div style='background: #f8fafc; padding: 15px; text-align: center; border-top: 1px solid #e2e8f0;'>
                    <p style='margin: 0; color: #94a3b8; font-size: 12px;'>&copy; " . date('Y') . " Prime Property India.</p>
                </div>
            </div>
        </div>";

        // 5. Send via Brevo
        $sent = sendEmailViaBrevo($to_email, $subject, $html_body);
        if (!$sent) {
            error_log("Failed to send email via Brevo for event: $event_type to $to_email");
        }
        return $sent;
    }
}

// ===== 🔄 DAILY SPIN SYSTEM =====
function getCurrentSlot() {
    $hour = (int)date('H');
    if ($hour >= 0 && $hour < 8) return 1;
    if ($hour >= 8 && $hour < 14) return 2;
    return 3;
}

function getSlotTimeRange($slot) {
    switch($slot) {
        case 1: return '12 AM – 8 AM';
        case 2: return '8 AM – 2 PM';
        case 3: return '2 PM – 12 AM';
        default: return 'Unknown';
    }
}

function getUserSpinData($pdo, $user_id, $slot = null) {
    if ($slot === null) $slot = getCurrentSlot();
    $today = date('Y-m-d');
    $stmt = $pdo->prepare("SELECT * FROM user_spins WHERE user_id = ? AND slot_date = ? AND slot_number = ?");
    $stmt->execute([$user_id, $today, $slot]);
    $data = $stmt->fetch();
    if (!$data) {
        $stmt = $pdo->prepare("INSERT INTO user_spins (user_id, slot_date, slot_number, spins_used, reward_given, coins_earned) VALUES (?, ?, ?, 0, FALSE, 0)");
        $stmt->execute([$user_id, $today, $slot]);
        return ['spins_used' => 0, 'reward_given' => false, 'can_spin' => true, 'coins_earned' => 0];
    }
    return [
        'spins_used' => $data['spins_used'],
        'reward_given' => (bool)$data['reward_given'],
        'can_spin' => ($data['spins_used'] < 5),
        'coins_earned' => (int)$data['coins_earned'],
        'id' => $data['id']
    ];
}

function getRandomLowPriceProperty($pdo, $exclude_ids = [], $type = null) {
    $sql = "SELECT id, title, price, city, image_url, bank_name, type, auction_date 
            FROM properties 
            WHERE status = 'available' 
            AND auction_date IS NOT NULL 
            AND auction_date >= CURRENT_DATE"; 

    if ($type) {
        if ($type == 'car') {
            $sql .= " AND (type ILIKE '%Car%' OR type ILIKE '%Vehicle%')";
        } else {
            $sql .= " AND type NOT ILIKE '%Car%' AND type NOT ILIKE '%Vehicle%'";
        }
    }
    if (!empty($exclude_ids)) {
        $placeholders = implode(',', array_fill(0, count($exclude_ids), '?'));
        $sql .= " AND id NOT IN ($placeholders)";
    }
    $sql .= " ORDER BY price ASC LIMIT 10";
    $stmt = $pdo->prepare($sql);
    if (!empty($exclude_ids)) {
        $stmt->execute($exclude_ids);
    } else {
        $stmt->execute();
    }
    $props = $stmt->fetchAll();
    if (empty($props)) {
        $sql = "SELECT id, title, price, city, image_url, bank_name, type 
                FROM properties 
                WHERE status = 'available' 
                AND (auction_date IS NULL OR auction_date >= CURRENT_DATE)";
        if (!empty($exclude_ids)) {
            $placeholders = implode(',', array_fill(0, count($exclude_ids), '?'));
            $sql .= " AND id NOT IN ($placeholders)";
        }
        $sql .= " ORDER BY price ASC LIMIT 10";
        $stmt = $pdo->prepare($sql);
        if (!empty($exclude_ids)) $stmt->execute($exclude_ids);
        else $stmt->execute();
        $props = $stmt->fetchAll();
        if (empty($props)) return null;
    }
    $available = array_filter($props, function($p) use ($exclude_ids) {
        return !in_array($p['id'], $exclude_ids);
    });
    if (empty($available)) {
        $available = $props;
    }
    return $available[array_rand($available)];
}

function getSpinCoinSettings($pdo) {
    $min = $pdo->query("SELECT setting_value FROM settings WHERE setting_key='spin_min_coins'")->fetchColumn();
    $max = $pdo->query("SELECT setting_value FROM settings WHERE setting_key='spin_max_coins'")->fetchColumn();
    return ['min' => (float)$min ?: 3, 'max' => (float)$max ?: 7];
}

function performSpin($pdo, $user_id) {
    $today = date('Y-m-d');
    $slot = getCurrentSlot();
    $stmt = $pdo->prepare("SELECT spins_used, reward_given, coins_earned FROM user_spins WHERE user_id = ? AND slot_date = ? AND slot_number = ?");
    $stmt->execute([$user_id, $today, $slot]);
    $data = $stmt->fetch();
    if (!$data) {
        $stmt = $pdo->prepare("INSERT INTO user_spins (user_id, slot_date, slot_number, spins_used, reward_given, coins_earned) VALUES (?, ?, ?, 0, FALSE, 0)");
        $stmt->execute([$user_id, $today, $slot]);
        $spins_used = 0;
        $coins_earned = 0;
        $reward_given = false;
    } else {
        $spins_used = $data['spins_used'];
        $coins_earned = $data['coins_earned'];
        $reward_given = $data['reward_given'];
    }
    if ($spins_used >= 5) {
        return ['success' => false, 'message' => 'You have already used all spins for this slot.'];
    }

    $coin_settings = getSpinCoinSettings($pdo);
    $min_coin = $coin_settings['min'];
    $max_coin = $coin_settings['max'];
    $cap_per_slot = 22;

    $coin_amount = rand((int)$min_coin, (int)$max_coin);
    if ($coins_earned + $coin_amount > $cap_per_slot) {
        $coin_amount = $cap_per_slot - $coins_earned;
        if ($coin_amount < 1) $coin_amount = 0;
    }

    $new_spins = $spins_used + 1;
    $new_coins_earned = $coins_earned + $coin_amount;

    $stmt = $pdo->prepare("UPDATE user_spins SET spins_used = ?, coins_earned = ?, last_spin_at = CURRENT_TIMESTAMP WHERE user_id = ? AND slot_date = ? AND slot_number = ?");
    $stmt->execute([$new_spins, $new_coins_earned, $user_id, $today, $slot]);

    if ($coin_amount > 0) {
        $pdo->prepare("UPDATE users SET coins = coins + ? WHERE id = ?")->execute([$coin_amount, $user_id]);
    }

    $is_reward = ($new_spins == 5);
    if ($is_reward) {
        $pdo->prepare("UPDATE user_spins SET reward_given = TRUE WHERE user_id = ? AND slot_date = ? AND slot_number = ?")->execute([$user_id, $today, $slot]);
    }

    $show_property = true;
    if ($show_property) {
        if (!isset($_SESSION['shown_properties'])) {
            $_SESSION['shown_properties'] = [];
        }
        $exclude = $_SESSION['shown_properties'];
        $type = ($new_spins % 2 == 1) ? 'car' : 'property';
        $prop = getRandomLowPriceProperty($pdo, $exclude, $type);
        if (!$prop) {
            $prop = getRandomLowPriceProperty($pdo, $exclude);
        }
        if ($prop) {
            $_SESSION['shown_properties'][] = $prop['id'];
            if (count($_SESSION['shown_properties']) > 10) array_shift($_SESSION['shown_properties']);
            $response = [
                'success' => true,
                'message' => ($type == 'car') ? "🚗 +$coin_amount coins! Check out this car!" : "🏠 +$coin_amount coins! Check out this property!",
                'spins_used' => $new_spins,
                'show_property' => true,
                'property' => $prop,
                'coins' => $coin_amount,
                'is_reward' => $is_reward,
                'total_coins_earned' => $new_coins_earned,
                'type' => $type
            ];
        } else {
            $response = [
                'success' => true,
                'message' => "+$coin_amount coins! No property available.",
                'spins_used' => $new_spins,
                'show_property' => false,
                'coins' => $coin_amount,
                'is_reward' => $is_reward,
                'total_coins_earned' => $new_coins_earned
            ];
        }
    } else {
        $response = [
            'success' => true,
            'message' => "+$coin_amount coins!",
            'spins_used' => $new_spins,
            'show_property' => false,
            'coins' => $coin_amount,
            'is_reward' => $is_reward,
            'total_coins_earned' => $new_coins_earned
        ];
    }

    return $response;
}

function getSlotStatus($pdo, $user_id, $slot) {
    $data = getUserSpinData($pdo, $user_id, $slot);
    $spins = $data['spins_used'];
    $coins = $data['coins_earned'];
    $is_current = ($slot == getCurrentSlot());
    $is_past = (!$is_current && ($slot < getCurrentSlot()));
    $is_future = (!$is_current && ($slot > getCurrentSlot()));
    $status = [];
    $status['slot'] = $slot;
    $status['time_range'] = getSlotTimeRange($slot);
    $status['spins_used'] = $spins;
    $status['coins_earned'] = $coins;
    $status['is_current'] = $is_current;
    $status['is_past'] = $is_past;
    $status['is_future'] = $is_future;
    $status['can_spin'] = $data['can_spin'] && $is_current;
    if ($is_past) {
        if ($spins > 0) {
            $status['message'] = "✅ Spins: $spins/5 | Coins: $coins";
            $status['label'] = 'claimed';
        } else {
            $status['message'] = "❌ Missed Reward";
            $status['label'] = 'missed';
        }
    } elseif ($is_current) {
        if ($spins == 0) {
            $status['message'] = "⏳ You haven't spun yet!";
            $status['label'] = 'ready';
        } elseif ($spins < 5) {
            $status['message'] = "🔄 $spins/5 spins used | $coins coins earned";
            $status['label'] = 'progress';
        } else {
            $status['message'] = "✅ Completed! Total coins: $coins";
            $status['label'] = 'done';
        }
    } else {
        $status['message'] = "⏳ Upcoming Slot";
        $status['label'] = 'upcoming';
    }
    return $status;
}

// ---- Activity Log ----
function logActivity($pdo, $user_id, $activity_type, $details = null) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $stmt = $pdo->prepare("INSERT INTO user_activity_log (user_id, activity_type, details, ip_address) VALUES (?, ?, ?, ?)");
    return $stmt->execute([$user_id, $activity_type, $details, $ip]);
}

// ============================================================
// 🔥 Supabase Storage Functions (PERMANENT - Service Key)
// ============================================================

if (!function_exists('getSupabaseConfig')) {
    function getSupabaseConfig() {
        return [
            'url'    => getenv('SUPABASE_URL') ?: 'https://bqspzgwpqimjyhispwtp.supabase.co',
            'key'    => getenv('SUPABASE_SERVICE_KEY') ?: '',
            'bucket' => 'property-images',
        ];
    }
}

if (!function_exists('uploadFileToCloud')) {
    function uploadFileToCloud($file, $folder = 'general') {
        $cfg = getSupabaseConfig();
        if (empty($cfg['key'])) {
            $GLOBALS['supabase_last_error'] = "SUPABASE_SERVICE_KEY is missing from environment variables.";
            return false;
        }
        if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
            $GLOBALS['supabase_last_error'] = "PHP upload error. Code: " . ($file['error'] ?? 'unknown');
            return false;
        }
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg','jpeg','png','webp','gif','pdf','doc','docx'];
        if (!in_array($ext, $allowed)) {
            $GLOBALS['supabase_last_error'] = "Invalid file extension: $ext";
            return false;
        }
        $filename = time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $filepath = trim($folder, '/') . '/' . $filename;
        $content  = file_get_contents($file['tmp_name']);
        if ($content === false) {
            $GLOBALS['supabase_last_error'] = "Could not read file content.";
            return false;
        }
        $mime = $file['type'] ?: 'application/octet-stream';

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $cfg['url'] . '/storage/v1/object/' . $cfg['bucket'] . '/' . $filepath);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $cfg['key'],
            'apikey: ' . $cfg['key'],
            'Content-Type: ' . $mime,
            'x-upsert: true'
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $content);
        $response = curl_exec($ch);
        $code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);

        if (in_array($code, [200, 201, 204])) {
            return $cfg['url'] . '/storage/v1/object/public/' . $cfg['bucket'] . '/' . $filepath;
        }
        
        // 🔥 Capture exact error from Supabase for debugging
        $GLOBALS['supabase_last_error'] = "Supabase HTTP $code. Response: " . strip_tags($response) . " (cURL Error: $curl_err)";
        error_log("uploadFileToCloud FAILED: " . $GLOBALS['supabase_last_error']);
        return false;
    }
}

if (!function_exists('uploadAnyFile')) {
    function uploadAnyFile($file, $folder = 'general') {
        $url = uploadFileToCloud($file, $folder);
        if ($url) return ['url' => $url];
        return ['error' => 'Cloud upload failed. Check SUPABASE_SERVICE_KEY on Render.'];
    }
}

if (!function_exists('uploadToSupabase')) {
    function uploadToSupabase($file, $folder = 'slip', $bucket_name = null) {
        $url = uploadFileToCloud($file, $folder);
        return $url ?: null;
    }
}

if (!function_exists('deleteFromSupabase')) {
    function deleteFromSupabase($file_url, $bucket_name = null) {
        if (empty($file_url) || strpos($file_url, 'http') !== 0) return false;
        $cfg = getSupabaseConfig();
        if (empty($cfg['key'])) return false;
        $bucket = $bucket_name ?: $cfg['bucket'];

        $needle = '/storage/v1/object/public/' . $bucket . '/';
        $pos = strpos($file_url, $needle);
        if ($pos === false) return false;
        $object_path = substr($file_url, $pos + strlen($needle));

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $cfg['url'] . '/storage/v1/object/' . $bucket . '/' . $object_path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $cfg['key'],
            'apikey: ' . $cfg['key'],
        ]);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return in_array($code, [200, 204]);
    }
}

if (!function_exists('deleteCloudFileByUrl')) {
    function deleteCloudFileByUrl($file_url) {
        if (empty($file_url)) return false;
        if (strpos($file_url, 'http') === 0) {
            return deleteFromSupabase($file_url);
        }
        $local = __DIR__ . '/' . ltrim($file_url, '/');
        if (file_exists($local)) {
            return @unlink($local);
        }
        return false;
    }
}

if (!function_exists('cloudFileExists')) {
    function cloudFileExists($file_url) {
        if (empty($file_url)) return false;
        if (strpos($file_url, 'http') === 0) return true;
        return file_exists(__DIR__ . '/' . ltrim($file_url, '/'));
    }
}

if (!function_exists('uploadFile')) {
    function uploadFile($file, $target_dir = 'uploads/') {
        if (!is_dir($target_dir)) mkdir($target_dir, 0777, true);
        $filename = time() . '_' . basename($file['name']);
        $target_file = $target_dir . $filename;
        if (move_uploaded_file($file['tmp_name'], $target_file)) {
            return $target_file;
        }
        return null;
    }
}

if (!function_exists('safeDateFormat')) {
    function safeDateFormat($dateStr) {
        if (empty($dateStr) || strtotime($dateStr) === false) {
            return 'N/A';
        }
        return date('d M Y', strtotime($dateStr));
    }
}

// ============================================================
// 💰 MLM INCOME DISTRIBUTION (PENDING MODE)
// ============================================================
function distributeIncome($pdo, $buyer_id, $amount, $package_id, $batch_id = null) {
    $all_users = [];
    $stmt = $pdo->query("SELECT id, name, referred_by, free_user_income_enabled FROM users");
    while ($row = $stmt->fetch()) {
        $all_users[$row['id']] = $row;
    }

    $active_subs_by_user = [];
    $stmt = $pdo->query("SELECT user_id, SUM(amount) as total FROM subscriptions WHERE status = 'active' AND end_date >= CURRENT_DATE GROUP BY user_id");
    while ($row = $stmt->fetch()) {
        $active_subs_by_user[$row['user_id']] = (float)$row['total'];
    }

    $user_active_pkg = [];
    $stmt = $pdo->query("
        SELECT DISTINCT ON (s.user_id) s.user_id, p.name as pkg_name, p.direct_income_percent, p.is_team_turnover_eligible
        FROM subscriptions s
        JOIN packages p ON s.package_id = p.id
        WHERE s.status = 'active' AND s.end_date >= CURRENT_DATE
        ORDER BY s.user_id, s.id DESC
    ");
    while ($row = $stmt->fetch()) {
        $user_active_pkg[$row['user_id']] = $row;
    }

    $free_user_pct = 0;
    $free_setting = $pdo->query("SELECT percentage FROM income_settings WHERE income_type = 'free_user_direct' AND status = 1 LIMIT 1")->fetch();
    if ($free_setting) $free_user_pct = (float)$free_setting['percentage'];

    $team_slabs = $pdo->query("SELECT min_turnover, max_turnover, percentage FROM income_settings WHERE income_type = 'team_turnover' AND status = 1 ORDER BY min_turnover ASC")->fetchAll();

    $children_map = [];
    foreach ($all_users as $uid => $u) {
        $parent = $u['referred_by'];
        if ($parent && isset($all_users[$parent])) {
            $children_map[$parent][] = $uid;
        }
    }

    $team_turnover_cache = [];
    $computeTurnover = function($uid) use (&$computeTurnover, &$children_map, &$active_subs_by_user, &$team_turnover_cache) {
        if (isset($team_turnover_cache[$uid])) return $team_turnover_cache[$uid];
        $total = 0;
        if (isset($children_map[$uid])) {
            foreach ($children_map[$uid] as $child_id) {
                $total += isset($active_subs_by_user[$child_id]) ? $active_subs_by_user[$child_id] : 0;
                $total += $computeTurnover($child_id);
            }
        }
        $team_turnover_cache[$uid] = $total;
        return $total;
    };
    foreach ($all_users as $uid => $u) {
        $computeTurnover($uid);
    }

    $getDirectPct = function($user_id) use (&$all_users, &$user_active_pkg, $free_user_pct) {
        if (isset($user_active_pkg[$user_id])) {
            return (float)($user_active_pkg[$user_id]['direct_income_percent'] ?? 0);
        } else {
            $enabled = !empty($all_users[$user_id]['free_user_income_enabled']);
            return $enabled ? $free_user_pct : 0;
        }
    };

    $getTeamPct = function($user_id) use (&$team_turnover_cache, &$team_slabs, &$user_active_pkg) {
        if (!isset($user_active_pkg[$user_id])) return 0;
        if (empty($user_active_pkg[$user_id]['is_team_turnover_eligible'])) return 0;
        $turnover = $team_turnover_cache[$user_id] ?? 0;
        $matched_pct = 0;
        foreach ($team_slabs as $slab) {
            $min = (float)$slab['min_turnover'];
            $max = $slab['max_turnover'] !== null ? (float)$slab['max_turnover'] : PHP_FLOAT_MAX;
            if ($turnover >= $min && $turnover <= $max) {
                $matched_pct = (float)$slab['percentage'];
            }
        }
        return $matched_pct;
    };

    $current_user_id = $buyer_id;
    $last_direct_pct = 0;
    $last_team_pct = 0;
    $level = 1;
    $max_levels = 10;

    while ($level <= $max_levels) {
        $sponsor_id = $all_users[$current_user_id]['referred_by'] ?? null;
        if (!$sponsor_id || !isset($all_users[$sponsor_id])) break;

        $direct_pct = $getDirectPct($sponsor_id);
        if ($direct_pct > $last_direct_pct) {
            $diff_pct = $direct_pct - $last_direct_pct;
            $commission = ($amount * $diff_pct) / 100;
            if ($commission > 0) {
                try {
                    $ins = $pdo->prepare("INSERT INTO user_earnings (user_id, from_user_id, amount, income_type, description, batch_id, status) VALUES (?, ?, ?, 'direct', ?, ?, 'pending')");
                    $ins->execute([$sponsor_id, $buyer_id, $commission, "Level $level Direct Diff ($diff_pct%) from User ID: $buyer_id", $batch_id]);
                } catch (Exception $e) {
                    error_log("distributeIncome Direct Error: " . $e->getMessage());
                }
            }
            $last_direct_pct = $direct_pct;
        }

        $team_pct = $getTeamPct($sponsor_id);
        if ($team_pct > $last_team_pct) {
            $diff_pct = $team_pct - $last_team_pct;
            $commission = ($amount * $diff_pct) / 100;
            if ($commission > 0) {
                try {
                    $ins2 = $pdo->prepare("INSERT INTO user_earnings (user_id, from_user_id, amount, income_type, description, batch_id, status) VALUES (?, ?, ?, 'team_turnover', ?, ?, 'pending')");
                    $ins2->execute([$sponsor_id, $buyer_id, $commission, "Level $level Team Turnover Diff ($diff_pct%) from User ID: $buyer_id", $batch_id]);
                } catch (Exception $e) {
                    error_log("distributeIncome Team Error: " . $e->getMessage());
                }
            }
            $last_team_pct = $team_pct;
        }

        $current_user_id = $sponsor_id;
        $level++;
        if ($last_direct_pct >= 100 && $last_team_pct >= 100) break;
    }
}

function getTeamTurnover($pdo, $user_id) {
    $total = 0;
    $stmt = $pdo->prepare("SELECT id FROM users WHERE referred_by = ?");
    $stmt->execute([$user_id]);
    $downlines = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($downlines as $downline_id) {
        $volStmt = $pdo->prepare("SELECT SUM(amount) FROM subscriptions WHERE user_id = ? AND status = 'active'");
        $volStmt->execute([$downline_id]);
        $total += $volStmt->fetchColumn() ?? 0;
        $total += getTeamTurnover($pdo, $downline_id);
    }
    return $total;
}

// ============================================================
// 🛡️ SECURITY: BOT PROTECTION & RATE LIMITING
// ============================================================
function blockBadBots() {
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $badBots = ['SemrushBot', 'AhrefsBot', 'MJ12bot', 'DotBot', 'BLEXBot', 'DataForSeoBot', 'ZoominfoBot', 'Screaming Frog'];
    foreach ($badBots as $bot) {
        if (stripos($userAgent, $bot) !== false) {
            http_response_code(403);
            die("Access Denied. Bots are not allowed.");
        }
    }
}

function checkRateLimit($limit = 30, $timeWindow = 60) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if ($ip === '127.0.0.1' || $ip === '::1') return;

    $file = sys_get_temp_dir() . '/rl_' . md5($ip);
    $data = file_exists($file) ? json_decode(file_get_contents($file), true) : ['count' => 0, 'start' => time()];

    if (time() - $data['start'] > $timeWindow) {
        $data = ['count' => 1, 'start' => time()];
    } else {
        $data['count']++;
    }
    file_put_contents($file, json_encode($data));

    if ($data['count'] > $limit) {
        http_response_code(429);
        die("Too Many Requests. Please try again later.");
    }
}

// ============================================================
// 🔒 CHECK IF USER CAN VIEW PROPERTY (LOCAL vs ALL INDIA)
// ============================================================
function canUserViewProperty($pdo, $user_id, $property_city) {
    if (!$user_id) return false;

    $user_stmt = $pdo->prepare("SELECT city FROM users WHERE id = ?");
    $user_stmt->execute([$user_id]);
    $user_city = $user_stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT p.access_type
        FROM subscriptions s
        JOIN packages p ON s.package_id = p.id
        WHERE s.user_id = ? AND s.status = 'active' AND s.end_date >= CURRENT_DATE
    ");
    $stmt->execute([$user_id]);
    $accesses = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (in_array('all_india', $accesses)) {
        return true;
    }
    if (in_array('local_city', $accesses)) {
        if (strtolower(trim($user_city)) == strtolower(trim($property_city))) {
            return true; 
        }
    }
    return false;
}
// 🔥 Base64 Upload Bypass
if (!function_exists('uploadBase64ToCloud')) {
    function uploadBase64ToCloud($base64_string, $folder = 'general') {
        $cfg = getSupabaseConfig();
        if (empty($cfg['key'])) return false;

        if (preg_match('/^data:(.*?);base64,/', $base64_string, $type)) {
            $base64_string = substr($base64_string, strpos($base64_string, ',') + 1);
            $type = strtolower($type[1]); 
            if (!in_array($type, ['image/jpeg', 'image/png', 'application/pdf', 'image/webp', 'image/gif'])) {
                return false;
            }
            $data = base64_decode($base64_string);
            if ($data === false) return false;
        } else {
            return false;
        }

        $ext = 'jpg';
        if ($type == 'application/pdf') $ext = 'pdf';
        elseif ($type == 'image/png') $ext = 'png';
        elseif ($type == 'image/webp') $ext = 'webp';
        elseif ($type == 'image/gif') $ext = 'gif';

        $filename = time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $filepath = trim($folder, '/') . '/' . $filename;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $cfg['url'] . '/storage/v1/object/' . $cfg['bucket'] . '/' . $filepath);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $cfg['key'],
            'apikey: ' . $cfg['key'],
            'Content-Type: ' . $type,
            'x-upsert: true'
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        $response = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (in_array($code, [200, 201, 204])) {
            return $cfg['url'] . '/storage/v1/object/public/' . $cfg['bucket'] . '/' . $filepath;
        }
        error_log("uploadBase64ToCloud FAILED: HTTP $code - $response");
        return false;
    }
}
?>
