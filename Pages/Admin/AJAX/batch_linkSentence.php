<?php

declare(strict_types=1);

/**
 * AJAX: replace `junction_card_sentence` with the links the link-sentence page validated and staged
 * in the session.
 *
 *   1. POST only + admin + CSRF.
 *   2. Validate the whole staged import and the backup file BEFORE touching the database.
 *   3. Move the backup file into place, then ONE transaction: DELETE + INSERT + verify counts +
 *      verify every link points at an existing card and sentence + data_backup bookkeeping.
 *      Any failure => rollback and the backup file goes back to temp/. Old data intact.
 *   4. Delete rotated-out backup files only after a successful COMMIT.
 */
session_start();
ini_set('memory_limit', '256M');   // the staged import (26k+ rows) is held in memory, as in SentenceImport pages
set_time_limit(300);
require_once __DIR__ . '/../Components/ImportGuard.php';
include __DIR__ . '/../../../SQL_Queries/connection.php';

const BACKUP_KEEP = 7;   // same rotation as before: keep the 7 most recent card_sentence backups

$adminId = guard_ajax_admin_post($con);

/* ---- 2. validate everything first ---- */
$valid = $_SESSION['validLinks'] ?? null;
if (!is_array($valid) || count($valid) === 0) {
    import_fail(422, 'There is no validated link import pending, so nothing was changed. Upload the file again.');
}

$file = $_SESSION['filePath'] ?? null;
if (!is_string($file) || preg_match('/^CRG_backup_junction_\d{6}_\d{4}_[A-Za-z0-9_-]{1,64}\.xlsx?$/', $file) !== 1) {
    import_fail(422, 'The uploaded file reference is missing or invalid, so nothing was changed. Upload the file again.');
}

$backupDir = __DIR__ . '/../../../../Backup/card_sentence';   // same folder the old code used
$tempFile  = $backupDir . '/temp/' . $file;
$finalFile = $backupDir . '/' . $file;
if (!is_file($tempFile)) {
    import_fail(422, 'The uploaded backup file has expired, so nothing was changed. Upload the file again.');
}

try {
    $rows = [];
    $seen = [];
    foreach ($valid as $v) {
        if (!is_array($v)) {
            throw new ImportAbort('The import data is malformed. Nothing was changed.');
        }
        $cardId   = import_int($v['cardID'] ?? null);
        $priority = import_int($v['priority'] ?? null);
        $code     = import_text($v['sentenceCode'] ?? null, 255);
        if ($cardId === null || $cardId < 1) {
            throw new ImportAbort('A link has an invalid card ID. Nothing was changed.');
        }
        if ($code === '') {
            throw new ImportAbort("A link for card $cardId has an empty sentence code. Nothing was changed.");
        }
        if ($priority === null) {
            throw new ImportAbort("The link for card $cardId has an invalid priority. Nothing was changed.");
        }
        // primary key is (card_id, sentence_code) with a case-insensitive collation
        $key = $cardId . '|' . mb_strtolower(rtrim($code));
        if (isset($seen[$key])) {
            throw new ImportAbort("The link card $cardId / sentence " . $code . ' appears more than once. Nothing was changed.');
        }
        $seen[$key] = true;
        $rows[] = [$cardId, $code, $priority];
    }
} catch (ImportAbort $e) {
    import_fail($e->httpStatus(), $e->getMessage());
}

$expected   = count($rows);
$totalInXls = count(is_array($_SESSION['allLinks'] ?? null) ? $_SESSION['allLinks'] : []);
$skipped    = count(is_array($_SESSION['invalidLinks'] ?? null) ? $_SESSION['invalidLinks'] : []);

/* ---- 3. atomic replacement ---- */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$before = (int) $con->query('SELECT COUNT(*) FROM junction_card_sentence')->fetch_row()[0];
import_require_confirmation_for_shrink($before, max(0, $before - $expected), 'card-sentence links');

import_log('started', ['admin' => $adminId, 'table' => 'junction_card_sentence', 'rows_before' => $before, 'rows_expected' => $expected, 'file' => $file]);

// keep the backup safe first; it is moved back if the database work fails
if (!rename($tempFile, $finalFile)) {
    import_fail(500, 'Could not store the backup file, so nothing was changed.');
}

