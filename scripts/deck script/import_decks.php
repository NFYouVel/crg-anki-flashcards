<?php

/**
 * Batch import decks + card assignments from the two Excel folders.
 *
 *   composer require phpoffice/phpspreadsheet
 *   php import_decks.php "C:\path\to\decks script" --user=YOUR_USER_ID            (dry run)
 *   php import_decks.php "C:\path\to\decks script" --user=YOUR_USER_ID --commit   (write)
 */

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line only.\n");
}

require __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;

// ---------- CONFIG: check these ----------
const CONNECTION_FILE = __DIR__ . '/../../SQL_Queries/connection.php';
const CORPUS_DIR       = 'CRG_Corpus_Pure_Frequency_30_R335_V017';
const PEDAGOGICAL_DIR  = 'CRG_Pedagogical_Decks_R335_V017_280';
// Accepted header names (case, spaces and underscores are ignored)
const CARD_ID_HEADERS  = ['nocrg', 'cardid'];
const PRIORITY_HEADERS = ['flpriority', 'priority', 'prio'];
// -----------------------------------------

/** Returns a list of [mainDeck, childDeck, deckName, filePath]. */
function buildPlan(string $base): array
{
    $plan = [];

    // CRG Corpus: 10 levels x 3 frequency decks = 30
    $levels = [
        'New_HSK_1',
        'New_HSK_2',
        'New_HSK_3',
        'New_HSK_4',
        'New_HSK_5',
        'New_HSK_6',
        'New_HSK_7-9',
        'TOCFL_A',
        'TOCFL_B',
        'TOCFL_C'
    ];
    $bands = [1 => 'High', 2 => 'Medium', 3 => 'Low'];
    foreach ($levels as $level) {
        foreach ($bands as $n => $band) {
            $plan[] = [
                'CRG Corpus',
                str_replace('_', ' ', $level),
                "0$n $band Frequency",
                "$base/" . CORPUS_DIR . "/$level/{$level}_Corpus_{$n}_$band.xlsx"
            ];
        }
    }

    $file = fn(string $folder, int $i) =>
    "$base/" . PEDAGOGICAL_DIR . "/$folder/" . sprintf('%s_Deck_%03d.xlsx', $folder, $i);

    // New HSK = 130
    foreach ([1 => 15, 2 => 10, 3 => 20, 4 => 35, 5 => 50] as $level => $total) {
        for ($i = 1; $i <= $total; $i++) {
            $plan[] = ['New HSK', "New HSK $level", sprintf('Deck %02d', $i), $file("New_HSK_$level", $i)];
        }
    }

    // New TOCFL = 150. "TOCFL A" is A1 (32 files) followed by A2 (18 files).
    $tocfl = [
        'TOCFL A'  => ['TOCFL_A1' => 32, 'TOCFL_A2' => 18],
        'TOCFL B1' => ['TOCFL_B1' => 40],
        'TOCFL B2' => ['TOCFL_B2' => 60],
    ];
    foreach ($tocfl as $child => $folders) {
        $deckNo = 1;
        foreach ($folders as $folder => $total) {
            for ($i = 1; $i <= $total; $i++) {
                $plan[] = ['New TOCFL', $child, sprintf('Deck %02d', $deckNo++), $file($folder, $i)];
            }
        }
    }

    return $plan;
}

/** Reads the first sheet. Returns [cards (cardID => priority), errors]. */
function readCards(string $path): array
{
    if (!is_file($path)) {
        return [[], ["file not found"]];
    }

    $reader = IOFactory::createReaderForFile($path);
    $reader->setReadDataOnly(true);
    $book = $reader->load($path);
    $rows = $book->getSheet(0)->toArray(null, true, false, false);
    $book->disconnectWorksheets();

    $header = array_map(
        fn($h) => strtolower(preg_replace('/[\s_]+/', '', (string) $h)),
        $rows[0] ?? []
    );
    $find = function (array $names) use ($header) {
        foreach ($names as $name) {
            $i = array_search($name, $header, true);
            if ($i !== false) return $i;
        }
        return null;
    };
    $idCol = $find(CARD_ID_HEADERS);
    $prioCol = $find(PRIORITY_HEADERS);
    if ($idCol === null || $prioCol === null) {
        return [[], ["card ID / priority column not found. Headers: " . implode(' | ', $rows[0] ?? [])]];
    }

    $cards = [];
    $errors = [];
    foreach (array_slice($rows, 1, null, true) as $n => $row) {
        if (trim(implode('', $row)) === '') continue;

        $id = trim((string) $row[$idCol]);
        $prio = trim((string) $row[$prioCol]);
        $line = $n + 1;

        if (!ctype_digit($id))        $errors[] = "row $line: invalid card ID '$id'";
        elseif (isset($cards[$id]))   $errors[] = "row $line: duplicate card ID $id";
        elseif ($prio === '')         $errors[] = "row $line: empty priority";
        else                          $cards[$id] = $prio;
    }
    if (!$cards && !$errors) $errors[] = "no cards in file";

    return [$cards, $errors];
}

