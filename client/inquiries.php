<?php
// client/inquiries.php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

ini_set('log_errors', 1);
ini_set('error_log', dirname(__DIR__) . '/logs/php_errors.log');

require_once __DIR__ . '/auth_guard.php'; // must start session + logged_in check

// CSRF
if (empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// DB
$host = 'localhost';
$dbname = 'family_bridge';
$username = 'root';
$password = '';

$error_message = '';
$success_message = '';

$user_name = 'User';
$user_email = '';
$user_reg_id = 'Not Set';

// form defaults
$form_type = 'general';
$form_subject = '';
$form_message = '';

$inquiries = [];

// helpers
function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function badgeClassStatus(string $status): string {
  $status = strtolower($status);
  if ($status === 'resolved') return 'status-approved';
  if ($status === 'inprogress') return 'status-pending';
  return 'status-missing'; // new
}
function statusLabel(string $status): string {
  $status = strtolower($status);
  if ($status === 'resolved') return 'Resolved';
  if ($status === 'inprogress') return 'In Progress';
  return 'New';
}
function typeLabel(string $t): string {
  $map = [
    'general' => 'General',
    'adoption' => 'Adoption Process',
    'children' => 'Children / Profiles',
    'technical' => 'Technical Issue',
    'other' => 'Other',
  ];
  $t = strtolower($t ?: 'general');
  return $map[$t] ?? ucfirst($t);
}

try {
  $pdo = new PDO(
    "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
    $username,
    $password,
    [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]
  );

  $user_id = (int)($_SESSION['user_id'] ?? 0);
  if ($user_id <= 0) {
    session_destroy();
    header("Location: ../login.php?expired=true");
    exit();
  }

  // Get user + latest application for name + email + reg id
  $stmt = $pdo->prepare("
    SELECT
      u.id, u.email, u.registration_id,
      a.husband_name, a.wife_name
    FROM users u
    LEFT JOIN applications a ON u.id = a.user_id
    WHERE u.id = ?
    ORDER BY a.id DESC
    LIMIT 1
  ");
  $stmt->execute([$user_id]);
  $user = $stmt->fetch();

  if (!$user) {
    session_destroy();
    header("Location: ../login.php?expired=true");
    exit();
  }

  $user_email = (string)($user['email'] ?? '');
  $user_reg_id = e($user['registration_id'] ?? 'Not Set');

  if (!empty($user['husband_name']) && !empty($user['wife_name'])) {
    $user_name = (string)$user['husband_name'] . ' & ' . (string)$user['wife_name'];
  } elseif (!empty($user['husband_name'])) {
    $user_name = (string)$user['husband_name'];
  } else {
    $user_name = $user_email ?: 'User';
  }

  // Handle submit (POST)
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!$csrf || !hash_equals($_SESSION['csrf_token'], $csrf)) {
      throw new RuntimeException("Invalid CSRF token.");
    }

    $form_type = strtolower(trim((string)($_POST['type'] ?? 'general')));
    $form_subject = trim((string)($_POST['subject'] ?? ''));
    $form_message = trim((string)($_POST['message'] ?? ''));

    $allowed_types = ['general','adoption','children','technical','other'];
    if (!in_array($form_type, $allowed_types, true)) $form_type = 'general';

    if ($form_subject === '' || mb_strlen($form_subject) < 3) {
      $error_message = "Please enter a subject (min 3 characters).";
    } elseif ($form_message === '' || mb_strlen($form_message) < 10) {
      $error_message = "Please enter a message (min 10 characters).";
    } elseif ($user_email === '') {
      $error_message = "Your email is missing. Please re-login.";
    } else {

      // ✅ If your inquiries table has 'priority' as NOT NULL, keep this default value.
      // If priority column DOES NOT exist, remove "priority" from query completely.
      $hasPriorityColumn = true; // change to false if your table doesn't have priority

      if ($hasPriorityColumn) {
        $ins = $pdo->prepare("
          INSERT INTO inquiries (client_name, client_email, subject, message, type, priority, status, created_at, is_read)
          VALUES (?, ?, ?, ?, ?, 'low', 'new', NOW(), 0)
        ");
        $ins->execute([$user_name, $user_email, $form_subject, $form_message, $form_type]);
      } else {
        $ins = $pdo->prepare("
          INSERT INTO inquiries (client_name, client_email, subject, message, type, status, created_at, is_read)
          VALUES (?, ?, ?, ?, ?, 'new', NOW(), 0)
        ");
        $ins->execute([$user_name, $user_email, $form_subject, $form_message, $form_type]);
      }

      header("Location: inquiries.php?sent=true");
      exit();
    }
  }

  // Flash message
  if (!empty($_GET['sent']) && $_GET['sent'] === 'true') {
    $success_message = "Inquiry sent successfully. Our team will respond soon.";
  }

  // Load inquiry history for this client (by email)
  if ($user_email !== '') {
    $q = $pdo->prepare("
      SELECT *
      FROM inquiries
      WHERE client_email = ?
      ORDER BY created_at DESC, id DESC
      LIMIT 100
    ");
    $q->execute([$user_email]);
    $inquiries = $q->fetchAll();
  }

} catch (Exception $e) {
  error_log("client/inquiries.php error: " . $e->getMessage());
  $error_message = "System error. Please try again later.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Inquiries | Family Bridge Portal</title>

  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link rel="stylesheet" href="style/status.css">

  <link rel="shortcut icon" href="../favlogo.png" type="logo">

  <style>
    *{margin:0;padding:0;box-sizing:border-box;font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif}
    body{background:#f5f7fb;color:#0f172a}
    .main-content{padding:18px;}
    @media(max-width: 980px){ .main-content{margin-left:0} }

    .top-card{background:#fff;border:1px solid #eaeef5;border-radius:14px;padding:14px;margin:14px 0; box-shadow: 0 10px 22px rgba(15,23,42,.06)}
    .top-row{display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap}
    .title{font-weight:950;font-size:18px;display:flex;align-items:center;gap:10px}
    .hint{color:#64748b;font-size:.92rem;margin-top:6px;line-height:1.35}

    .system-alert{background:#fee2e2;color:#991b1b;padding:14px;border-radius:12px;margin:12px 0;border:1px solid #fecaca}
    .system-ok{background:#dcfce7;color:#166534;padding:14px;border-radius:12px;margin:12px 0;border:1px solid #bbf7d0;font-weight:900}

    .status-badge{display:inline-flex;align-items:center;gap:8px;padding:8px 10px;border-radius:999px;font-weight:900;font-size:12px;border:1px solid #e6e6e6;background:#fff}
    .status-approved{background:#dcfce7;border-color:#bbf7d0;color:#166534}
    .status-pending{background:#fff7ed;border-color:#fed7aa;color:#9a3412}
    .status-missing{background:#f1f5f9;border-color:#e2e8f0;color:#475569}

    .grid{display:grid;grid-template-columns: 1.1fr .9fr; gap:14px; align-items:start}
    @media(max-width: 980px){ .grid{grid-template-columns:1fr} }

    .card{background:#fff;border:1px solid #eaeef5;border-radius:14px;padding:14px; box-shadow: 0 10px 22px rgba(15,23,42,.06)}
    label{font-weight:900;display:block;margin-bottom:6px}
    select,input[type="text"],textarea{width:100%;padding:10px 12px;border:1px solid #dbe3f0;border-radius:12px;outline:none;background:#fff}
    textarea{min-height:120px;resize:vertical}
    .btn{border:0;border-radius:12px;padding:11px 14px;cursor:pointer;font-weight:950;display:inline-flex;align-items:center;gap:10px}
    .btn-primary{background:#2c7be5;color:#fff}

    table{width:100%;border-collapse:collapse;background:#fff;border:1px solid #eaeef5;border-radius:14px;overflow:hidden}
    th,td{padding:12px;border-bottom:1px solid #eef2f7;text-align:left;font-size:14px;vertical-align:top}
    th{background:#f8fafc;font-weight:950}
    .muted{color:#64748b;font-size:13px}

    details{background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:10px 12px}
    summary{cursor:pointer;font-weight:950}
    .reply{margin-top:10px;padding:10px 12px;border-radius:12px;background:#eef2ff;border:1px solid #c7d2fe}
    .msgbox{margin-top:10px;padding:10px 12px;border-radius:12px;background:#fff;border:1px solid #e2e8f0;white-space:pre-wrap}
  </style>
</head>

<body>

<?php include __DIR__ . '/includes/header.php'; ?>
<?php include __DIR__ . '/includes/sidebar.php'; ?>

<main class="main-content">

  <div class="top-card">
    <div class="top-row">
      <div>
        <div class="title"><i class="fas fa-headset"></i> Inquiries</div>
        <div class="hint">
          Send a message to the Family Bridge team. You can track replies here.
          <br>Registration ID: <strong><?php echo $user_reg_id; ?></strong>
        </div>
      </div>

      <span class="status-badge status-pending">
        <i class="fas fa-user"></i> <?php echo e($user_name); ?>
      </span>
    </div>
  </div>

  <?php if ($error_message): ?>
    <div class="system-alert"><i class="fas fa-exclamation-circle"></i> <?php echo e($error_message); ?></div>
  <?php endif; ?>

  <?php if ($success_message): ?>
    <div class="system-ok"><i class="fas fa-check-circle"></i> <?php echo e($success_message); ?></div>
  <?php endif; ?>

  <div class="grid">

    <!-- Send Inquiry -->
    <section class="card">
      <div class="title" style="font-size:16px;"><i class="fas fa-paper-plane"></i> Send an Inquiry</div>
      <div class="hint" style="margin-bottom:12px;">Fill the form and submit. Our officers will reply after review.</div>

      <form method="POST" action="inquiries.php" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['csrf_token']); ?>">

        <div>
          <label>Type *</label>
          <select name="type" required>
            <option value="general"  <?php echo ($form_type==='general')?'selected':''; ?>>General</option>
            <option value="adoption"  <?php echo ($form_type==='adoption')?'selected':''; ?>>Adoption Process</option>
            <option value="children"  <?php echo ($form_type==='children')?'selected':''; ?>>Children / Profiles</option>
            <option value="technical" <?php echo ($form_type==='technical')?'selected':''; ?>>Technical Issue</option>
            <option value="other"     <?php echo ($form_type==='other')?'selected':''; ?>>Other</option>
          </select>
        </div>

        <div style="margin-top:10px;">
          <label>Subject *</label>
          <input type="text" name="subject" maxlength="255" required
                 value="<?php echo e($form_subject); ?>"
                 placeholder="Example: Document approval delay" />
        </div>

        <div style="margin-top:10px;">
          <label>Message *</label>
          <textarea name="message" required placeholder="Write your inquiry..."><?php echo e($form_message); ?></textarea>
        </div>

        <button class="btn btn-primary" type="submit" style="margin-top:12px;">
          <i class="fas fa-paper-plane"></i> Submit Inquiry
        </button>
      </form>
    </section>

   

  </div>

  <!-- Inquiry History -->
  <section class="top-card" style="margin-top:14px;">
    <div class="top-row">
      <div class="title" style="font-size:16px;"><i class="fas fa-inbox"></i> Your Inquiry History</div>
      <a class="btn" href="inquiries.php" style="background:#fff;border:1px solid #e2e8f0;color:#0f172a;">
        <i class="fas fa-rotate"></i> Refresh
      </a>
    </div>

    <div style="margin-top:12px;">
      <table>
        <thead>
          <tr>
            <th style="width:140px;">Status</th>
            <th>Subject</th>
            <th style="width:180px;">Type</th>
            <th style="width:190px;">Created</th>
            <th style="width:170px;">Details</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($inquiries)): ?>
          <tr>
            <td colspan="5" class="muted" style="padding:18px;">No inquiries yet.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($inquiries as $inq): ?>
            <?php
              $st = (string)($inq['status'] ?? 'new');
              $tp = (string)($inq['type'] ?? 'general');
              $hasReply = !empty($inq['reply_message']);
            ?>
            <tr>
              <td>
                <span class="status-badge <?php echo e(badgeClassStatus($st)); ?>">
                  <i class="fas fa-circle"></i> <?php echo e(statusLabel($st)); ?>
                </span>
              </td>

              <td>
                <div style="font-weight:950;"><?php echo e($inq['subject'] ?? '—'); ?></div>
                <div class="muted">ID: #<?php echo (int)($inq['id'] ?? 0); ?></div>
              </td>

              <td><?php echo e(typeLabel($tp)); ?></td>

              <td class="muted"><?php echo e($inq['created_at'] ?? ''); ?></td>

              <td>
                <details>
                  <summary>View</summary>

                  <div class="msgbox">
                    <div style="font-weight:950;margin-bottom:6px;">Your Message</div>
                    <?php echo nl2br(e($inq['message'] ?? '')); ?>
                  </div>

                  <?php if ($hasReply): ?>
                    <div class="reply">
                      <div style="font-weight:950;margin-bottom:6px;">
                        <i class="fas fa-reply"></i> Reply
                        <span class="muted" style="font-weight:700;">
                          <?php echo !empty($inq['replied_at']) ? ' • ' . e($inq['replied_at']) : ''; ?>
                        </span>
                      </div>
                      <?php echo nl2br(e($inq['reply_message'] ?? '')); ?>
                    </div>
                  <?php else: ?>
                    <div class="muted" style="margin-top:10px;">No reply yet.</div>
                  <?php endif; ?>
                </details>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

</main>

</body>
</html>