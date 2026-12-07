<?php
session_start();
include_once "../../SQL_Queries/connection.php";
require_once __DIR__ . "/Components/ImportGuard.php";

$adminId = guard_page_admin($con);   // redirects AND exits for anyone who is not an admin
$csrf    = guard_csrf_token();
// uploading (and the auto-import below) is a POST: it must come from this site, not from another page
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
    <link rel="icon" href="../../Assets/Icons/1080.png">
    <title>Add Cards</title>
    <style>
        html {
            scroll-behavior: smooth;
        }

        h1 {
            color: white;
        }

        #header {
            display: flex;
            justify-content: space-between;
            align-items: center
        }

        #header>div {
            display: flex;
            gap: 16px;
        }

        .button {
            font-family: 'Arial', sans-serif;
            font-size: 16px;
            width: 150px;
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

        #invalid {
            background-color: red;
        }

        #loadingScreen {
            background-color: #262626;
            position: fixed;
            z-index: 999;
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
    </style>
    <script>
        const CSRF = <?php echo json_encode($csrf); ?>;

        // The import is a POST with a CSRF token. A failed import shows the server's message and
        // leaves the button usable; the database is only changed when the server answers 200.
        async function uploadCards(confirmRemoval = false) {
            const loading = document.getElementById("loadingScreen");
            const importButton = document.getElementById("importButton");
            loading.style.display = "flex";
            importButton.disabled = true;
            try {
                const res = await fetch("AJAX/batch_cards.php", {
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
                        return await uploadCards(true);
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
            } catch (e) {
                importButton.disabled = false;
                alert(e.message);
            } finally {
                loading.style.display = "none";
            }
        }

        function previewModes(str) {
            document.getElementById("loadingScreen").style.display = "flex";
            var xmlhttp;
            if (window.XMLHttpRequest != null) {
                xmlhttp = new XMLHttpRequest();
            } else {
                xmlhttp = new ActiveXObject("Microsoft.XMLHTTP");
            }

            xmlhttp.onreadystatechange = function() {
                if (xmlhttp.readyState == 4 && xmlhttp.status == 200) {
                    document.getElementById("tables").innerHTML = xmlhttp.responseText;
                    document.getElementById("loadingScreen").style.display = "none";
                }
            }
            xmlhttp.open("GET", "AJAX/cardPreviewMode.php?mode=" + str, true);
            xmlhttp.send();
        }
    </script>
</head>

<body>
    <?php
    include "convertPinyin.php";
    include "Components/sidebar.php";
    if (isset($_POST["import"])) {
        echo "
            <script>
            document.addEventListener('DOMContentLoaded', function () {
                uploadCards();
            });
            </script>";
    }

    include "../../SQL_Queries/connection.php";
    require '../../Composer_Excel/vendor/autoload.php';

    use PhpOffice\PhpSpreadsheet\IOFactory;

    if (isset($_FILES['excel_file'])) {
        $id = 1;
        $invaliID = 1;
        $allCards = [];
        $validCards = [];
        $invalidCards = [];
        $fileTmpPath = $_FILES['excel_file']['tmp_name'];
        $fileName = $_FILES['excel_file']['name'];
        $fileExtension = pathinfo($fileName, PATHINFO_EXTENSION);

        $allowedExtensions = ['xls', 'xlsx'];

        if (in_array($fileExtension, $allowedExtensions)) {
            try {
                $spreadsheet = IOFactory::load($fileTmpPath);
                $sheet = $spreadsheet->getActiveSheet();
                foreach ($sheet->getRowIterator() as $row) {
                    $index = $row->getRowIndex();
                    if ($index == 1) {
                        continue;
                    }
                    $cardID = $sheet->getCell("A$index")->getValue();
                    $traditional = $sheet->getCell("B$index")->getValue();
                    $simplified = $sheet->getCell("C$index")->getValue();
                    $priority = $sheet->getCell("D$index")->getValue();
                    $pinyin = $sheet->getCell("E$index")->getValue();
                    $class = $sheet->getCell("F$index")->getValue();
                    $english = $sheet->getCell("G$index")->getValue();
                    $indo = $sheet->getCell("H$index")->getValue();

                    $reason = "";
                    if ($cardID == "") {
                        $cardID = "#invalidID_" . $index;
                        $reason .= "<p id = 'invalid'>Card ID is empty ato row $index</p>";
                    }

                    if (isset($validCards[$cardID])) {
                        $reason .= "<p id = 'invalid'>Card ID already exists in the excel file</p>";
                    }

                    if (!is_numeric($priority)) {
                        $reason .= "<p id = 'invalid'>Invalid Priority</p>";
                    }

                    $allCards[$cardID] = [
                        "cardID" => $cardID,
                        "traditional" => $traditional,
                        "simplified" => $simplified,
                        "priority" => $priority,
                        "pinyin" => $pinyin,
                        "class" => $class,
                        "english" => $english,
                        "indo" => $indo,
                    ];
                    if ($reason == "") {
                        $validCards[$cardID] = [
                            "cardID" => $cardID,
                            "traditional" => $traditional,
                            "simplified" => $simplified,
                            "priority" => $priority,
                            "pinyin" => $pinyin,
                            "class" => $class,
                            "english" => $english,
                            "indo" => $indo,
                        ];
                    } else {
                        $invalidCards[$cardID] = [
                            "cardID" => $cardID,
                            "traditional" => $traditional,
                            "simplified" => $simplified,
                            "priority" => $priority,
                            "pinyin" => $pinyin,
                            "class" => $class,
                            "english" => $english,
                            "indo" => $indo,
                            "reason" => $reason
                        ];
                    }
                }
            } catch (Exception $e) {
                echo "<h1>Error loading file: " . import_h($e->getMessage()) . "</h1>";
                // a file that could not be read must not leave half-parsed rows staged for import
                $allCards = $validCards = $invalidCards = [];
            }
        } else {
            echo "<h1>Invalid file type. Only .xls and .xlsx files are allowed.</h1>";
        }
        $_SESSION["allCards"] = $allCards;
        $_SESSION["validCards"] = $validCards;
        $_SESSION["invalidCards"] = $invalidCards;
    }
    ?>
    <div id="loadingScreen">
        <img src="Components/loading.gif" alt="">
        <h1>Loading</h1>
    </div>
    <div id="container">
        <div id="header">
            <h1>Import Cards (Preview)</h1>
            <select id="filter" onchange='previewModes(this.value)'>
                <option value="preview">Preview (Default)</option>
                <option value="valid">Valid Cards</option>
                <option value="invalid">Invalid Cards</option>
            </select>
            <div>
                <a href="dictionary.php" id="cancel" class="button">Cancel</a>
                <button type="submit" id="importButton" class="button" onclick="uploadCards();">Import</button>
            </div>
        </div>
        <h1 style="display: flex; justify-content: space-evenly;">
            <span>Total Cards: <?php echo count($_SESSION["allCards"] ?? []); ?></span>
            <span>Valid Cards: <?php echo count($_SESSION["validCards"] ?? []); ?></span>
            <span>Invalid Cards: <?php echo count($_SESSION["invalidCards"] ?? []); ?></span>
        </h1>
        <div id="tables">
            <table id="preview">
                <caption style="background-color: white; color: black;">Uploaded Excel File</caption>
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
                foreach (($_SESSION["allCards"] ?? []) as $key => $value) {
                    if (isset($_SESSION["validCards"][$key])) {
                        echo "<tr style = 'background-color: green;'>";
                    } else if (isset($_SESSION["invalidCards"][$key])) {
                        echo "<tr style = 'background-color: red;'>";
                    }
                    echo "<td>" . import_h($value["cardID"]) . "</td>";
                    echo "<td>" . import_h($value["traditional"]) . "</td>";
                    echo "<td>" . import_h($value["simplified"]) . "</td>";
                    echo "<td>" . import_h($value["priority"]) . "</td>";
                    // convert() is left as it was: its output format is not known to this patch
                    echo "<td>" . convert($value["pinyin"]) . "</td>";
                    echo "<td>" . import_h($value["class"]) . "</td>";
                    echo "<td id = 'long'>" . import_h($value["english"]) . "</td>";
                    echo "<td id = 'long'>" . import_h($value["indo"]) . "</td>";
                    echo "<td>0</td>";
                    echo "</tr>";
                }
                ?>
            </table>
        </div>
    </div>
</body>
<style>
    #dictionary {
        color: #ffa72a;
    }
</style>

</html>