$oldFiles = [];
$con->begin_transaction();
try {
    $con->query('DELETE FROM junction_card_sentence');

    $inserted = import_bulk_insert($con, 'junction_card_sentence', ['card_id', 'sentence_code', 'priority'], 'isi', $rows);
    $after    = (int) $con->query('SELECT COUNT(*) FROM junction_card_sentence')->fetch_row()[0];
    if ($inserted !== $expected || $after !== $expected) {
        throw new RuntimeException("expected $expected rows, inserted $inserted, table has $after");
    }

    // the page checked this at upload time; check again because the data may have changed since
    $orphans = (int) $con->query(
        'SELECT COUNT(*) FROM junction_card_sentence j
         LEFT JOIN cards c ON c.card_id = j.card_id
         LEFT JOIN example_sentence s ON s.sentence_code = j.sentence_code
         WHERE c.card_id IS NULL OR s.sentence_code IS NULL'
    )->fetch_row()[0];
    if ($orphans > 0) {
        throw new ImportAbort("$orphans link(s) point to a card or sentence that no longer exists. Nothing was changed.");
    }

    // backup bookkeeping inside the same transaction
    $con->query("UPDATE data_backup SET is_current_version = 0 WHERE import_type = 'card_sentence'");
    $old = $con->query(
        "SELECT import_batch_id, import_batch_name FROM data_backup
         WHERE import_type = 'card_sentence' ORDER BY imported_at ASC"
    )->fetch_all(MYSQLI_ASSOC);
    $excess = count($old) - (BACKUP_KEEP - 1);               // leave room for the new row
    if ($excess > 0) {
        $del = $con->prepare('DELETE FROM data_backup WHERE import_batch_id = ?');
        foreach (array_slice($old, 0, $excess) as $o) {
            $del->bind_param('s', $o['import_batch_id']);
            $del->execute();
            $oldFiles[] = basename((string) $o['import_batch_name']);
        }
        $del->close();
    }
    $ins = $con->prepare(
        "INSERT INTO data_backup (import_type, import_batch_name, total_records, successful_import,
                                  skipped_import, imported_by, is_current_version)
         VALUES ('card_sentence', ?, ?, ?, ?, ?, 1)"
    );
    $ins->bind_param('siiis', $file, $totalInXls, $inserted, $skipped, $adminId);
    $ins->execute();
    $ins->close();

    $con->commit();
} catch (Throwable $e) {
    try {
        $con->rollback();
    } catch (Throwable) {
    }
    @rename($finalFile, $tempFile);                           // so the import can be retried
    import_log('rolled_back', ['admin' => $adminId, 'table' => 'junction_card_sentence', 'rows_before' => $before, 'error' => $e->getMessage()]);
    if ($e instanceof ImportAbort) {
        import_fail($e->httpStatus(), $e->getMessage());
    }
    import_fail(500, 'The import failed and was rolled back. The existing links were not changed.');
}
import_log('committed', ['admin' => $adminId, 'table' => 'junction_card_sentence', 'rows_before' => $before, 'rows_after' => $after, 'file' => $file]);

/* ---- 4. success: housekeeping only after COMMIT ---- */
foreach ($oldFiles as $name) {
    if ($name !== '' && $name !== $file) {
        @unlink($backupDir . '/' . $name);
    }
}
foreach (glob($backupDir . '/temp/*') ?: [] as $leftover) {
    if (is_file($leftover)) {
        @unlink($leftover);
    }
}

$invalid = is_array($_SESSION['invalidLinks'] ?? null) ? $_SESSION['invalidLinks'] : [];
unset($_SESSION['allLinks'], $_SESSION['validLinks'], $_SESSION['invalidLinks'], $_SESSION['filePath'], $_SESSION['cardCache'], $_SESSION['sentenceCache']);

header('Content-Type: text/html; charset=utf-8');
?>
<table id="valid">
    <caption style="background-color: green;">Cards Successfully Uploaded</caption>
    <tr>
        <th>Card ID</th>
        <th>Sentence Code</th>
        <th>Priority</th>
    </tr>
    <?php
    $links = $con->query('SELECT * FROM junction_card_sentence');
    while ($link = $links->fetch_assoc()) {
        echo '<tr>';
        echo '<td>' . import_h($link['card_id']) . '</td>';
        echo '<td>' . import_h($link['sentence_code']) . '</td>';
        echo '<td>' . import_h($link['priority']) . '</td>';
        echo '</tr>';
    }
    ?>
</table>

<table>
    <caption style="background-color: red;">Invalid Links</caption>
    <tr>
        <th>Card ID</th>
        <th>Sentence Code</th>
        <th>Priority</th>
        <th>Reason</th>
    </tr>
    <?php
    foreach ($invalid as $l) {
        echo '<tr>';
        echo '<td>' . import_h($l['cardID'] ?? '') . '</td>';
        echo '<td>' . import_h($l['sentenceCode'] ?? '') . '</td>';
        echo '<td>' . import_h($l['priority'] ?? '') . '</td>';
        // "reason" is HTML (<p>…</p>) generated by the link-sentence page itself, not copied from the Excel file
        echo '<td>' . ($l['reason'] ?? '') . '</td>';
        echo '</tr>';
    }
    ?>
</table>