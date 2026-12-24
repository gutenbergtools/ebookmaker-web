<?php

// Runtime tests for zipcheck.php and uploads through index.php.
// Run from the repository root: php tests/zipcheck_test.php
// CI runs lint and static analysis only, which cannot catch errors such as a
// missing include, so this script exercises the code itself.

$root = dirname(__DIR__);
require_once $root . "/zipcheck.php";

/** @var int $failures */
$failures = 0;

function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? "PASS " : "FAIL ") . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}

function temp_dir(): string
{
    $dir = sys_get_temp_dir() . "/zipcheck_test_" . bin2hex(random_bytes(6));
    mkdir($dir);
    return $dir;
}

/** @param array<string, string> $entries */
function make_zip(string $path, array $entries): void
{
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $name => $contents) {
        $zip->addFromString($name, $contents);
    }
    $zip->close();
}

/** Make a zip with one entry carrying the given Unix mode bits. */
function make_zip_with_mode(string $path, string $name, string $contents, int $mode): void
{
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString($name, $contents);
    $zip->setExternalAttributesIndex(0, ZipArchive::OPSYS_UNIX, $mode << 16);
    $zip->close();
}

/**
 * Entries that each add 19 new folders, as deep as the rules allow.
 * @return array<string, string>
 */
function many_folders(int $count): array
{
    $entries = [];
    for ($i = 0; $i < $count; $i++) {
        $entries["d$i" . str_repeat("/a", 18) . "/x.txt"] = "x";
    }
    return $entries;
}

function run_zip(string $zip_path, string $dir): ?string
{
    $zip = new ZipArchive();
    $zip->open($zip_path);
    try {
        validate_zip_entries($zip);
        extract_zip_safely($zip, $dir);
        return null;
    } catch (UploadError $e) {
        return $e->getMessage();
    } finally {
        $zip->close();
    }
}

$html = "<html><body><p>Hello</p></body></html>";
$jpg = "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 40);
$work = temp_dir();

// A normal book zip extracts with its folders intact.
make_zip("$work/ok.zip", ["book.html" => $html, "images/cover.jpg" => $jpg, "__MACOSX/._book.html" => "x"]);
$dir = temp_dir();
check(run_zip("$work/ok.zip", $dir) === null && is_file("$dir/images/cover.jpg") && !is_dir("$dir/__MACOSX"), "normal book zip extracts");

// Rejected zips.
$bad = [
    "path traversal" => ["../escape.html" => $html],
    "php file" => ["book.html" => $html, "shell.php" => "<?php echo 1;"],
    "double extension" => ["book.html" => $html, "file.php.jpg" => $jpg],
    "dotfile" => ["book.html" => $html, ".htaccess" => "x"],
    "case duplicate" => ["Book.html" => $html, "book.html" => $html],
    "too many folders" => many_folders(60),
];
foreach ($bad as $what => $entries) {
    make_zip("$work/bad.zip", $entries);
    $dir = temp_dir();
    check(run_zip("$work/bad.zip", $dir) !== null, "rejects $what");
}

// Unix mode bits reject every special file type.
$bad_modes = [
    "symlink" => 0120777,
    "FIFO" => 0010644,
    "character device" => 0020644,
    "block device" => 0060644,
    "socket" => 0140644,
    "unknown file type" => 0030644,
];
foreach ($bad_modes as $what => $mode) {
    make_zip_with_mode("$work/mode.zip", "book.html", $html, $mode);
    $dir = temp_dir();
    check(run_zip("$work/mode.zip", $dir) !== null && !file_exists("$dir/book.html"), "rejects a $what zip entry");
}

