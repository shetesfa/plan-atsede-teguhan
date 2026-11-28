<?php
// ============================================================
// የዐጸደ ትጉሃን የሪፖርት እና የፅ/ቤት የስራ ፍሰት ኤፒአይ (Hardened Reports Workflow API)
// ============================================================

require_once __DIR__ . '/config.php';

$auth = requireAuth(); // የግድ የተረጋገጠ ተጠቃሚ መሆን አለበት!
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// 1. ሪፖርቶችን ማምጣት (GET Reports)
if ($method === 'GET') {
    // የአንድን ሪፖርት ታሪክ ማምጣት (Audit Trail)
    if ($action === 'history') {
        $reportId = $_GET['report_id'] ?? '';
        if (empty($reportId)) {
            jsonError('የሪፖርት መለያ (report_id) ያስፈልጋል', 400);
        }

        // የሪፖርቱን ክፍል መፈተሽ (አስተዳዳሪ ወይም ቁጥጥር/can_view_all
        // ካልሆነ የሌላ ክፍልን ሪፖርት ማየት አይችልም — 2026-11-26)
        $repCheck = $pdo->prepare("SELECT department_id FROM reports WHERE id = ?");
        $repCheck->execute([$reportId]);
        $repDept = $repCheck->fetchColumn();
        if (!$repDept) {
            jsonError('ሪፖርቱ አልተገኘም', 404);
        }
        if (empty($auth['is_super_admin']) && empty($auth['can_view_all']) && $auth['department_id'] !== $repDept) {
            jsonError('የሌላ ክፍልን መረጃ የማየት ወይም የማሻሻል ፈቃድ የለዎትም (Forbidden).', 403);
        }

        $stmt = $pdo->prepare("SELECT * FROM report_reviews WHERE report_id = ? ORDER BY created_at ASC");
        $stmt->execute([$reportId]);
        jsonResponse($stmt->fetchAll());
    }

    $id = $_GET['id'] ?? null;
    $status = $_GET['status'] ?? null;
    $planId = $_GET['plan_id'] ?? null;

    // ነጠላ ሪፖርት በ ID
    if ($id) {
        $stmt = $pdo->prepare("
            SELECT r.*, d.name AS department_name, d.short_name AS department_short_name, p.main_task AS plan_title
            FROM reports r
            JOIN departments d ON r.department_id = d.id
            LEFT JOIN plans p ON r.plan_id = p.id
            WHERE r.id = ? AND r.is_deleted = 0
              AND (p.id IS NULL OR p.is_deleted = 0)
            LIMIT 1
        ");
        $stmt->execute([$id]);
        $report = $stmt->fetch();
        if (!$report) {
            jsonError('ሪፖርቱ አልተገኘም', 404);
        }

        // አስተዳዳሪ ወይም ቁጥጥር/can_view_all ካልሆነ የሌላ ክፍልን ሪፖርት
        // ማየት አይችልም — 2026-11-26
        if (empty($auth['is_super_admin']) && empty($auth['can_view_all']) && $auth['department_id'] !== $report['department_id']) {
            jsonError('የሌላ ክፍልን መረጃ የማየት ወይም የማሻሻል ፈቃድ የለዎትም (Forbidden).', 403);
        }

        $attStmt = $pdo->prepare("SELECT id, file_name, file_path, file_type, file_size FROM report_attachments WHERE report_id = ?");
        $attStmt->execute([$id]);
        $report['attachments'] = $attStmt->fetchAll();

        jsonResponse($report);
    }

    // 2026-11-28: የተሰረዘ እቅድ ሪፖርት በዝርዝሩ አይታይም — Dashboard ቆጠራው
    // ከሕይወት ያሉ እቅዶች ብቻ ስለሚቆጥር ዝርዝሩም ከቆጠራው ጋር ይጣጣማል።
    $sql = "
        SELECT r.*, d.name AS department_name, d.short_name AS department_short_name, p.main_task AS plan_title
        FROM reports r
        JOIN departments d ON r.department_id = d.id
        LEFT JOIN plans p ON r.plan_id = p.id
        WHERE r.is_deleted = 0
          AND (p.id IS NULL OR p.is_deleted = 0)
    ";
    $params = [];

    // አስተዳዳሪ ወይም ቁጥጥር (can_view_all — ማየት ብቻ) ካልሆነ የራሱን
    // ክፍል ሪፖርቶች ብቻ ያያል — 2026-11-26
    if (empty($auth['is_super_admin']) && empty($auth['can_view_all'])) {
        $filterDept = $_GET['dept'] ?? null;
        if (!empty($filterDept) && $filterDept !== 'all' && $filterDept !== $auth['department_id']) {
            jsonError('የተከለከለ ክንውን! የሌላ ክፍልን ሪፖርቶች የመጠየቅ ፈቃድ የለዎትም (Forbidden).', 403);
        }
        $sql .= " AND r.department_id = ?";
        $params[] = $auth['department_id'];
    } else {
        $filterDept = $_GET['dept'] ?? null;
        if ($filterDept && $filterDept !== 'all' && $filterDept !== 'admin') {
            $sql .= " AND r.department_id = ?";
            $params[] = $filterDept;
        }
    }

    if ($planId) {
        $sql .= " AND r.plan_id = ?";
        $params[] = $planId;
    }

    if ($status && $status !== 'all') {
        $sql .= " AND r.status = ?";
        $params[] = $status;
    }

    // 2026-11-26 (per-occurrence reports): only the report(s) for one
    // exact occurrence date.
    $occurrenceDate = $_GET['occurrence_date'] ?? null;
    if ($occurrenceDate) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $occurrenceDate)) {
            jsonError('የሪፖርት ቀን ትክክል አይደለም — YYYY-MM-DD ቅርጽ ይጠቀሙ', 400);
        }
        $sql .= " AND r.occurrence_date = ?";
        $params[] = $occurrenceDate;
    }

    $sql .= " ORDER BY r.created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $reports = $stmt->fetchAll();

    foreach ($reports as &$rep) {
        $attStmt = $pdo->prepare("SELECT id, file_name, file_path, file_type, file_size FROM report_attachments WHERE report_id = ?");
        $attStmt->execute([$rep['id']]);
        $rep['attachments'] = $attStmt->fetchAll();
    }

    jsonResponse($reports);
}

