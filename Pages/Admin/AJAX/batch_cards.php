<?php

declare(strict_types=1);

/**
 * AJAX: replace the `cards` table with the rows addCards.php validated and staged in the session.
 *
 * Order of operations (nothing touches the database until step 2 is finished):
 *   1. POST only + admin + CSRF.
 *   2. Validate the whole staged import in memory. Missing / empty / malformed => reject, DB untouched.
 *   3. One transaction: UPSERT every card in the file, then delete only the cards that are no longer in
 *      the file, then verify. Any failure => rollback, old data intact.
 *
 * Why not DELETE FROM cards + INSERT: card_swipe_progress.card_id has ON DELETE CASCADE, so deleting
 * every card erased every user's swipe progress on EVERY import. Existing cards are now updated in
 * place (their progress and sentence_count are kept); only cards removed from the file are deleted.
 *   4. Report success only after a successful COMMIT.
 */
session_start();
ini_set('memory_limit', '256M');   // the staged import (26k+ rows) is held in memory, as in SentenceImport pages
set_time_limit(300);
require_once __DIR__ . '/../Components/ImportGuard.php';
include __DIR__ . '/../../../SQL_Queries/connection.php';

$adminId = guard_ajax_admin_post($con);

/* ---- 2. validate everything first ---- */
$valid = $_SESSION['validCards'] ?? null;
if (!is_array($valid) || count($valid) === 0) {
    import_fail(422, 'There is no validated card import pending, so nothing was changed. Upload the file again.');
}

try {
    $rows = [];
    $seen = [];
    foreach ($valid as $v) {
        if (!is_array($v)) {
            throw new ImportAbort('The import data is malformed. Nothing was changed.');
        }
        $id       = import_int($v['cardID'] ?? null);
        $priority = import_int($v['priority'] ?? null);
        if ($id === null || $id < 1) {
            throw new ImportAbort('A card has an invalid ID. Nothing was changed.');
        }
        if ($priority === null) {
            throw new ImportAbort("Card $id has an invalid priority. Nothing was changed.");
        }
        if (isset($seen[$id])) {
            throw new ImportAbort("Card ID $id appears more than once. Nothing was changed.");
        }
        $seen[$id] = true;
        $rows[] = [
            $id,
            import_text($v['traditional'] ?? null),
            import_text($v['simplified'] ?? null),
            $priority,
            import_text($v['pinyin'] ?? null),
            import_text($v['class'] ?? null),
            import_text($v['english'] ?? null),
            import_text($v['indo'] ?? null),
        ];
    }
} catch (ImportAbort $e) {
    import_fail($e->httpStatus(), $e->getMessage());
}

/* ---- 3. atomic update ---- */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);   // every mysqli error becomes an exception

$expected = count($rows);
$before   = (int) $con->query('SELECT COUNT(*) FROM cards')->fetch_row()[0];
// read-only look at how many existing cards are missing from the file; asks for confirmation if it is a lot
$willRemove = 0;
$res = $con->query('SELECT card_id FROM cards');
while ($r = $res->fetch_row()) {
    if (!isset($seen[(int) $r[0]])) {
        $willRemove++;
    }
}
$res->free();
import_require_confirmation_for_shrink($before, $willRemove, 'cards');

import_log('started', ['admin' => $adminId, 'table' => 'cards', 'rows_before' => $before, 'rows_expected' => $expected]);

