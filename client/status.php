<?php
// client/status.php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

ini_set('log_errors', 1);
ini_set('error_log', dirname(__DIR__) . '/logs/php_errors.log');

require_once __DIR__ . '/auth_guard.php';

if (empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// DB
$host = 'localhost';
$dbname = 'family_bridge';
$username = 'root';
$password = '';

$error_message = '';

$user_name = 'User';
$user_reg_id = 'Not Set';

$application_status = 'pending';
$eligibility_result = 'pending';

// Required docs
$required_docs = [];
$documents_data = [];
$reqStatusMap = [];

$total_required = 0;
$required_approved = 0;
$required_missing = 0;

$docs_ok = false;
$can_view_children = false;
$can_vote = false;

// ------------------------------------------------------
// NEW PROCESS STATES (CONNECT TO DB LATER)
// ------------------------------------------------------
// vote_status: pending | voted | approved_vote
// meeting_status: pending | scheduled | completed
// chief_status: pending | completed
// adoption_status: pending | adopted
$vote_status = 'pending';
$meeting_status = 'pending';
$chief_status = 'pending';
$adoption_status = 'pending';

// Optional UI info (connect later)
$selected_child_label = 'Not selected yet';
$meeting_datetime = 'Not scheduled';
$chief_note = 'Waiting for final confirmation';

// Helpers
function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function eligibilityBadge(string $res): array {
  if ($res === 'eligible') return ['Eligible', 'status-approved', 'fas fa-user-check'];
  if ($res === 'not_eligible') return ['Not Eligible', 'status-rejected', 'fas fa-user-times'];
  return ['Pending', 'status-pending', 'fas fa-hourglass-half'];
}

function appBadge(string $st): array {
  $st = strtolower($st);
  if ($st === 'approved') return ['Approved', 'status-approved', 'fas fa-check-circle'];
  if ($st === 'rejected') return ['Rejected', 'status-rejected', 'fas fa-times-circle'];
  if ($st === 'under_review') return ['Under Review', 'status-pending', 'fas fa-search'];
  return ['Pending', 'status-pending', 'fas fa-clock'];
}

function stepBadge(string $state): array {
  // state: done | active | pending
  if ($state === 'done') return ['Done', 'status-approved', 'fa-check-circle'];
  if ($state === 'active') return ['In Progress', 'status-pending', 'fa-hourglass-half'];
  return ['Locked', 'status-missing', 'fa-lock'];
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

  // User + latest application
  $stmt = $pdo->prepare("
    SELECT
      u.id, u.email, u.registration_id,
      a.husband_name, a.wife_name,
      COALESCE(a.status,'pending') AS app_status,
      COALESCE(a.eligibility_result,'pending') AS eligibility_result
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

  if (!empty($user['husband_name']) && !empty($user['wife_name'])) {
    $user_name = e($user['husband_name'] . ' & ' . $user['wife_name']);
  } elseif (!empty($user['husband_name'])) {
    $user_name = e($user['husband_name']);
  } else {
    $user_name = e($user['email']);
  }

  $user_reg_id = e($user['registration_id'] ?? 'Not Set');
  $eligibility_result = (string)($user['eligibility_result'] ?? 'pending');
  $application_status = strtolower((string)($user['app_status'] ?? 'pending'));

  // Required docs list
  $req = $pdo->query("
    SELECT id, requirement_name, is_required, sort_order, is_active
    FROM required_documents
    WHERE is_active = 1
    ORDER BY sort_order ASC, id ASC
  ");
  $required_docs = $req->fetchAll();

  foreach ($required_docs as $r) {
    if ((int)$r['is_required'] === 1) $total_required++;
  }

  // Uploaded docs
  $documents_stmt = $pdo->prepare("
    SELECT id, requirement_id, status, upload_date
    FROM documents
    WHERE user_id = ?
    ORDER BY upload_date DESC, id DESC
  ");
  $documents_stmt->execute([$user_id]);
  $documents_data = $documents_stmt->fetchAll();

  // Build status map for mandatory docs
  foreach ($required_docs as $r) {
    if ((int)$r['is_required'] !== 1) continue;
    $rid = (int)$r['id'];
    $reqStatusMap[$rid] = [
      'hasApproved' => false,
      'hasPending' => false,
      'latestStatus' => null,
      'state' => 'missing',
    ];
  }

  foreach ($documents_data as $d) {
    $rid = (int)($d['requirement_id'] ?? 0);
    if ($rid <= 0 || !isset($reqStatusMap[$rid])) continue;

    $status = (string)($d['status'] ?? '');

    if ($status === 'approved') $reqStatusMap[$rid]['hasApproved'] = true;
    if ($status === 'pending')  $reqStatusMap[$rid]['hasPending']  = true;

    if ($reqStatusMap[$rid]['latestStatus'] === null) {
      $reqStatusMap[$rid]['latestStatus'] = $status;
    }
  }

  foreach ($required_docs as $r) {
    if ((int)$r['is_required'] !== 1) continue;
    $rid = (int)$r['id'];

    $state = 'missing';
    if (!empty($reqStatusMap[$rid]['hasApproved'])) $state = 'approved';
    elseif (!empty($reqStatusMap[$rid]['hasPending'])) $state = 'pending';
    elseif (($reqStatusMap[$rid]['latestStatus'] ?? '') === 'rejected') $state = 'rejected';

    $reqStatusMap[$rid]['state'] = $state;

    if ($state === 'approved') $required_approved++;
    else $required_missing++;
  }

  // Lock if requirements not configured (safer)
  $docs_ok = ($total_required > 0) ? ($required_missing === 0) : false;

  $can_view_children = ($application_status === 'approved' && $docs_ok);
  $can_vote = ($application_status === 'approved' && $docs_ok);

  // -----------------------------------------------------------
  // TODO: Connect below states from DB
  // $vote_status, $meeting_status, $chief_status, $adoption_status
  // $selected_child_label, $meeting_datetime, $chief_note
  // -----------------------------------------------------------

} catch (Exception $e) {
  error_log("client/status.php error: " . $e->getMessage());
  $error_message = "System error. Please try again later.";
}

[$appText,$appClass,$appIcon] = appBadge($application_status);
[$eligText,$eligClass,$eligIcon] = eligibilityBadge($eligibility_result);
$percent = ($total_required > 0) ? (int)round(($required_approved / $total_required) * 100) : 0;

// Step states (UI logic)
$s1 = ($application_status === 'approved') ? 'done' : 'active';

// docs approved step: if no required docs configured -> pending lock
$s2 = ($total_required === 0) ? 'pending' : (($docs_ok) ? 'done' : 'active');

$s3 = ($can_vote) ? 'active' : 'pending';
if ($vote_status === 'voted' || $vote_status === 'approved_vote') $s3 = 'done';

$s4 = ($vote_status === 'voted') ? 'active' : 'pending';
if ($vote_status === 'approved_vote') $s4 = 'done';

$s5 = ($vote_status === 'approved_vote') ? 'active' : 'pending';
if ($meeting_status === 'scheduled' || $meeting_status === 'completed') $s5 = 'done';

$s6 = ($meeting_status === 'scheduled') ? 'active' : 'pending';
if ($meeting_status === 'completed') $s6 = 'done';

$s7 = ($meeting_status === 'completed') ? 'active' : 'pending';
if ($chief_status === 'completed') $s7 = 'done';

$s8 = ($chief_status === 'completed') ? 'active' : 'pending';
if ($adoption_status === 'adopted') $s8 = 'done';

$steps = [
  ['Application Approved', 'Admin approves your application.', $s1, 'fa-file-signature'],
  ['Mandatory Docs Approved', 'All required documents must be approved.', $s2, 'fa-clipboard-check'],
  ['Vote for ONE Child', 'Select only one child after approval.', $s3, 'fa-hand-pointer'],
  ['Admin Approves Vote', 'Admin confirms suitability & your selected child.', $s4, 'fa-user-shield'],
  ['Meeting Scheduled', 'Admin schedules meeting for verification.', $s5, 'fa-calendar-check'],
  ['Meeting Completed', 'Meeting is completed successfully.', $s6, 'fa-people-arrows'],
  ['Chief Finishes Process', 'Chief officer completes the process.', $s7, 'fa-gavel'],
  ['Child Adopted', 'Final status: child is adopted.', $s8, 'fa-heart'],
];

function nextActionText(
  int $total_required,
  int $required_missing,
  string $application_status,
  string $vote_status,
  string $meeting_status,
  string $chief_status,
  string $adoption_status
): string {
  if ($total_required === 0) return "Mandatory documents are not configured yet. Please contact Chief Officer/Admin.";
  if ($required_missing > 0) return "Upload missing mandatory documents and wait for admin approval.";
  if ($application_status !== 'approved') return "Wait for Admin to approve your application.";
  if ($vote_status === 'pending') return "Vote for only ONE child.";
  if ($vote_status === 'voted') return "Wait for Admin to approve your vote.";
  if ($vote_status === 'approved_vote' && $meeting_status === 'pending') return "Admin will schedule the meeting.";
  if ($meeting_status === 'scheduled') return "Attend the meeting and wait for completion.";
  if ($meeting_status === 'completed' && $chief_status !== 'completed') return "Chief Officer will finalize the process.";
  if ($chief_status === 'completed' && $adoption_status !== 'adopted') return "Final adoption confirmation pending.";
  return "Child adopted ✅";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Status | Family Bridge Portal</title>

  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link rel="shortcut icon" href="../favlogo.png" type="logo">

  <!-- Link your external CSS file here -->
  <link rel="stylesheet" href="style/status.css">
</head>
<style>
    *{margin:0;padding:0;box-sizing:border-box;font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif}
    body{background:#f6f7fb;color:#111827}
    </style>
<body>

<?php include __DIR__ . '/includes/header.php'; ?>
<?php include __DIR__ . '/includes/sidebar.php'; ?>

<main class="main-content">

  <section class="page-header">
    <h1>Status</h1>
    <p>Track your application, documents, voting, meeting, and final adoption progress.</p>
  </section>

  <?php if ($error_message): ?>
    <div class="alert alert-danger">
      <i class="fas fa-exclamation-circle"></i>
      <div><?php echo e($error_message); ?></div>
    </div>
  <?php endif; ?>

  <!-- Status Overview -->
  <section class="status-overview">
    <div class="overview-header">
      <h2><i class="fas fa-chart-line"></i> Status Overview</h2>

      <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a class="btn btn-outline" href="documents.php"><i class="fas fa-file-alt"></i> Document Center</a>

        <?php if ($can_view_children): ?>
          <a class="btn btn-primary" href="children.php"><i class="fas fa-unlock"></i> View Children</a>
        <?php else: ?>
          <a class="btn btn-outline" href="javascript:void(0)" onclick="return false;">
            <i class="fas fa-lock"></i> Children Locked
          </a>
        <?php endif; ?>
      </div>
    </div>

    <div class="overview-content">
      <div class="overview-item">
        <div class="overview-icon"><i class="<?php echo e($appIcon); ?>"></i></div>
        <h3>Application</h3>
        <p><strong><?php echo e($appText); ?></strong></p>
      </div>

      <div class="overview-item">
        <div class="overview-icon"><i class="<?php echo e($eligIcon); ?>"></i></div>
        <h3>Eligibility</h3>
        <p><strong><?php echo e($eligText); ?></strong></p>
      </div>

      <div class="overview-item">
        <div class="overview-icon"><i class="fas fa-clipboard-check"></i></div>
        <h3>Mandatory Documents</h3>
        <p><strong><?php echo (int)$required_approved; ?>/<?php echo (int)$total_required; ?></strong> Approved</p>

        <div class="progress-container">
          <div class="progress-label">
            <span>Progress</span>
            <span><?php echo (int)$percent; ?>%</span>
          </div>
          <div class="progress-bar">
            <div class="progress-fill" id="docProgressFill"></div>
          </div>
        </div>
      </div>

      <div class="overview-item">
        <div class="overview-icon"><i class="fas fa-id-card"></i></div>
        <h3>Registration ID</h3>
        <p><strong><?php echo $user_reg_id; ?></strong></p>
      </div>
    </div>

    <?php if ($can_vote): ?>
      <div class="alert alert-warning" style="margin-top:16px;">
        <i class="fas fa-triangle-exclamation"></i>
        <div>
          <strong>Important:</strong> You can vote for <strong>ONLY ONE</strong> child.
          After voting, wait for Admin approval and meeting schedule.
        </div>
      </div>
    <?php endif; ?>
  </section>

  <!-- Progress Timeline -->
  <section class="progress-timeline">
    <div class="timeline-header">
      <h2><i class="fas fa-diagram-project"></i> Adoption Process Timeline</h2>
      <div class="timeline-progress">
        <div class="progress-percentage"><?php echo (int)$percent; ?>%</div>
        <div style="color: var(--muted); font-weight:800;">Documents Approved</div>
      </div>
    </div>

    <div class="timeline">
      <?php foreach ($steps as $index => $st): ?>
        <?php
          [$label,$desc,$state,$icon] = $st;
          $timelineClass = ($state === 'done') ? 'completed' : (($state === 'active') ? 'current' : 'pending');
          [$bText,$bClass,$bIcon] = stepBadge($state);
          $statusClass = ($state === 'done') ? 'status-completed' : (($state === 'active') ? 'status-current' : 'status-pending');
        ?>
        <div class="timeline-item <?php echo e($timelineClass); ?>">
          <div class="timeline-icon"><i class="fas <?php echo e($icon); ?>"></i></div>

          <div class="timeline-content">
            <h4><?php echo ($index+1) . ') ' . e($label); ?></h4>
            <p><?php echo e($desc); ?></p>

            <span class="timeline-status <?php echo e($statusClass); ?>">
              <i class="fas <?php echo e($bIcon); ?>"></i> <?php echo e($bText); ?>
            </span>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- Requirements Status (Quick cards) -->
  <section class="requirements-status">
    <div class="requirements-header">
      <h2><i class="fas fa-info-circle"></i> Current Details</h2>
      <a class="btn btn-outline btn-sm" href="status.php"><i class="fas fa-sync-alt"></i> Refresh</a>
    </div>

    <div class="requirements-grid">
      <div class="requirement-card in-progress">
        <div class="requirement-header">
          <div class="requirement-icon in-progress"><i class="fas fa-child"></i></div>
          <div class="requirement-title">
            <h4>Selected Child</h4>
            <p>Your chosen child (only one allowed)</p>
          </div>
        </div>
        <div class="requirement-details"><strong><?php echo e($selected_child_label); ?></strong></div>
      </div>

      <div class="requirement-card pending">
        <div class="requirement-header">
          <div class="requirement-icon pending"><i class="fas fa-calendar"></i></div>
          <div class="requirement-title">
            <h4>Meeting Schedule</h4>
            <p>Admin will schedule after vote approval</p>
          </div>
        </div>
        <div class="requirement-details"><strong><?php echo e($meeting_datetime); ?></strong></div>
      </div>

      <div class="requirement-card pending">
        <div class="requirement-header">
          <div class="requirement-icon pending"><i class="fas fa-user-tie"></i></div>
          <div class="requirement-title">
            <h4>Chief Officer Note</h4>
            <p>Final confirmation message</p>
          </div>
        </div>
        <div class="requirement-details"><strong><?php echo e($chief_note); ?></strong></div>
      </div>
    </div>
  </section>

  <!-- Next Steps -->
  <section class="next-steps">
    <div class="next-steps-header">
      <i class="fas fa-bolt"></i>
      <h2>What you should do now</h2>
    </div>

    <div class="next-steps-content">
      <div class="next-step-card">
        <h4><i class="fas fa-route"></i> Next Action</h4>
        <p><?php echo e(nextActionText($total_required, $required_missing, $application_status, $vote_status, $meeting_status, $chief_status, $adoption_status)); ?></p>

        <div style="display:flex;gap:10px;flex-wrap:wrap;">
          <a class="btn btn-outline btn-sm" href="documents.php"><i class="fas fa-file-alt"></i> Documents</a>

          <?php if ($can_vote): ?>
            <a class="btn btn-primary btn-sm" href="children.php"><i class="fas fa-hand-pointer"></i> Vote</a>
          <?php else: ?>
            <a class="btn btn-outline btn-sm" href="javascript:void(0)" onclick="return false;">
              <i class="fas fa-lock"></i> Vote Locked
            </a>
          <?php endif; ?>
        </div>
      </div>

      <div class="next-step-card">
        <h4><i class="fas fa-shield-heart"></i> Rule</h4>
        <p>You can vote for only one child. The admin verifies suitability and approves your vote before scheduling a meeting.</p>
      </div>

      <div class="next-step-card">
        <h4><i class="fas fa-check-double"></i> Completion</h4>
        <p>After meeting completion, Chief Officer finishes the process and the child will be marked as adopted.</p>
      </div>
    </div>
  </section>

</main>

<script>
  // Document progress bar fill
  const percent = <?php echo (int)$percent; ?>;
  const fill = document.getElementById('docProgressFill');
  if(fill){
    const p = Math.max(0, Math.min(100, percent));
    fill.style.width = p + '%';
  }
</script>

</body>
</html>