function query(mysqli $con, string $sql, array $params = []): mysqli_stmt
{
    $stmt = $con->prepare($sql);
    if ($params) {
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    }
    $stmt->execute();
    return $stmt;
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** Reuses a deck with the same name and parent, otherwise creates it. */
function getOrCreateDeck(mysqli $con, string $name, ?string $parent, int $isLeaf, string $user): string
{
    $row = query($con, "SELECT deck_id, is_leaf FROM decks WHERE name = ? AND parent_deck_id <=> ?", [$name, $parent])
        ->get_result()->fetch_assoc();

    if ($row) {
        if ((int) $row['is_leaf'] !== $isLeaf) {
            throw new RuntimeException("Existing deck '$name' has the wrong type (folder vs deck).");
        }
        return $row['deck_id'];
    }

    $id = uuid();
    query(
        $con,
        "INSERT INTO decks (deck_id, name, created_by_user_id, parent_deck_id, is_leaf) VALUES (?, ?, ?, ?, ?)",
        [$id, $name, $user, $parent, $isLeaf]
    );

    // Same as the web app: new children inherit the parent's assigned users
    if ($parent !== null) {
        query($con, "INSERT INTO junction_deck_user (deck_id, user_id)
                     SELECT ?, user_id FROM junction_deck_user WHERE deck_id = ?", [$id, $parent]);
    }
    return $id;
}

// ---------- MAIN ----------
$args = array_slice($argv, 1);
$commit = in_array('--commit', $args, true);
$user = null;
$base = null;
foreach ($args as $a) {
    if (str_starts_with($a, '--user=')) $user = substr($a, 7);
    elseif ($a !== '--commit')          $base = rtrim($a, "\\/");
}
if (!$base || !$user) {
    exit("Usage: php import_decks.php \"<folder>\" --user=ID [--commit]\n");
}

// 1. Read and validate every file before touching the database
$plan = buildPlan($base);
$data = [];
$problems = [];
foreach ($plan as $k => [$main, $child, $name, $path]) {
    [$data[$k], $errors] = readCards($path);
    foreach ($errors as $e) $problems[] = "$main / $child / $name: $e";
    echo "\rReading " . ($k + 1) . "/" . count($plan);
}
echo "\n";

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require CONNECTION_FILE;

// Every card ID must already exist in `cards`
$known = [];
foreach ($con->query("SELECT card_id FROM cards") as $row) $known[(string) $row['card_id']] = true;
foreach ($plan as $k => [$main, $child, $name]) {
    foreach (array_keys($data[$k]) as $id) {
        if (!isset($known[(string) $id])) $problems[] = "$main / $child / $name: card ID $id not in cards table";
    }
}

$total = array_sum(array_map('count', $data));
echo count($plan) . " decks, $total card assignments, " . count($problems) . " problems\n";

if ($problems) {
    file_put_contents(__DIR__ . '/import_problems.txt', implode(PHP_EOL, $problems) . PHP_EOL);
    exit("Nothing was written. See import_problems.txt\n");
}
if (!$commit) {
    exit("Dry run OK. Add --commit to write to the database.\n");
}

// 2. Write everything in one transaction
$con->begin_transaction();
try {
    foreach ($plan as $k => [$main, $child, $name]) {
        $mainID  = getOrCreateDeck($con, $main, null, 0, $user);
        $childID = getOrCreateDeck($con, $child, $mainID, 0, $user);
        $leafID  = getOrCreateDeck($con, $name, $childID, 1, $user);

        // leaf -> itself and all ancestors
        query($con, "DELETE FROM leaf_deck_map WHERE leaf_deck_id = ?", [$leafID]);
        query(
            $con,
            "INSERT INTO leaf_deck_map (deck_id, leaf_deck_id) VALUES (?, ?), (?, ?), (?, ?)",
            [$leafID, $leafID, $childID, $leafID, $mainID, $leafID]
        );

        // replace the deck's cards, in batches
        query($con, "DELETE FROM junction_deck_card WHERE deck_id = ?", [$leafID]);
        foreach (array_chunk($data[$k], 200, true) as $chunk) {
            $params = [];
            foreach ($chunk as $cardID => $prio) array_push($params, $cardID, $leafID, $prio);
            $marks = implode(', ', array_fill(0, count($chunk), '(?, ?, ?)'));
            query($con, "INSERT INTO junction_deck_card (card_id, deck_id, priority) VALUES $marks", $params);
        }

        // progress rows for assigned users
        query($con, "INSERT INTO card_progress (user_id, card_id)
                     SELECT DISTINCT du.user_id, dc.card_id
                     FROM junction_deck_user du
                     JOIN junction_deck_card dc ON dc.deck_id = du.deck_id
                     LEFT JOIN card_progress cp ON cp.user_id = du.user_id AND cp.card_id = dc.card_id
                     WHERE du.deck_id = ? AND cp.card_id IS NULL", [$leafID]);

        echo "\rWriting " . ($k + 1) . "/" . count($plan);
    }
    $con->commit();
    echo "\nDone.\n";
} catch (Throwable $e) {
    $con->rollback();
    exit("\nFailed, rolled back: " . $e->getMessage() . "\n");
}
