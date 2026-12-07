<?php
session_start();
include_once "../../SQL_Queries/connection.php";
require_once __DIR__ . "/Components/ImportGuard.php";

$adminId = guard_page_admin($con);   // redirects AND exits for anyone who is not an admin
$csrf    = guard_csrf_token();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !guard_same_origin()) {
    http_response_code(403);
    exit('Forbidden');
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Link Sentence</title>
    <link rel="icon" href="../../Assets/Icons/1080.png">
    <style>
        h1 {
            color: white;
        }

        #header {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        #form {
            display: flex;
            gap: 16px;
        }

        .button {
            font-family: 'Arial', sans-serif;
            font-size: 16px;
            width: 200px;
            height: 50px;
            background-color: #ffa72a;
            border-radius: 25px;
            font-size: 24px;
            color: black;
            display: flex;
            justify-content: center;
            align-items: center;
            cursor: pointer;
        }

        .button:disabled {
            opacity: .5;
            cursor: default;
        }

        #tables {
            display: flex;
            flex-direction: column;
            align-items: center;
        }

        table {
            width: 100%;
            font-size: 20px;
            border-collapse: collapse;
            margin-bottom: 48px;
        }

        th {
            color: white;
            background-color: #003b58;
        }

        th,
        td {
            border: 2px solid black;
            padding: 5px 10px;
        }

        #long {
            white-space: normal;
            word-break: break-word;
        }

        td {
            padding: 5px;
        }

        tr:nth-child(even) {
            background-color: #838383;
        }

        tr:nth-child(odd) {
            background-color: #a5a5a5;
        }

        th {
            position: sticky;
            z-index: 200;
            top: 0;
        }

        caption {
            color: white;
            border: 2px solid black;
        }

        select {
            appearance: none;
            width: 250px;
            padding: 10px 16px;
            border: 2px solid #e9a345;
            border-radius: 12px;
            background-color: white;
            font-size: 18px;
            color: #333;
            cursor: pointer;
        }

        select:focus {
            outline: none;
            border-color: #ffa72a;
            box-shadow: 0 0 5px #ffa72a;
        }

        select option[disabled] {
            color: #999;
        }

        #loadingScreen {
            background-color: #262626;
            position: fixed;
            border-radius: 24px;
            left: 50%;
            top: 50%;
            transform: translate(-50%, -50%);
            width: 25%;
            height: 50%;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            display: none;
        }
    </style>
    <script>
        const CSRF = <?php echo json_encode($csrf); ?>;

        function previewModes(str) {
            var xmlhttp;
            if (window.XMLHttpRequest != null) {
                xmlhttp = new XMLHttpRequest();
            } else {
                xmlhttp = new ActiveXObject("Microsoft.XMLHTTP");
            }

            xmlhttp.onreadystatechange = function() {
                if (xmlhttp.readyState == 4 && xmlhttp.status == 200) {
                    document.getElementById("tables").innerHTML = xmlhttp.responseText;
                }
            }
            xmlhttp.open("GET", "AJAX/linkedPreviewMode.php?mode=" + str, true);
            xmlhttp.send();
        }

        // The import is a POST with a CSRF token. A failed import shows the server's message and
        // leaves the button usable; the database is only changed when the server answers 200.
        async function uploadLinks(confirmRemoval = false) {
            const loading = document.getElementById("loadingScreen");
            const importButton = document.getElementById("importButton");
            loading.style.display = "flex";
            importButton.disabled = true;
            try {
                const res = await fetch("AJAX/batch_linkSentence.php", {
                    method: "POST",
                    credentials: "same-origin",
                    headers: {
                        "Content-Type": "application/x-www-form-urlencoded"
                    },
                    body: "csrf=" + encodeURIComponent(CSRF) + (confirmRemoval ? "&confirm_removal=1" : "")
                });
                const text = await res.text();
                if (res.status === 409) {
                    // the server wants an explicit OK before removing a large share of the existing data
                    if (confirm(text + "\n\nDo you want to continue anyway?")) {
                        return await uploadLinks(true);
                    }
                    importButton.disabled = false;
                    return;
                }
                if (!res.ok) {
                    throw new Error(text || ("Import failed (HTTP " + res.status + ")"));
                }
                document.getElementById("tables").innerHTML = text;
                document.getElementById("cancel").innerText = "Back";
                importButton.style.display = "none";
                document.getElementById("filter").style.display = "none";
            } catch (e) {
                importButton.disabled = false;
                alert(e.message);
            } finally {
                loading.style.display = "none";
            }
        }
    </script>
</head>