$con->begin_transaction();
try {
    // 1) insert new cards, update existing ones in place (no delete => no cascade for them)
    import_bulk_insert(
        $con,
        'cards',
        ['card_id', 'chinese_tc', 'chinese_sc', 'priority', 'pinyin', 'word_class', 'meaning_eng', 'meaning_ina'],
        'ississss',
        $rows,
        100,
        ' ON DUPLICATE KEY UPDATE chinese_tc = VALUES(chinese_tc), chinese_sc = VALUES(chinese_sc),'
            . ' priority = VALUES(priority), pinyin = VALUES(pinyin), word_class = VALUES(word_class),'
            . ' meaning_eng = VALUES(meaning_eng), meaning_ina = VALUES(meaning_ina)'
    );

    // 2) delete only the cards that are not in the file any more (their progress rows cascade, correctly)
    $stale = [];
    $res   = $con->query('SELECT card_id FROM cards');
    while ($r = $res->fetch_row()) {
        if (!isset($seen[(int) $r[0]])) {
            $stale[] = (int) $r[0];
        }
    }
    $res->free();
    foreach (array_chunk($stale, 500) as $chunk) {
        $del = $con->prepare('DELETE FROM cards WHERE card_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $del->bind_param(str_repeat('i', count($chunk)), ...$chunk);
        $del->execute();
        $del->close();
    }

    // 3) the table must now be exactly the file
    $after = (int) $con->query('SELECT COUNT(*) FROM cards')->fetch_row()[0];
    if ($after !== $expected) {
        throw new RuntimeException("expected $expected rows, table has $after");
    }
    $con->commit();
} catch (Throwable $e) {
    try {
        $con->rollback();
    } catch (Throwable) {
    }
    import_log('rolled_back', ['admin' => $adminId, 'table' => 'cards', 'rows_before' => $before, 'error' => $e->getMessage()]);
    import_fail(500, 'The import failed and was rolled back. The existing cards were not changed.');
}
import_log('committed', ['admin' => $adminId, 'table' => 'cards', 'rows_before' => $before, 'rows_after' => $after, 'removed' => count($stale)]);

/* ---- 4. success: only now clear the staged data and render the result ---- */
$invalid = is_array($_SESSION['invalidCards'] ?? null) ? $_SESSION['invalidCards'] : [];
unset($_SESSION['allCards'], $_SESSION['validCards'], $_SESSION['invalidCards'], $_SESSION['filePath']);

header('Content-Type: text/html; charset=utf-8');
?>
<table id="valid">
    <caption style="background-color: green;">Cards Successfully Uploaded</caption>
    <tr>
        <th>ID</th>
        <th>Traditional</th>
        <th>Simplified</th>
        <th>Priority</th>
        <th>Pinyin</th>
        <th>Word Class</th>
        <th>English</th>
        <th>Indo</th>
        <th>Sentence Count</th>
    </tr>
    <?php
    $cards = $con->query('SELECT * FROM cards');
    while ($card = $cards->fetch_assoc()) {
        echo '<tr>';
        echo '<td>' . import_h($card['card_id']) . '</td>';
        echo '<td>' . import_h($card['chinese_tc']) . '</td>';
        echo '<td>' . import_h($card['chinese_sc']) . '</td>';
        echo '<td>' . import_h($card['priority']) . '</td>';
        echo '<td>' . import_h($card['pinyin']) . '</td>';
        echo '<td>' . import_h($card['word_class']) . '</td>';
        echo "<td id='long'>" . import_h($card['meaning_eng']) . '</td>';
        echo "<td id='long'>" . import_h($card['meaning_ina']) . '</td>';
        echo '<td>0</td>';
        echo '</tr>';
    }
    ?>
</table>

<table id="invalid">
    <caption style="background-color: red;">Invalid Cards</caption>
    <tr>
        <th>ID</th>
        <th>Traditional</th>
        <th>Simplified</th>
        <th>Priority</th>
        <th>Pinyin</th>
        <th>Word Class</th>
        <th>English</th>
        <th>Indo</th>
        <th>Sentence Count</th>
        <th>Reason</th>
    </tr>
    <?php
    foreach ($invalid as $value) {
        echo '<tr>';
        echo '<td>' . import_h($value['cardID'] ?? '') . '</td>';
        echo '<td>' . import_h($value['traditional'] ?? '') . '</td>';
        echo '<td>' . import_h($value['simplified'] ?? '') . '</td>';
        echo '<td>' . import_h($value['priority'] ?? '') . '</td>';
        echo '<td>' . import_h($value['pinyin'] ?? '') . '</td>';
        echo '<td>' . import_h($value['class'] ?? '') . '</td>';
        echo "<td id='long'>" . import_h($value['english'] ?? '') . '</td>';
        echo "<td id='long'>" . import_h($value['indo'] ?? '') . '</td>';
        echo '<td>0</td>';
        // "reason" is HTML (<p>…</p>) generated by addCards.php itself, not copied from the Excel file
        echo '<td>' . ($value['reason'] ?? '') . '</td>';
        echo '</tr>';
    }
    ?>
</table>