// Regular file mode and zips with no Unix mode bits are accepted.
make_zip_with_mode("$work/regular_mode.zip", "book.html", $html, 0100644);
$dir = temp_dir();
check(run_zip("$work/regular_mode.zip", $dir) === null && is_file("$dir/book.html"), "accepts a regular file mode");
$zip = new ZipArchive();
$zip->open("$work/no_mode.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString("book.html", $html);
$zip->setExternalAttributesIndex(0, 0, 0);
$zip->close();
$dir = temp_dir();
check(run_zip("$work/no_mode.zip", $dir) === null && is_file("$dir/book.html"), "accepts a zip entry with no Unix mode bits");
make_zip("$work/folders.zip", many_folders(50));
$dir = temp_dir();
check(run_zip("$work/folders.zip", $dir) === null, "accepts 950 folders");

// What a file contains is left to ebookmaker, so a mismatched image, PHP code
// in HTML and a NUL byte in text all extract.
make_zip("$work/contents.zip", [
    "book.html" => $html . "<?php echo 1;",
    "a.png" => $jpg,
    "notes.txt" => "a\x00b",
]);
$dir = temp_dir();
check(run_zip("$work/contents.zip", $dir) === null && is_file("$dir/a.png") && is_file("$dir/notes.txt"), "file contents are left to ebookmaker");

// Types besides text and images extract, including a compressed MusicXML file,
// which is itself a zip archive.
$mxl = "$work/score.mxl";
$zip = new ZipArchive();
$zip->open($mxl, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString("score.xml", "<score-partwise/>");
$zip->close();
make_zip("$work/types.zip", [
    "book.html" => $html,
    "images/cover.jfif" => $jpg,
    "tune.midi" => "MThd\x00\x00\x00\x06\x00\x00\x00\x01\x00\x60",
    "book.rst" => "Title\n=====\n\nHello.\n",
    "score.musicxml" => "<?xml version=\"1.0\"?><score-partwise/>",
    "score.mxl" => file_get_contents($mxl),
]);
$dir = temp_dir();
check(run_zip("$work/types.zip", $dir) === null && is_file("$dir/images/cover.jfif") && is_file("$dir/score.mxl"), "other ebookmaker types extract");

// A nested zip archive is not unpacked, so it is refused.
make_zip("$work/nested.zip", ["book.html" => $html, "inner.zip" => file_get_contents("$work/ok.zip")]);
$dir = temp_dir();
check(run_zip("$work/nested.zip", $dir) !== null, "rejects a nested zip");

// A top-level output.txt in any case is not extracted over the page's log.
make_zip("$work/log.zip", ["book.html" => $html, "OUTPUT.TXT" => "mine"]);
$dir = temp_dir();
check(run_zip("$work/log.zip", $dir) === null && !file_exists("$dir/OUTPUT.TXT"), "OUTPUT.TXT is not extracted");

// Uploads through index.php, which catch errors such as a missing include.
$site = temp_dir();
foreach (["index.php", "zipcheck.php"] as $file) {
    copy("$root/$file", "$site/$file");
}
mkdir("$site/cache");
file_put_contents("$site/config.php", "<?php\n\$tmpdir = '$site/cache';\n\$mybaseurl = 'http://127.0.0.1';\n"
    . "\$prog = '/bin/echo';\n\$validator = '/bin/echo';\n\$ebookmaker_version = 'test';\n"
    . "\$validator_version = 'test';\n\$epubcheck_version = 'test';\n");
$port = 8000 + random_int(0, 999);
$server = proc_open(
    ["php", "-S", "127.0.0.1:$port", "-t", $site],
    [1 => ["file", "/dev/null", "w"], 2 => ["file", "/dev/null", "w"]],
    $pipes
);
for ($i = 0; $i < 50 && !@file_get_contents("http://127.0.0.1:$port/"); $i++) {
    usleep(100000);
}

function upload(int $port, string $path, string $name, string $mode): string
{
    $boundary = "----zipchecktest";
    $fields = ["make" => "true", "out" => $mode, "validate_html" => "false"];
    $body = "";
    foreach ($fields as $key => $value) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
    }
    $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$name\"\r\n"
        . "Content-Type: application/octet-stream\r\n\r\n" . file_get_contents($path) . "\r\n--$boundary--\r\n";
    $context = stream_context_create(["http" => [
        "method" => "POST",
        "header" => "Content-Type: multipart/form-data; boundary=$boundary",
        "content" => $body,
        "ignore_errors" => true,
    ]]);
    return (string) file_get_contents("http://127.0.0.1:$port/index.php", false, $context);
}

$response = upload($port, "$work/ok.zip", "book.zip", "json");
check(str_contains($response, '"output_log"') && !str_contains($response, "undefined function"), "zip upload through index.php succeeds");

file_put_contents("$work/single.html", $html);
$response = upload($port, "$work/single.html", "single.html", "json");
check(str_contains($response, '"output_log"'), "single file upload through index.php succeeds");

// A single file cannot carry a script extension inside its name either.
$response = upload($port, "$work/single.html", "book.php.html", "json");
check(str_contains($response, '"error"') && str_contains($response, "Disallowed file name"), "file with php in its name is rejected in JSON mode");
$leftovers = [];
foreach (glob("$site/cache/*", GLOB_ONLYDIR) ?: [] as $job) {
    $leftovers = array_merge($leftovers, array_diff(scandir($job) ?: [], [".", ".."]));
}
check(!in_array("book.php.html", $leftovers, true), "rejected upload leaves no files behind");

proc_terminate($server);
proc_close($server);

if ($failures > 0) {
    echo "$failures FAILED\n";
    exit(1);
}
echo "ALL PASSED\n";