// 2. ሪፖርት ማቅረብ (POST Report)
if ($method === 'POST' && $action !== 'review') {
    $isMultipart = !empty($_FILES);
    $input = $isMultipart ? $_POST : getJsonInput();

    $reportId = !empty($input['id']) ? $input['id'] : ('rep_' . time() . '_' . rand(100, 999));
    $planId = !empty($input['plan_id']) ? $input['plan_id'] : null;

    // ማንነት እና ክፍል ከ Token ብቻ ይወሰዳሉ (Spoofing መከላከል)
    if (!empty($input['department_id']) && !$auth['is_super_admin'] && $input['department_id'] !== $auth['department_id']) {
        jsonError('የተከለከለ ክንውን! በሌላ ክፍል ስም ሪፖርት ማቅረብ አይችሉም (Forbidden).', 403);
    }
    $deptId = $auth['is_super_admin'] ? ($input['department_id'] ?? $auth['department_id']) : $auth['department_id'];
    $submittedBy = $auth['full_name'] ?? $auth['username'];

    // ነባር ሪፖርት መኖሩን እና ሁኔታውን ማረጋገጥ
    $checkStmt = $pdo->prepare("SELECT department_id, status FROM reports WHERE id = ?");
    $checkStmt->execute([$reportId]);
    $existingReport = $checkStmt->fetch();

    if ($existingReport) {
        // የሌላ ክፍልን ሪፖርት እንዳይተካ ማረጋገጥ
        requireDepartmentOrAdmin($auth, $existingReport['department_id']);

        // የጸደቀ ሪፖርት እንዳይቀየር መከልከል
        if ($existingReport['status'] === 'approved' && !$auth['is_super_admin']) {
            jsonError('የተከለከለ ክንውን! በፅ/ቤት የጸደቀ ሪፖርት ላይ ቀጥታ ማሻሻያ ማድረግ አይቻልም (Forbidden).', 403);
        }
    }

    $title = trim($input['title'] ?? '');
    $activities = trim($input['activities_completed'] ?? ($input['summary'] ?? ($input['description'] ?? '')));
    $progress = (int)($input['progress_percent'] ?? 0);
    $challenges = $input['challenges'] ?? null;
    $solutions = $input['solutions_proposed'] ?? null;
    $budgetSpent = !empty($input['budget_spent']) ? (float)$input['budget_spent'] : 0.00;
    $status = in_array($input['status'] ?? '', ['draft', 'submitted'], true) ? $input['status'] : 'submitted';
    $syncId = $input['sync_id'] ?? ('sync_' . uniqid());

    // 2026-11-26 (per-occurrence reports): the exact date this report
    // belongs to (YYYY-MM-DD). NULL = legacy report without a date.
    $occurrenceDate = null;
    if (!empty($input['occurrence_date']) && is_string($input['occurrence_date'])) {
        $occRaw = trim($input['occurrence_date']);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $occRaw, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $occurrenceDate = $occRaw;
        } else {
            jsonError('የሪፖርት ቀን ትክክል አይደለም — YYYY-MM-DD ቅርጽ ይጠቀሙ', 400);
        }
    }

    if ($planId) {
        $pStmt = $pdo->prepare("SELECT department_id, main_task FROM plans WHERE id = ?");
        $pStmt->execute([$planId]);
        $plan = $pStmt->fetch();
        if ($plan) {
            requireDepartmentOrAdmin($auth, $plan['department_id']);
            if (empty($title)) {
                $title = $plan['main_task'] . ' - ክንውን ሪፖርት';
            }
        }
    }

    if (empty($title)) {
        $title = 'የክንውን ሪፖርት';
    }

    if (empty($activities)) {
        jsonError('የተከናወኑ ተግባራት ዝርዝር ማብራሪያ ያስፈልጋል', 400);
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            INSERT INTO reports (
                id, plan_id, department_id, submitted_by, title, activities_completed,
                progress_percent, challenges, solutions_proposed, budget_spent, status,
                sync_id, occurrence_date, is_deleted
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, 0
            ) ON DUPLICATE KEY UPDATE
                title = VALUES(title),
                activities_completed = VALUES(activities_completed),
                progress_percent = VALUES(progress_percent),
                challenges = VALUES(challenges),
                solutions_proposed = VALUES(solutions_proposed),
                budget_spent = VALUES(budget_spent),
                status = VALUES(status),
                occurrence_date = VALUES(occurrence_date),
                version = version + 1
        ");
        $stmt->execute([
            $reportId, $planId, $deptId, $submittedBy, $title, $activities,
            $progress, $challenges, $solutions, $budgetSpent, $status,
            $syncId, $occurrenceDate
        ]);

        if ($planId) {
            $planStatus = ($progress >= 100) ? 'completed' : 'in_progress';
            $pUpdate = $pdo->prepare("UPDATE plans SET progress_percent = ?, status = ?, version = version + 1 WHERE id = ?");
            $pUpdate->execute([$progress, $planStatus, $planId]);
        }

        // ደህንነቱ የተጠበቀ የፋይል ሰቀላ ማስተናገድ (Secure Attachment Upload)
        $uploadDir = __DIR__ . '/uploads/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $allowedExtensions = ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx', 'xls', 'xlsx'];
        $allowedMimeTypes = [
            'image/jpeg', 'image/png', 'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        ];
        // 2026-11-26: all attachments in this request together (single +
        // multi) must stay within 20MB in total.
        $attachedBytesTotal = 0;

        // 1. Multipart ሰቀላ
        if (!empty($_FILES['attachment'])) {
            $file = $_FILES['attachment'];
            if ($file['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_file($finfo, $file['tmp_name']);
                finfo_close($finfo);

                if (!in_array($ext, $allowedExtensions, true) || !in_array($mime, $allowedMimeTypes, true)) {
                    $pdo->rollBack();
                    jsonError('የተከለከለ የፋይል አይነት! የተፈቀዱት፦ JPG, PNG, PDF, DOCX, XLSX ብቻ ናቸው።', 400);
                }

                if ($file['size'] > 20971520) {
                    $pdo->rollBack();
                    jsonError('የፋይል መጠኑ ከ 20MB መብለጥ የለበትም።', 400);
                }

                $safeName = 'att_' . hash('sha256', uniqid() . microtime()) . '.' . $ext;
                $relPath = 'api/uploads/' . $safeName;
                // 2026-11-26: bytes are read from the upload and stored in
                // the DB (file_data) — never gated on a disk write. On the
                // Render container api/uploads is not writable, so the old
                // move_uploaded_file() gate silently dropped every file.
                $fileData = file_get_contents($file['tmp_name']);
                if ($fileData === false) {
                    $pdo->rollBack();
                    jsonError('የፋይሉን ይዘት ማንበብ አልተቻለም', 500);
                }
                $attId = 'att_' . uniqid();
                $attStmt = $pdo->prepare("INSERT INTO report_attachments (id, report_id, file_name, file_path, file_type, file_size, file_data) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $attStmt->execute([$attId, $reportId, htmlspecialchars($file['name'], ENT_QUOTES, 'UTF-8'), $relPath, $mime, $file['size'], $fileData]);
                $attachedBytesTotal += (int)$file['size'];
            }
        }

        // 2. Base64 ሰቀላ
        if (!empty($input['attachment_base64']) && !empty($input['attachment_name'])) {
            $origName = $input['attachment_name'];
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            if (!in_array($ext, $allowedExtensions, true)) {
                $pdo->rollBack();
                jsonError('የተከለከለ የፋይል ቅጥያ! የተፈቀዱት፦ JPG, PNG, PDF, DOCX, XLSX ብቻ ናቸው።', 400);
            }

            $base64Data = $input['attachment_base64'];
            if (str_contains($base64Data, ',')) {
                $base64Data = explode(',', $base64Data)[1];
            }
            $fileData = base64_decode($base64Data);

            if ($fileData !== false) {
                if (strlen($fileData) > 20971520) {
                    $pdo->rollBack();
                    jsonError('የፋይል መጠኑ ከ 20MB መብለጥ የለበትም።', 400);
                }

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_buffer($finfo, $fileData);
                finfo_close($finfo);

                if (!in_array($mime, $allowedMimeTypes, true)) {
                    $pdo->rollBack();
                    jsonError('የተከለከለ የፋይል ይዘት (MIME type mismatch)!', 400);
                }

                $safeName = 'att_' . hash('sha256', uniqid() . microtime()) . '.' . $ext;
                $relPath = 'api/uploads/' . $safeName;
                // 2026-11-26: store the bytes in the DB (file_data) — never
                // gated on a disk write (see the multipart path above).
                $attId = 'att_' . uniqid();
                $attStmt = $pdo->prepare("INSERT INTO report_attachments (id, report_id, file_name, file_path, file_type, file_size, file_data) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $attStmt->execute([$attId, $reportId, htmlspecialchars($origName, ENT_QUOTES, 'UTF-8'), $relPath, $mime, strlen($fileData), $fileData]);
                $attachedBytesTotal += strlen($fileData);
            }
        }

        // 3. ብዙ አባሪዎች (Multi-attachments — 2026-11-26): the app sends an
        // `attachments` array of {name, mime, data (base64)}. Each file
        // is stored in report_attachments like the single-attachment
        // paths above. Per-file limit 10MB, total limit 20MB (counting
        // any single attachment stored above in this same request).
        if (!empty($input['attachments']) && is_array($input['attachments'])) {
            foreach ($input['attachments'] as $att) {
                $origName = trim($att['name'] ?? '');
                if ($origName === '' || empty($att['data'])) {
                    continue;
                }
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

                if (!in_array($ext, $allowedExtensions, true)) {
                    $pdo->rollBack();
                    jsonError('የተከለከለ የፋይል ቅጥያ፦ ' . $origName . '። የተፈቀዱት፦ JPG, PNG, PDF, DOC, DOCX, XLS, XLSX ብቻ ናቸው።', 400);
                }

                $base64Data = $att['data'];
                if (str_contains($base64Data, ',')) {
                    $base64Data = explode(',', $base64Data)[1];
                }
                $fileData = base64_decode($base64Data, true);

                if ($fileData === false) {
                    $pdo->rollBack();
                    jsonError('የፋይል መረጃውን ማንበብ አልተቻለም፦ ' . $origName, 400);
                }

                $fileSize = strlen($fileData);
                if ($fileSize > 10485760) {
                    $pdo->rollBack();
                    jsonError('የፋይል መጠኑ ከ 10MB መብለጥ የለበትም፦ ' . $origName, 400);
                }
                if ($attachedBytesTotal + $fileSize > 20971520) {
                    $pdo->rollBack();
                    jsonError('የአባሪዎች ጠቅላላ መጠን ከ 20MB መብለጥ የለበትም። እባክዎ አንዳንድ ፋይሎችን ያስወግዱ።', 400);
                }

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_buffer($finfo, $fileData);
                finfo_close($finfo);

                if (!in_array($mime, $allowedMimeTypes, true)) {
                    $pdo->rollBack();
                    jsonError('የተከለከለ የፋይል ይዘት (MIME type mismatch)፦ ' . $origName, 400);
                }

                $safeName = 'att_' . hash('sha256', uniqid() . microtime()) . '.' . $ext;
                $relPath = 'api/uploads/' . $safeName;
                // 2026-11-26: store the bytes in the DB (file_data) — never
                // gated on a disk write (see the multipart path above).
                $attId = 'att_' . uniqid();
                $attStmt = $pdo->prepare("INSERT INTO report_attachments (id, report_id, file_name, file_path, file_type, file_size, file_data) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $attStmt->execute([$attId, $reportId, htmlspecialchars($origName, ENT_QUOTES, 'UTF-8'), $relPath, $mime, $fileSize, $fileData]);
                $attachedBytesTotal += $fileSize;
            }
        }

        $revStmt = $pdo->prepare("INSERT INTO report_reviews (report_id, reviewer_name, reviewer_role, action, comment) VALUES (?, ?, ?, 'submitted', ?)");
        $revStmt->execute([$reportId, $submittedBy, $auth['role_title'] ?? 'የክፍል ኃላፊ', 'ሪፖርቱ ለፅ/ቤት ገብቷል']);

        if ($status === 'submitted') {
            $notifId = 'notif_' . uniqid();
            $notifStmt = $pdo->prepare("INSERT INTO notifications (id, department_id, title, message, type, target_id) VALUES (?, 'admin', ?, ?, 'report_submitted', ?)");
            $notifStmt->execute([$notifId, "አዲስ ሪፖርት ገብቷል፦ $title", "ከ$submittedBy ($deptId) አዲስ ክንውን ሪፖርት ለግምገማ ቀርቧል።", $reportId]);
        }

        $pdo->commit();
        logAudit($pdo, 'submit_report', 'reports', $reportId, $auth['user_id'], $deptId, ['title' => $title, 'status' => $status]);

        jsonResponse([
            'message' => ($status === 'draft') ? 'ሪፖርቱ በረቂቅነት ተቀምጧል' : 'ሪፖርቱ በተሳካ ሁኔታ ለፅ/ቤት ገብቷል!',
            'id' => $reportId,
            'status' => $status
        ], 201);
    } catch (\Exception $e) {
        $pdo->rollBack();
        jsonError('ሪፖርቱን ማስገባት አልተቻለም፡ ' . $e->getMessage(), 500);
    }
}

// 3. የፅ/ቤት ግምገማ (Review: Approve, Revision, Reject — ፅ/ቤት ብቻ!)
if ($method === 'POST' && $action === 'review') {
    requireSuperAdmin($auth); // ፅ/ቤት ካልሆነ በስተቀር ማንም መገምገም አይችልም!

    $input = getJsonInput();
    $reportId = $input['report_id'] ?? ($input['id'] ?? '');
    $reviewAction = $input['action'] ?? ($input['status'] ?? '');
    $comment = trim($input['comment'] ?? ($input['review_comments'] ?? ($input['feedback'] ?? '')));

    // ገምጋሚው ከ Token ብቻ ይወሰዳል
    $reviewerName = $auth['full_name'] ?? 'የፅ/ቤት ዋና ጸሐፊ';
    $reviewerRole = 'የፅ/ቤት ዋና ጸሐፊ';

    if (empty($reportId) || empty($reviewAction)) {
        jsonError('የሪፖርት መለያ (report_id) እና የግምገማ ውሳኔ (action) ያስፈልጋል', 400);
    }

    $validActions = ['approved', 'revision_requested', 'rejected', 'under_review'];
    if (!in_array($reviewAction, $validActions, true)) {
        jsonError('ትክክለኛ ያልሆነ የግምገማ ውሳኔ', 400);
    }

    if ($reviewAction === 'revision_requested' && empty($comment)) {
        jsonError('ለማሻሻያ ጥያቄ የማብራሪያ አስተያየት (comment) መስጠት ግዴታ ነው', 400);
    }

    $pdo->beginTransaction();
    try {
        $now = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("
            UPDATE reports SET
                status = ?, office_feedback = ?, reviewed_by = ?, reviewed_at = ?, version = version + 1
            WHERE id = ?
        ");
        $stmt->execute([$reviewAction, $comment, $reviewerName, $now, $reportId]);

        $revStmt = $pdo->prepare("INSERT INTO report_reviews (report_id, reviewer_name, reviewer_role, action, comment) VALUES (?, ?, ?, ?, ?)");
        $revStmt->execute([$reportId, $reviewerName, $reviewerRole, $reviewAction, $comment]);

        $repStmt = $pdo->prepare("SELECT department_id, title FROM reports WHERE id = ?");
        $repStmt->execute([$reportId]);
        $repInfo = $repStmt->fetch();

        if ($repInfo) {
            $targetDept = $repInfo['department_id'];
            $repTitle = $repInfo['title'];

            $notifType = ($reviewAction === 'approved') ? 'report_approved' : 'revision_requested';
            $notifTitle = ($reviewAction === 'approved') ? "ሪፖርትዎ ጸድቋል! 🕊️" : "የሪፖርት ማሻሻያ ተጠይቋል ⚠️";
            $notifMsg = "ፅ/ቤት «$repTitle» በሚለው ሪፖርትዎ ላይ የሚከተለውን ውሳኔ ሰጥቷል፦ " . ($comment ?: $reviewAction);

            $notifId = 'notif_' . uniqid();
            $notifStmt = $pdo->prepare("INSERT INTO notifications (id, department_id, title, message, type, target_id) VALUES (?, ?, ?, ?, ?, ?)");
            $notifStmt->execute([$notifId, $targetDept, $notifTitle, $notifMsg, $notifType, $reportId]);
        }

        $pdo->commit();
        logAudit($pdo, 'review_report', 'reports', $reportId, $auth['user_id'], 'admin', [
            'action' => $reviewAction,
            'comment' => $comment
        ]);

        jsonResponse([
            'message' => "የሪፖርቱ ግምገማ በተሳካ ሁኔታ ተመዝግቧል ($reviewAction)",
            'report_id' => $reportId,
            'status' => $reviewAction
        ]);
    } catch (\Exception $e) {
        $pdo->rollBack();
        jsonError('ግምገማውን መመዝገብ አልተቻለም፡ ' . $e->getMessage(), 500);
    }
}

// 4. ሪፖርት መሰረዝ (DELETE Report — ፅ/ቤት ብቻ፤ soft delete)
// Audit fix 2026-11-25: there was no way to remove a report at all
// (the live test report could only be deleted straight from the DB).
// 2026-11-28: deleting a report also rolls the plan back — POST sets
// the plan's progress_percent + status on submit, so without a rollback
// the plan would keep the deleted report's values forever (progress
// and the Dashboard count would never come down).
if ($method === 'DELETE') {
    requireSuperAdmin($auth);
    $id = $_GET['id'] ?? (getJsonInput()['id'] ?? null);

    if (empty($id)) {
        jsonError('የሪፖርት መለያ (id) ያስፈልጋል', 400);
    }

    // የሪፖርቱን እቅድ + እድገት ከመሰረዙ በፊት ማግኘት — ከተሰረዘ በኋላ
    // መልሰን ማግኘት አንችልም (is_deleted = 1 ስለሚሆን)።
    $repStmt = $pdo->prepare("SELECT plan_id, progress_percent FROM reports WHERE id = ? AND is_deleted = 0 LIMIT 1");
    $repStmt->execute([$id]);
    $rep = $repStmt->fetch();

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("UPDATE reports SET is_deleted = 1, version = version + 1 WHERE id = ?");
        $stmt->execute([$id]);

        // Safe rollback: እቅዱን መልስ የሚደረገው እቅዱ አሁን ያለው እድገት
        // ከተሰረዘው ሪፖርት እድገት ጋር ሲጣጣም ብቻ ነው — ሪፖርቱ ከገባ በኋላ
        // እቅዱ እድገት ከተቀየረ እቅዱን አንነካም (የአዲሱን ለውጥ እንጠብቃለን)።
        if ($rep && !empty($rep['plan_id'])) {
            $planId = $rep['plan_id'];
            $planStmt = $pdo->prepare("SELECT progress_percent FROM plans WHERE id = ? LIMIT 1");
            $planStmt->execute([$planId]);
            $planProgress = $planStmt->fetchColumn();
            if ($planProgress !== false && (int)$planProgress === (int)$rep['progress_percent']) {
                // የቀረው አዲሱ ሪፖርት (ካለ) እቅዱን ይወስናል።
                $lastStmt = $pdo->prepare("SELECT progress_percent FROM reports WHERE plan_id = ? AND is_deleted = 0 ORDER BY created_at DESC, updated_at DESC LIMIT 1");
                $lastStmt->execute([$planId]);
                $lastProgress = $lastStmt->fetchColumn();
                if ($lastProgress === false) {
                    $newProgress = 0;
                    $newStatus = 'pending';
                } else {
                    $newProgress = (int)$lastProgress;
                    $newStatus = $newProgress >= 100 ? 'completed' : ($newProgress > 0 ? 'in_progress' : 'pending');
                }
                $pUpdate = $pdo->prepare("UPDATE plans SET progress_percent = ?, status = ?, version = version + 1 WHERE id = ?");
                $pUpdate->execute([$newProgress, $newStatus, $planId]);
            }
        }

        $pdo->commit();
    } catch (\Exception $e) {
        $pdo->rollBack();
        error_log('reports.php DELETE rollback failed: ' . $e->getMessage());
        jsonError('ሪፖርቱን መሰረዝ አልተቻለም', 500);
    }

    logAudit($pdo, 'delete_report', 'reports', $id, $auth['user_id'], $auth['department_id']);
    jsonResponse(['message' => 'ሪፖርቱ በተሳካ ሁኔታ ተሰርዟል', 'id' => $id]);
}

jsonError('ያልተፈቀደ ጥያቄ ወይም ዘዴ', 405);
