<?php

declare(strict_types=1);

/**
 * Shared guards and helpers for the bulk-import endpoints.
 *
 * Location: Pages/Admin/Components/ImportGuard.php
 * Uses the same session keys as SentenceImport.php ($_SESSION['user_id'], $_SESSION['csrf'],
 * users.role = 1 for admins), so one CSRF token works across all admin pages.
 *
 * Callers must have called session_start() and included connection.php first.
 */

/** An error whose message is safe to show to the admin. */
final class ImportAbort extends RuntimeException
{
    public function __construct(string $message, private int $httpStatus = 422)
    {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}

/* ------------------------------------------------------------------ logging / responses */

/** One JSON line per event in the PHP error log (app-error.log): who, from where, what happened. */
function import_log(string $event, array $ctx = []): void
{
    $base = [
        'event'  => $event,
        'ip'     => $_SERVER['REMOTE_ADDR'] ?? '',
        'script' => basename($_SERVER['SCRIPT_NAME'] ?? ''),
    ];
    error_log('[crg-import] ' . json_encode($base + $ctx, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** Plain-text error with a truthful HTTP status. Never returns. */
function import_fail(int $status, string $message): never
{
    import_log('rejected', ['status' => $status, 'message' => $message, 'admin' => $_SESSION['user_id'] ?? null]);
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

function import_h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ------------------------------------------------------------------ authentication */

function guard_csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}

/** Admin's user id from the trusted server-side session, or null. Never reads cookies. */
function guard_admin_id(mysqli $con): ?string
{
    $uid = (string) ($_SESSION['user_id'] ?? '');
    if ($uid === '') {
        return null;
    }
    $stmt = $con->prepare('SELECT role FROM users WHERE user_id = ?');
    $stmt->bind_param('s', $uid);
    $stmt->execute();
    $role = $stmt->get_result()->fetch_assoc()['role'] ?? null;
    $stmt->close();
    return ((int) $role === 1) ? $uid : null;
}

/** For HTML pages: redirect non-admins AND STOP (the old pages redirected but kept running). */
function guard_page_admin(mysqli $con, string $loginUrl = '../Login'): string
{
    $uid = guard_admin_id($con);
    if ($uid === null) {
        header('Location: ' . $loginUrl);
        exit;
    }
    return $uid;
}

/** True if the Origin (or, failing that, Referer) of this request is this site. Fails closed. */
function guard_same_origin(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $key) {
        $value = (string) ($_SERVER[$key] ?? '');
        if ($value === '') {
            continue;
        }
        $u = parse_url($value);
        if (!is_array($u) || empty($u['host'])) {
            return false;
        }
        $h = strtolower($u['host']) . (isset($u['port']) ? ':' . $u['port'] : '');
        return $host !== '' && hash_equals($host, $h);
    }
    return false;
}

/**
 * For AJAX endpoints that change data: POST only, admin only, valid CSRF token.
 * Runs BEFORE any upload is read, any transaction is started or any SQL is issued.
 */
function guard_ajax_admin_post(mysqli $con): string
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        import_fail(405, 'Method not allowed.');
    }
    $uid = guard_admin_id($con);
    if ($uid === null) {
        import_fail(403, 'Forbidden.');
    }
    $token = (string) ($_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if (!isset($_SESSION['csrf']) || !hash_equals((string) $_SESSION['csrf'], $token)) {
        import_fail(403, 'Invalid or missing security token. Reload the page and try again.');
    }
    return $uid;
}

/* ------------------------------------------------------------------ validation helpers */

/** Strict integer (int(11) range). Accepts 5, 5.0, "5", " 5 "; rejects 5.5, "abc", null. */
function import_int(mixed $v): ?int
{
    if (is_int($v)) {
        $i = $v;
    } elseif (is_float($v) && is_finite($v) && floor($v) === $v) {
        $i = (int) $v;
    } elseif (is_string($v) && preg_match('/^\s*-?\d{1,10}\s*$/', $v) === 1) {
        $i = (int) trim($v);
    } else {
        return null;
    }
    return ($i >= -2147483648 && $i <= 2147483647) ? $i : null;
}

/** Cell value as string (null => ''), rejecting arrays/objects and oversized values. */
function import_text(mixed $v, int $maxBytes = 65535): string
{
    if ($v === null) {
        return '';
    }
    if (!is_scalar($v)) {
        throw new ImportAbort('The import data is malformed. Nothing was changed.');
    }
    $s = (string) $v;
    if (strlen($s) > $maxBytes) {
        throw new ImportAbort('A value in the import file is too long. Nothing was changed.');
    }
    return $s;
}

/* ------------------------------------------------------------------ safe insert */

/**
 * Multi-row prepared INSERT in batches. Table and column names must be hard-coded by the caller
 * (never user input). Throws on any failure (mysqli strict mode); returns the number of inserted rows.
 *
 * @param list<string>     $cols
 * @param string           $types one bind type per column, e.g. 'ississss'
 * @param list<list<mixed>> $rows
 * @param string           $suffix optional SQL appended to each statement, e.g. ' ON DUPLICATE KEY UPDATE ...'
 *                                 (hard-coded by the caller). With an upsert the return value is MySQL's
 *                                 affected-rows (1 per insert, 2 per changed row), not a row count.
 */
function import_bulk_insert(mysqli $con, string $table, array $cols, string $types, array $rows, int $batch = 100, string $suffix = ''): int
{
    $rowSql   = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $head     = "INSERT INTO `$table` (`" . implode('`,`', $cols) . '`) VALUES ';
    $prepared = [];
    $total    = 0;

    foreach (array_chunk($rows, $batch) as $chunk) {
        $size = count($chunk);
        $stmt = $prepared[$size] ??= $con->prepare($head . implode(',', array_fill(0, $size, $rowSql)) . $suffix);
        $flat = [];
        foreach ($chunk as $r) {
            foreach ($r as $v) {
                $flat[] = $v;
            }
        }
        $stmt->bind_param(str_repeat($types, $size), ...$flat);
        $stmt->execute();
        $total += $stmt->affected_rows;
    }
    foreach ($prepared as $s) {
        $s->close();
    }
    return $total;
}

/**
 * Stops (HTTP 409) an import that would remove more than 10% of the existing rows, unless the admin
 * confirmed it (the page's JS resends the request with confirm_removal=1 after a confirm() dialog).
 * Catches the classic mistake of uploading an incomplete file over the full dataset.
 * Call it BEFORE anything is changed or moved.
 */
function import_require_confirmation_for_shrink(int $existing, int $removed, string $what): void
{
    if ($removed < 50 || $removed * 10 <= $existing) {
        return;   // small changes pass without a prompt
    }
    if (($_POST['confirm_removal'] ?? '') === '1') {
        import_log('removal_confirmed', ['what' => $what, 'existing' => $existing, 'removed' => $removed, 'admin' => $_SESSION['user_id'] ?? null]);
        return;
    }
    $pct = (int) round(100 * $removed / max(1, $existing));
    import_fail(409, "This import would remove $removed of $existing $what ($pct%). "
        . 'That usually means the file is incomplete. Nothing has been changed yet.');
}