<body>
    <?php
    include "Components/sidebar.php";
    include "../../SQL_Queries/connection.php";
    require '../../Composer_Excel/vendor/autoload.php';

    use PhpOffice\PhpSpreadsheet\IOFactory;
    //jika page ke refresh, tidak perlu nge read ulang file, tapi mengambil dari session yang dibuat sebelum ke refresh
    if (isset($_FILES['link'])) {
        $fileTmpPath = $_FILES['link']['tmp_name'];
        $fileName = $_FILES['link']['name'];
        $fileExtension = pathinfo($fileName, PATHINFO_EXTENSION);

        $allowedExtensions = ['xls', 'xlsx'];
        $staged = false;   // true only when the file was read completely and its backup copy was stored
        $allLinks = [];
        $validLinks = [];
        $invalidLinks = [];

        if (in_array($fileExtension, $allowedExtensions)) {
            try {
                $spreadsheet = IOFactory::load($fileTmpPath);
                $sheet = $spreadsheet->getActiveSheet();
                $cardIDsToFetch = [];
                $sentenceCodeToFetch = [];

                // First pass: collect all IDs and build allLinks
                foreach ($sheet->getRowIterator() as $row) {
                    $index = $row->getRowIndex();
                    //skip index 1 karena itu header
                    if ($index == 1) {
                        continue;
                    }
                    //mengambil data dari tiap komumn dan index tertentu (index akan terus bertambah)
                    $cardID = $sheet->getCell("A$index")->getValue();
                    $sentenceCode = $sheet->getCell("B$index")->getValue();
                    $priority = $sheet->getCell("C$index")->getCalculatedValue();

                    //membangun session untuk semua kartu
                    $allLinks[] = [
                        "cardID" => $cardID,
                        "sentenceCode" => $sentenceCode,
                        "priority" => $priority
                    ];

                    $cardIDsToFetch[] = $cardID;
                    $sentenceCodeToFetch[] = $sentenceCode;
                }

                // Fetch all card data in one query
                $cardCache = [];
                if (!empty($cardIDsToFetch)) {
                    $cardIDList = implode(",", array_map('intval', $cardIDsToFetch));
                    $cardResult = mysqli_query($con, "SELECT card_id, chinese_sc, pinyin, word_class, meaning_eng FROM cards WHERE card_id IN ($cardIDList)");
                    while ($row = mysqli_fetch_array($cardResult)) {
                        $cardCache[$row['card_id']] = $row;
                    }
                }

                // Fetch all sentence data in one query
                $sentenceCache = [];
                if (!empty($sentenceCodeToFetch)) {
                    $sentenceCodeList = implode("','", array_map(function ($c) use ($con) {
                        return mysqli_real_escape_string($con, (string) $c);
                    }, $sentenceCodeToFetch));
                    $sentenceResult = mysqli_query($con, "SELECT sentence_code, chinese_sc FROM example_sentence WHERE sentence_code IN ('$sentenceCodeList')");
                    while ($row = mysqli_fetch_array($sentenceResult)) {
                        $sentenceCache[$row['sentence_code']] = $row;
                    }
                }

                // Second pass: validate using cached data
                foreach ($allLinks as $key => $links) {
                    $cardID = $links["cardID"];
                    $sentenceCode = $links["sentenceCode"];
                    $priority = $links["priority"];

                    $cardInfo = isset($cardCache[$cardID]) ? $cardCache[$cardID] : null;
                    $sentenceInfo = isset($sentenceCache[$sentenceCode]) ? $sentenceCache[$sentenceCode] : null;

                    $reason = "";
                    //check if card id exists
                    if (!$cardInfo) {
                        $reason .= "<p id = 'invalid'>Card ID Not Found</p>";
                    }

                    //check if sentence code exists
                    if (!$sentenceInfo) {
                        $reason .= "<p id = 'invalid'>Sentence Code Not Found</p>";
                    }

                    //check if priority is a number
                    if (!is_numeric($priority)) {
                        $reason .= "<p id = 'invalid'>Invalid Priority</p>";
                    }

                    //logika valid / tidak valid
                    if ($reason == "") {
                        //membantun session untuk kartu yang valid
                        $validLinks[] = [
                            "cardID" => $cardID,
                            "sentenceCode" => $sentenceCode,
                            "priority" => $priority
                        ];
                    } else {
                        //membantun session untuk kartu yang tidak valid
                        $invalidLinks[] = [
                            "cardID" => $cardID,
                            "sentenceCode" => $sentenceCode,
                            "priority" => $priority,
                            "reason" => $reason
                        ];
                    }
                }

                // Keep the uploaded file as the backup. The name only ever contains characters from the
                // server-side session (never from the cookie or the client's file name), and
                // AJAX/batch_linkSentence.php refuses any other shape.
                date_default_timezone_set("Asia/Jakarta");
                $date = date("ymd_Hi");
                $safeUid = preg_replace('/[^A-Za-z0-9_-]/', '', $adminId);
                $backupName = "CRG_backup_junction_$date" . "_" . $safeUid . "." . $fileExtension;
                $tempDir = __DIR__ . "/../../../Backup/card_sentence/temp";
                if (!is_dir($tempDir)) {
                    @mkdir($tempDir, 0775, true);
                }
                if (move_uploaded_file($fileTmpPath, $tempDir . "/" . $backupName)) {
                    $_SESSION["filePath"] = $backupName;
                    $staged = true;
                } else {
                    echo "<h1>Could not store the backup copy of the uploaded file. Nothing was staged.</h1>";
                }
            } catch (Exception $e) {
                echo "<h1>Error loading file: " . import_h($e->getMessage()) . "</h1>";
            }
        } else {
            echo "<h1>Invalid file type. Only .xls and .xlsx files are allowed.</h1>";
        }

        if ($staged) {
            $_SESSION["allLinks"] = $allLinks;
            $_SESSION["validLinks"] = $validLinks;
            $_SESSION["invalidLinks"] = $invalidLinks;
            $_SESSION["cardCache"] = $cardCache ?? [];
            $_SESSION["sentenceCache"] = $sentenceCache ?? [];
        } else {
            // nothing usable was uploaded: do not leave an older or half-read import staged
            unset($_SESSION["allLinks"], $_SESSION["validLinks"], $_SESSION["invalidLinks"], $_SESSION["cardCache"], $_SESSION["sentenceCache"], $_SESSION["filePath"]);
        }
    }
    ?>
    <div id="loadingScreen">
        <img src="Components/loading.gif" alt="">
        <h1>Importing</h1>
    </div>
    <div id="container">
        <div id="header">
            <h1>Link Sentence (Preview)</h1>
            <select id="filter" onchange='previewModes(this.value)'>
                <option value="preview">Preview (Default)</option>
                <option value="valid">Valid Links</option>
                <option value="invalid">Invalid Links</option>
            </select>
            <div id="form">
                <a href="overview_sentence.php" id="cancel" class="button">Cancel</a>
                <button class="button" id="importButton" onclick="uploadLinks()">Confirm</button>
            </div>
        </div>
        <h1 style="display: flex; justify-content: space-evenly;">
            <span>Total Sentences: <?php echo count($_SESSION["allLinks"] ?? []); ?></span>
            <span>Valid Sentences: <?php echo count($_SESSION["validLinks"] ?? []); ?></span>
            <span>Invalid Sentences: <?php echo count($_SESSION["invalidLinks"] ?? []); ?></span>
        </h1>
        <div id="tables">
            <table>
                <caption style="background-color: white; color: black;">Preview</caption>
                <tr>
                    <th>Card ID</th>
                    <th>Card Simplified</th>
                    <th>Pinyin</th>
                    <th>Word Class</th>
                    <th id='long'>English</th>
                    <th>Sentence Code</th>
                    <th>Priority</th>
                    <th id='long'>Sentence Simplified</th>
                </tr>
                <?php
                if (isset($_SESSION["allLinks"])) {
                    $cardCache = $_SESSION["cardCache"] ?? [];
                    $sentenceCache = $_SESSION["sentenceCache"] ?? [];

                    foreach ($_SESSION["allLinks"] as $key => $links) {
                        $cardID = $links["cardID"];
                        $sentenceCode = $links["sentenceCode"];
                        $priority = $links["priority"];

                        $cardInfo = isset($cardCache[$cardID]) ? $cardCache[$cardID] : null;
                        $sentenceInfo = isset($sentenceCache[$sentenceCode]) ? $sentenceCache[$sentenceCode] : null;

                        $cardSc     = $cardInfo ? $cardInfo['chinese_sc']    : 'Not Found';
                        $pinyin     = $cardInfo ? $cardInfo['pinyin']        : 'Not Found';
                        $wordClass  = $cardInfo ? $cardInfo['word_class']    : 'Not Found';
                        $meaningEng = $cardInfo ? $cardInfo['meaning_eng']   : 'Not Found';
                        $sentSc     = $sentenceInfo ? $sentenceInfo['chinese_sc'] : 'Not Found';

                        if (isset($_SESSION["validLinks"][$key])) {
                            echo "<tr style = 'background-color: green;'>";
                        } else if (isset($_SESSION["invalidLinks"][$key])) {
                            echo "<tr style = 'background-color: red;'>";
                        }
                        echo "
                                <td>" . import_h($cardID) . "</td>
                                <td>" . import_h($cardSc) . "</td>
                                <td>" . import_h($pinyin) . "</td>
                                <td>" . import_h($wordClass) . "</td>
                                <td id='long'>" . import_h($meaningEng) . "</td>
                                <td>" . import_h($sentenceCode) . "</td>
                                <td>" . import_h($priority) . "</td>
                                <td id='long'>" . import_h($sentSc) . "</td>
                            </tr>";
                    }
                }
                ?>
            </table>
        </div>
    </div>
</body>
<style>
    #sentence {
        color: #ffa72a;
    }

    #sentence+ul {
        display: block;
    }

    #overview_sentence {
        color: #ffa72a;
    }
</style>

</html>