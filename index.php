<?php

//
// Run ebookmaker on a project.  Allow the user to specify a few options
//

// Written by Greg Newby for Project Gutenberg and Distributed Proofreaders
// September 2011
// This PHP program is granted to the public domain

ini_set('default_charset', 'UTF-8');

// The result page shows user input, so ask the browser not to guess content
// types and not to run anything the page did not intend.
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

// Get all user inputs.
UserInputs::parse();

// This script supports two modes: HTML & JSON.
// When used in JSON mode all output written to stdout is captured and
// dropped and we only return JSON to the requester -- on error and success.
// This allows the code to interlace messages for a user visiting the web
// without interfering with the JSON-only output we want in JSON mode.
// This is a little kudgey but means we don't need to duplicate logic or
// sprinkle if/else logic on mode everywhere.
if (UserInputs::$output_format == "json") {
    // capture all output to ensure that any errors that are surfaced
    // don't interfere with our HTTP return code
    ob_start();

    // everything is a JSON response
    header("Content-Type: application/json");

    set_exception_handler('json_exception_handler');
} else {
    set_exception_handler('html_exception_handler');

    output_header("Project Gutenberg Online Ebookmaker");
}

UserInputs::validate();

// Load and validate configuration
try {
    require __DIR__ . "/config.php";

    $required_variables = [
        "mybaseurl", "prog", "validator", "tmpdir",
        "ebookmaker_version", "validator_version", "epubcheck_version",
    ];
    foreach ($required_variables as $var_name) {
        if (!isset($$var_name)) {
            throw new RuntimeException("$var_name config variable not set.");
        }
    }
    /**
     * Tell PHPstan that these globals are now defined
     * @var string $mybaseurl
     * @var string $prog
     * @var string $validator
     * @var string $tmpdir
     * @var string $ebookmaker_version
     * @var string $validator_version
     * @var string $epubcheck_version
     */
} catch (Exception | Error $exception) {
    throw new RuntimeException("ebookmaker web interface is misconfigured.");
}

// directly-allowed extensions from the upload
$allowed_extensions = ['zip', 'txt', 'html', 'htm', 'xhtml'];

// Main script
if (! UserInputs::$make) {
    echo <<<EOPARA
        <h2>Quick Start</h2>

        <p>This is
        <a href="https://github.com/gutenbergtools/ebookmaker">ebookmaker</a> version $ebookmaker_version
        with
        <a href="https://validator.w3.org/nu/">Nu HTML Checker</a> version $validator_version
        and
        <a href="https://github.com/w3c/epubcheck">epubcheck</a> version $epubcheck_version
        .</p>

        <p>Please upload a <strong>single file</strong>.
        If your submission has more than
        one file, upload a .zip of all the needed files.
        Any images should be in a subdirectory (i.e., folder)
        named "images", and cannot be omitted if they are referenced by the source.</p>
        EOPARA;

    do_form();

    echo <<<EOPARA
        <p>Ebookmaker will try to identify author, title, encoding and
        eBook number from your file if it includes the standard Project
        Gutenberg metadata as found in the published collection.  Otherwise,
        you can provide values. UTF-8 characters may be used for metadata.
        Missing metadata values are not usually a problem.</p>

        <p>After your file has transferred, processing can take as long
        as a few minutes for large files.</p>

        <h2>Usage Details</h2>

        <p>This is for the <strong>required</strong> pre-submission
        checks of Project Gutenberg eBooks.
        Project Gutenberg uses ebookmaker to generate several formats
        from a single source file. HTML5 is preferred, but earlier
        HTML versions also work, as well as plain text. If you wish
        to submit a different format, first contact the production team
        (contact information is below).</p>

        <p>Submitters should use this ebookmaker site repeatedly
        during the digitization process, to ensure automated
        conformance requirements are met and to review the
        generated files to confirm they appear as expected.</p>

        <p>You can test how well mobile output looks (EPUB and Kindle)
        without needing a ereader device.  Instead, try one of the many free
        browser plug-ins or ereader software such as
        <a href="https://calibre-ebook.com">Calibre</a>.</p>

        <p>HTML guidance, including procedures for HTML5 and other versions,
        may be found in the <a href="https://www.pgdp.net/wiki/DP_Official_Documentation:PP_and_PPV/Post-processing_HTML5">Distributed Proofreaders Wiki</a>.</p>

        <p>If you upload HTML version 5, the W3C's
        <a href="https://validator.w3.org/nu/#file">Nu validator</a>
        is run. For previous versions of HTML, you should run the
        <a href="https://validator.w3.org">legacy HTML validator</a>
        and CSS check, in addition to ebookmaker.

        <strong>Your submission to Project Gutenberg must have no
        HTML validation errors</strong>.

        <p>Once ebookmaker completes, review the "output.txt" file.
        Revise and reupload you work as needed. <strong>Your submission to
        Project Gutenberg must have no CRITICAL or ERROR messages from
        ebookmaker</strong>.</p>

        <p>The source code for ebookmaker is <a href="https://github.com/gutenbergtools/ebookmaker">online at github</a>. The Nu HTML validator is available as a compiled <a href="https://github.com/validator">Java JAR download</a> and you can find source code via the same link.</p>

        <p>Information about ebookmaker best practices for Project Gutenberg
        is available at <a
        href="https://www.pgdp.net/wiki/The_Proofreader's_Guide_to_EPUB">https://www.pgdp.net/wiki/The_Proofreader's_Guide_to_EPUB</a>.
        </p>
        EOPARA;

    exit;
}

// Create new output directory prefix with the time + random bytes to prevent
// easy guessing of directory names
$tmpsubdir = date('YmdHis') . "-" . bin2hex(random_bytes(6));
$dirname = $tmpdir . "/" . $tmpsubdir;

// where our output will go
if (!@mkdir($dirname)) {
    throw new RuntimeException("Error creating output directory.");
}

// We will redirect some messages to this file, for the user to read:
$outfile = "$tmpdir/$tmpsubdir/output.txt";

// Put a BOM at the start (it should always be UTF-8) (temporarily open as a stream):
$bom = (chr(0xEF) . chr(0xBB) . chr(0xBF));
if (!@file_put_contents($outfile, $bom)) {
    throw new RuntimeException("An error occurred opening $outfile.\nPlease report this.");
}

process_uploaded_file($dirname);

// Find the file to operate on and validate it
$basename = locate_file_for_ebookmaker($dirname);

// Make sure we found a file to operate on:
if (!$basename) {
    echo <<<EOSTRING
        <p>Sorry, but we could not identify a file ending in txt,
        htm, html or xhtml. Follow this link to see what was identified.  You
        might need to give a more Unix-friendly filename (no spaces, lower
        case, no special characters). Please try again, or send email if
        you need help or things seem amiss.</p>
        <p>
        <ul>
        <li><a href="$mybaseurl/cache/$tmpsubdir">$mybaseurl/cache/$tmpsubdir</a></li>
        </ul>
        </p>
        EOSTRING;

    exit;
}

append_output_log("\nInput file: $basename\n");

if (UserInputs::$validate_html) {
    validate_html($basename);
}

[$retval, $ebookmaker_log] = run_ebookmaker($basename, "$tmpdir/$tmpsubdir", $outfile);

if (UserInputs::$output_format == "json") {
    if ($retval) {
        throw new RuntimeException("Error running ebookmaker. See output.txt for more information.");
    } else {
        return_json_response("$mybaseurl/cache/$tmpsubdir", $ebookmaker_log);
    }
}

if (!$retval) {
    echo "<p><span style='color: green'>Done</span>: ebookmaker has completed. This does not mean all desired output was successfully generated.  The output.txt file provides detail on the processing that occurred, and any error or informational messages.\n";
} else {
    echo "<p><span style='color: red'>Sorry, ebookmaker ended with an error code.</span> Send email if this seems to be an actual problem, not just a temporary glitch or a problem with your file.</p>\n";
}
echo <<<EOPARA
    <p>Please follow this link to view the input file you uploaded
    (possibly it was renamed) and any output files.  This link
    will stay available for around three days:
    <ul>
        <li><a href="$mybaseurl/cache/$tmpsubdir">$mybaseurl/cache/$tmpsubdir</a></li>
    </ul>
    </p>
    EOPARA;

echo "<h2>Submit another</h2>\n";

do_form();

echo "<p><a href=\"?\">Return to main page</a></p>\n";


//----------------------------------------------------------------------------

class UserInputs
{
    public static ?string $ebook_number;
    public static ?string $title;
    public static ?string $author;
    public static ?string $file_field_name;
    /** @var string[] $make_formats */
    public static array $make_formats;
    public static string $output_format = "html";
    public static bool $validate_html = false;
    public static bool $debug_verbosity = false;
    public static bool $make = false;

    public static function parse(): void
    {
        // Note: these $_POST and $_FILES key names are part of the API
        // and should not be changed without care. See API.md
        UserInputs::$ebook_number = $_POST['ebook_number'] ?? $_POST['myebook'] ?? null;
        UserInputs::$title = $_POST['title'] ?? $_POST['mytitle'] ?? null;
        UserInputs::$author = $_POST['author'] ?? $_POST['myauthor'] ?? null;
        UserInputs::$file_field_name = null;
        foreach (['file', 'upfile1'] as $field_name) {
            if (isset($_FILES[$field_name])) {
                UserInputs::$file_field_name = $field_name;
                break;
            }
        }

        if (isset($_POST["make_formats"])) {
            UserInputs::$make_formats = explode(",", $_POST["make_formats"]);
        } else {
            UserInputs::$make_formats = [
                "txt.utf-8", "epub", "epub3", "kf8", "kindle", "html",
            ];
        }

        UserInputs::$output_format = $_POST["out"] ?? "html";
        if (!in_array(UserInputs::$output_format, ["html", "json"])) {
            UserInputs::$output_format = "html";
        }

        if (isset($_POST["validate_html"])) {
            UserInputs::$validate_html = filter_var($_POST["validate_html"], FILTER_VALIDATE_BOOL);
        }

        if (isset($_POST["debug_verbosity"])) {
            UserInputs::$debug_verbosity = filter_var($_POST["debug_verbosity"], FILTER_VALIDATE_BOOL);
        }

        UserInputs::$make = isset($_POST["make"]) || UserInputs::$output_format == "json";
    }

    public static function validate(): void
    {
        if (UserInputs::$make && !UserInputs::$file_field_name) {
            throw new ValueError("Ebookmaker was requested to process files, but no file was received. Please try again, or send email for help.");
        }
    }
}

function do_form(): void
{
    global $allowed_extensions;

    $accept_list = join(",", array_map(fn ($ext) => ".$ext", $allowed_extensions));
    $human_list = join(", ", $allowed_extensions);

    echo <<<EOFORM
        <blockquote>
        <form enctype="multipart/form-data" method="POST" accept-charset="UTF-8">
        <input type="hidden" name="validate_html" value="true">
        <input type="file" name="file" accept="$accept_list" required> Your file (any of: $human_list)
        <br><input type="text" size="50" name="title" placeholder="Title"> eBook title
        <br><input type="text" size="50" name="author" placeholder="Author"> eBook author
        <br><input type="number" size="10" name="ebook_number" placeholder="10001"> eBook number (must be an integer)

        <br><input type="submit" value="Make it!" name="make">
        </form>
        </blockquote>
        EOFORM;
}

function output_header(string $title): void
{
    echo <<<EOHEADER
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <META HTTP-EQUIV="Content-Type" CONTENT="text/html; charset=utf-8">
            <title>$title</title>
        </head>

        <body>
        <h1>$title</h1>
        EOHEADER;

    // Call output_footer at the end of the script to close the page
    register_shutdown_function('output_footer');
}

function output_footer(): void
{
    $year = date('Y');
    echo <<<EOFOOTER
        <hr>

        <p>Trouble or questions? Please email <i>copyright$year AT pglaf.org</i>
        for clearance questions or <i>pgww AT lists.pglaf.org</i> for
        production or status questions.
        </p>

        <p>This online tool can return a well-structured JSON response from a form
        POST by including the field "out" with value "json". This is useful for
        running ebookmaker from automation. See <a href="API.md">API.md</a> for
        more details.</p>

        <p>The ebookmaker software is available as a free download,
        if you would rather run it on your own system.
        You can find the software for download at <a href="https://github.com/gutenbergtools/ebookmaker">https://github.com/gutenbergtools/ebookmaker</a></p>

        </body>
        </html>
        EOFOOTER;
}

// People use some weird-ass filenames.  Make more Unix-friendly:
function fix_filename(?string $inname): string
{
    if (!isset($inname)) {
        $inname = "";
    }

    // Get just the filename part, not the directory part (if any):
    $inname = str_replace("\\", "/", $inname); // Any dos directories?
    $inname = basename($inname); // Just the filename part

    $inname = preg_replace("/[^-_a-zA-Z0-9.]/", "", $inname);
    // Safety: If that removed everything, just give it a random
    if (0 == strlen($inname)) {
        $inname = time() . rand(1000, 9999);
    }

    return ($inname);
}

function append_output_log(string $message): void
{
    global $outfile;
    if ($outfile) {
        file_put_contents($outfile, "$message\n", FILE_APPEND);
    }
}

class UploadError extends Exception
{
}

function process_uploaded_file(string $dirname): void
{
    global $allowed_extensions;

    // Do basic validation on the file before we do something with it
    // begin a series of validation tests
    try {
        $formid = UserInputs::$file_field_name;

        if (!isset($_FILES[$formid]) || !$_FILES[$formid]["name"]) {
            throw new UploadError("No file was uploaded");
        }

        // Report PHP's own upload errors, such as a file over the server's size limit.
        $upload_error = (int) $_FILES[$formid]['error'];
        if ($upload_error === UPLOAD_ERR_INI_SIZE || $upload_error === UPLOAD_ERR_FORM_SIZE) {
            throw new UploadError("Uploaded file is too large");
        }
        if ($upload_error !== UPLOAD_ERR_OK) {
            throw new UploadError("Upload failed (error $upload_error). Please try again.");
        }

        // get the information about the file
        $file_name = $_FILES[$formid]['name'];
        $file_size = $_FILES[$formid]['size'];
        $file_tmp = $_FILES[$formid]['tmp_name'];

        // lowercase the extension
        $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));

        // was a non-zero sized file uploaded?
        if ($file_size == 0) {
            throw new UploadError("Empty file was uploaded");
        }

        // do they claim it's an allowed type?
        if (!in_array($file_ext, $allowed_extensions, strict: true)) {
            throw new UploadError(
                sprintf("File must have a %s extension", join(" or ", $allowed_extensions))
            );
        }

        // If it's a zip, check every entry, and only if all pass extract
        // the archive one entry at a time.
        if ($file_ext == "zip") {
            $magic = (string) file_get_contents($file_tmp, false, null, 0, 4);
            if (!in_array($magic, ["PK\x03\x04", "PK\x05\x06"], strict: true)) {
                throw new UploadError("Uploaded file is not a zip file");
            }
            $zip_archive = new ZipArchive();
            $result = $zip_archive->open($file_tmp);
            if ($result === true) {
                validate_zip_entries($zip_archive);
                extract_zip_safely($zip_archive, $dirname);
                $zip_archive->close();
            } else {
                throw new UploadError("Unable to unzip uploaded file");
            }
        } else {
            // A single uploaded file gets the same content check as a zip entry.
            check_file_contents($file_tmp, $file_name);
        }

        // Move the file into place. If it's a zip it will keep both the zip
        // and the unzipped contents which have already been unzipped to $dirname
        $upfile1_name = fix_filename($_FILES[$formid]['name']);
        $final_filepath = $dirname . "/" . $upfile1_name;
        if (move_uploaded_file($file_tmp, $final_filepath) === false) {
            throw new UploadError("Error moving uploaded file to working directory");
        }
    } catch (Exception $e) {
        // Leave nothing from a rejected or failed upload in the public cache.
        delete_directory_contents($dirname);
        throw new UploadError("Error encountered uploading file: " . $e->getMessage());
    }
}

// Zip limits: at most 10,000 entries and 1 GB unpacked, counting real bytes.
const ZIP_MAX_ENTRIES = 10000;
const ZIP_MAX_BYTES = 1024 * 1024 * 1024;
const ZIP_MAX_RATIO = 100;        // checked once an entry unpacks past 64 KB
const ZIP_MAX_PATH = 1024;
const ZIP_MAX_NAME = 255;
const ZIP_MAX_DEPTH = 20;

// Book file types accepted inside a zip, by extension.
const ZIP_ALLOWED_EXTENSIONS = [
    'txt', 'htm', 'html', 'xhtml', 'css', 'jpg', 'jpeg', 'png', 'gif', 'svg',
    'ttf', 'otf', 'woff', 'woff2', 'mp3', 'mid', 'midi', 'm4a', 'ogg',
];
const ZIP_TEXT_EXTENSIONS = ['txt', 'htm', 'html', 'xhtml', 'css', 'svg'];
// Must not appear anywhere in a name, as in "file.php.jpg".
const ZIP_FORBIDDEN_EXTENSIONS = [
    'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps',
    'cgi', 'pl', 'py', 'rb', 'sh', 'exe', 'dll', 'so', 'htaccess', 'ini',
    'zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar',
];

/** Reject a zip with unsafe names, links, or file types before anything is written. */
function validate_zip_entries(ZipArchive $zip): void
{
    if ($zip->numFiles > ZIP_MAX_ENTRIES) {
        throw new UploadError("Zip has too many files (limit is " . ZIP_MAX_ENTRIES . ")");
    }
    $seen = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        $stat = $zip->statIndex($i);
        if ($stat === false || $stat['encryption_method'] !== 0) {
            throw new UploadError("Unreadable or encrypted zip entry: $name");
        }
        // Unix mode bits mark links and special files, whatever system made the zip.
        $opsys = 0;
        $attr = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && !in_array(($attr >> 16) & 0xF000, [0, 0x8000, 0x4000], true)) {
            throw new UploadError("Zip entry is a link or special file: $name");
        }

        $is_dir = str_ends_with($name, "/");
        $parts = explode("/", $is_dir ? substr($name, 0, -1) : $name);
        // ":" is rejected as well: on Windows it can start a drive path or an alternate data stream.
        $unsafe = $parts === [""] || strlen($name) > ZIP_MAX_PATH || str_contains($name, "\\") || str_contains($name, ":")
            || preg_match('/[\x00-\x1f\x7f]/', $name);
        if (count($parts) > ZIP_MAX_DEPTH) {
            throw new UploadError("Zip entry is nested too deeply: $name");
        }
        foreach ($parts as $part) {
            $unsafe = $unsafe || $part === "" || $part === "." || $part === ".." || strlen($part) > ZIP_MAX_NAME;
        }
        if ($unsafe) {
            throw new UploadError("Unsafe zip entry name: $name");
        }
        if ($is_dir || skip_zip_entry($name)) {
            continue;
        }

        $base = strtolower((string) end($parts));
        $pieces = explode(".", $base);
        // PHP turns a NUL byte in a stored name into a space, so ignore spaces here.
        $middles = array_map(fn ($piece) => str_replace(" ", "", $piece), array_slice($pieces, 1, -1));
        if (
            str_starts_with($base, ".") || str_ends_with($base, ".") || str_ends_with($base, " ") || count($pieces) < 2
            || !in_array(end($pieces), ZIP_ALLOWED_EXTENSIONS, true) || array_intersect($middles, ZIP_FORBIDDEN_EXTENSIONS)
        ) {
            throw new UploadError("Disallowed file in zip: $name");
        }
        $key = strtolower(join("/", $parts));
        if (isset($seen[$key])) {
            throw new UploadError("Duplicate file found in zip: $name");
        }
        $seen[$key] = true;
    }
}

/**
 * Extract a checked zip one entry at a time, checking sizes and contents while writing.
 * Each folder is confirmed to be inside $dirname, and existing files are never overwritten.
 */
function extract_zip_safely(ZipArchive $zip, string $dirname): void
{
    $root = realpath($dirname);
    if ($root === false) {
        throw new UploadError("Working directory is missing");
    }
    $total = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        // The page writes its own log to output.txt before extraction.
        if (skip_zip_entry($name) || $name === "output.txt") {
            continue;
        }
        $parts = explode("/", rtrim($name, "/"));
        $folder = $root;
        foreach (str_ends_with($name, "/") ? $parts : array_slice($parts, 0, -1) as $part) {
            $folder .= "/$part";
            if (!is_dir($folder) && !@mkdir($folder, 0755)) {
                throw new UploadError("Unable to create folder for zip entry: $name");
            }
            $real = realpath($folder);
            if ($real === false || !str_starts_with($real . "/", $root . "/")) {
                throw new UploadError("Zip entry would extract outside the working directory: $name");
            }
        }
        if (str_ends_with($name, "/")) {
            continue;
        }

        $target = $folder . "/" . end($parts);
        $in = @$zip->getStream($name);
        $out = @fopen($target, "xb"); // fails if anything already exists there
        if ($in === false || $out === false) {
            throw new UploadError("Unable to extract zip entry: $name");
        }
        $stat = $zip->statIndex($i);
        $compressed = $stat === false ? 0 : (int) $stat['comp_size'];
        $is_text = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ZIP_TEXT_EXTENSIONS, true);
        [$bytes, $head, $tail, $crc] = [0, "", "", hash_init("crc32b")];
        while (!feof($in)) {
            $data = @fread($in, 1024 * 1024);
            if ($data === false || fwrite($out, $data) !== strlen($data)) {
                throw new UploadError("Unable to extract zip entry: $name");
            }
            $head = strlen($head) < 512 ? substr($head . $data, 0, 512) : $head;
            hash_update($crc, $data);
            $bytes += strlen($data);
            $total += strlen($data);
            if ($total > ZIP_MAX_BYTES) {
                throw new UploadError("Zip contents are too large (limit is 1 GB uncompressed)");
            }
            // A recorded compressed size of 0 cannot be trusted unless the entry is stored, not compressed.
            $stored = $stat !== false && (int) $stat['comp_method'] === 0;
            if ($bytes > 64 * 1024 && !$stored && ($compressed === 0 || $bytes > $compressed * ZIP_MAX_RATIO)) {
                throw new UploadError("Zip entry expands too much: $name");
            }
            if ($is_text && str_contains($data, "\0")) {
                throw new UploadError("File contents do not match the extension: $name");
            }
            // Keep a few bytes from the previous chunk, so a tag split across chunks is still found.
            if ($is_text && stripos($tail . $data, "<?php") !== false) {
                throw new UploadError("File contents do not match the extension: $name");
            }
            $tail = substr($data, -4);
        }
        fclose($in);
        fclose($out);
        if ($stat === false || hexdec(hash_final($crc)) !== $stat['crc']) {
            throw new UploadError("Damaged file in zip: $name");
        }
        check_head_matches_extension($name, $head, $bytes);
        chmod($target, 0644);
    }
}

/** Check a single uploaded file's contents the way zip entries are checked. */
function check_file_contents(string $path, string $name): void
{
    $in = fopen($path, "rb");
    if ($in === false) {
        throw new UploadError("Unable to read uploaded file");
    }
    $is_text = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ZIP_TEXT_EXTENSIONS, true);
    [$size, $head, $tail] = [0, "", ""];
    while (!feof($in)) {
        $data = fread($in, 1024 * 1024);
        if ($data === false) {
            fclose($in);
            throw new UploadError("Unable to read uploaded file");
        }
        if ($is_text && (str_contains($data, "\0") || stripos($tail . $data, "<?php") !== false)) {
            fclose($in);
            throw new UploadError("File contents do not match the extension: $name");
        }
        $tail = substr($data, -4);
        $head = strlen($head) < 512 ? substr($head . $data, 0, 512) : $head;
        $size += strlen($data);
    }
    fclose($in);
    check_head_matches_extension($name, $head, $size);
}

/** Check that a file's first bytes match its extension, and that text is not PHP code. */
function check_head_matches_extension(string $name, string $head, int $size): void
{
    $signatures = [
        'jpg' => "\xFF\xD8\xFF", 'jpeg' => "\xFF\xD8\xFF", 'png' => "\x89PNG\r\n\x1A\n", 'gif' => ["GIF87a", "GIF89a"],
        'ttf' => ["\x00\x01\x00\x00", "true", "ttcf"], 'otf' => ["OTTO", "\x00\x01\x00\x00"],
        'woff' => "wOFF", 'woff2' => "wOF2", 'ogg' => "OggS", 'mid' => "MThd", 'midi' => "MThd",
    ];
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($size === 0) {
        return;
    }
    $matches = true;
    if (isset($signatures[$extension])) {
        $matches = false;
        foreach ((array) $signatures[$extension] as $signature) {
            $matches = $matches || str_starts_with($head, $signature);
        }
    } elseif ($extension === 'mp3') {
        $matches = str_starts_with($head, "ID3") || (strlen($head) > 1 && $head[0] === "\xFF" && (ord($head[1]) & 0xE0) === 0xE0);
    } elseif ($extension === 'm4a') {
        $matches = substr($head, 4, 4) === "ftyp";
    }
    // Any file, whatever its type, must not contain PHP code.
    if (!$matches || stripos($head, "<?php") !== false) {
        throw new UploadError("File contents do not match the extension: $name");
    }
}

/** macOS resource forks and Finder metadata, which locate_file_for_ebookmaker() already ignores. */
function skip_zip_entry(string $name): bool
{
    $parts = explode("/", rtrim($name, "/"));
    return $parts[0] === "__MACOSX" || end($parts) === ".DS_Store";
}

/** Remove everything inside a directory, keeping the directory itself. */
function delete_directory_contents(string $dirname): void
{
    if (!is_dir($dirname)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dirname, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
}

function locate_file_for_ebookmaker(string $dirname): ?string
{
    // We'll get all files but . and ..:
    $dir = new RecursiveDirectoryIterator($dirname, RecursiveDirectoryIterator::SKIP_DOTS);

    // This populates array $files:
    $files = new RecursiveIteratorIterator($dir);

    // Order of the directory listing is arbitrary. We want to capture
    // .html, .htm, .xhtml, and .txt in priority order, taking the last of each
    // we find:
    $basename_txt = null;
    $basename_htm = null;
    $basename_html = null;
    $basename_xhtml = null;

    foreach ($files as $file) {
        // skip __MACOSX resource fork contents
        if (stripos($file->getPath(), "__MACOSX") !== false) {
            continue;
        }

        $extension = strtolower($file->getExtension());
        if ($extension == "txt" && $file->getFilename() != "output.txt") {
            $basename_txt = $file->getPathname();
        } elseif ($extension == "htm") {
            $basename_htm = $file->getPathname();
        } elseif ($extension == "html") {
            $basename_html = $file->getPathname();
        } elseif ($extension == "xhtml") {
            $basename_xhtml = $file->getPathname();
        }
    }

    // return the first non-null value or null if none are found
    return $basename_html ?? $basename_htm ?? $basename_xhtml ?? $basename_txt;
}

function validate_html(string $basename): void
{
    global $validator, $outfile;

    //#### Figure out HTML version if needed, and generate output for user:
    $not_html5 = 0;
    $lower_basename = strtolower($basename);
    if (str_ends_with($lower_basename, ".html") || str_ends_with($lower_basename, ".htm")) {
        // Did we get HTML5? Look at the first line:
        $tmpin = fopen($basename, "r");
        if ($tmpin == false) {
            throw new RuntimeException("Error opening file $basename for validation.");
        }
        $line = fgets($tmpin);
        $regex = '/<\!DOCTYPE html/i';
        if (! preg_match($regex, $line)) {
            $not_html5 = 1;
        }
        // We also need to look for xhtml in the doctype line:
        $regex = '/xhtml/i';
        if (preg_match($regex, $line)) {
            $not_html5 = 1;
        }
        fclose($tmpin);

        // We got HTML5. Validate it:
        if ($not_html5 == 0) {
            echo "<p style='color: green'>Validating your uploaded file...</p>";
            append_output_log("Validating your uploaded file");
            // TODO: what should we do if the validator fails? Log it? Error out?
            $args = [
                $validator,  // trusted input
                escapeshellarg($basename),
                ">>",
                escapeshellarg($outfile),
                "2>&1",
            ];
            system(join(" ", $args), $retval);
            append_output_log("Validation complete");
        }
    }

    if ($not_html5 || str_ends_with($lower_basename, "xhtml")) {
        echo <<<EOPARA
            <p style='color: blue'>Your HTML does not seem to be HTML version
            5. Be sure to run the appropriate validator, probably the W3C's
            <a href="https://validator.w3.org">legacy HTML &amp; CSS
            validator</a>.</p>
            EOPARA;

        append_output_log("--- HTML validation not done");
        append_output_log("HTML validation not done since your source is not HTML5.");
        append_output_log("You must use a validator such as https://validator.w3.org in addition to ebookmaker");
        append_output_log("---");
    }
}

/** @return array{int, string} */
function run_ebookmaker(
    string $input_path,
    string $output_dir,
    string $logfile
): array {
    global $prog;

    $ebookmaker_log = "$output_dir/ebookmaker.log";

    // Options to ebookmaker:
    $opts = [
        "--verbose",
        "--validate",
        "--max-depth", 3,
        "--output-dir", $output_dir,
    ];

    // a second --verbose will give DEBUG-level messages
    if (UserInputs::$debug_verbosity) {
        $opts[] = "--verbose";
    }

    foreach (UserInputs::$make_formats as $format) {
        $opts[] = "--make";
        $opts[] = escapeshellarg(trim($format));
    }

    // required argument
    $opts[] = "--ebook";
    if (UserInputs::$ebook_number) {
        $opts[] = escapeshellarg(UserInputs::$ebook_number);
    } else {
        $opts[] = 10001; // Required
    }
    if (UserInputs::$title) {
        $opts[] = "--title";
        $opts[] = escapeshellarg(UserInputs::$title);
    }
    if (UserInputs::$author) {
        $opts[] = "--author";
        $opts[] = escapeshellarg(UserInputs::$author);
    }

    $gopts = join(" ", $opts);

    // Run ebookmaker
    echo "<p><span style='color: green'>Running ebookmaker</span>: ";
    echo "<tt>ebookmaker $gopts file://$input_path\n</tt>\n";
    echo "</p>";

    append_output_log("\n");
    append_output_log("--- Starting ebookmaker processing");
    system("$prog --version >> $logfile", $retval);
    if ($retval) {
        // if we can't run a basic --version something is very wrong and we should stop
        throw new RuntimeException("Error running ebookmaker version check.");
    }
    append_output_log("Command: ebookmaker $gopts file://$input_path");
    $args = [
        $prog,  // trusted input
        $gopts,  // pre-escaped inputs
        escapeshellarg("file://$input_path"),
        ">>",
        escapeshellarg($ebookmaker_log),
        "2>&1",
    ];
    system(join(" ", $args), $retval);
    // put the contents of the ebookmaker.log file into output.txt
    file_put_contents($logfile, file_get_contents($ebookmaker_log), FILE_APPEND);
    append_output_log("--- ebookmaker complete");

    return [$retval, $ebookmaker_log];
}

function output_json_response(string $data, int $response_code = 200): never
{
    // drop the output buffer we've been storing to prevent errant output
    // from violating the JSON response
    ob_end_clean();

    http_response_code($response_code);
    echo $data;
    exit();
}

function return_json_response(string $url_basedir, string $ebookmaker_log): void
{
    // NOT: data in this dictionary should be considered an API and changed
    // with care!
    $data = [
        "output_dir" => $url_basedir,
        "output_log" => "$url_basedir/output.txt",
        "ebookmaker_log" => "$url_basedir/ebookmaker.log",
    ];

    // Parse the ebookmaker_log file for generated artifacts so
    // we can return them in the output for easy download.
    // Requires ebookmaker 0.13.7 or later.
    $output_artifacts = [];
    $fh = fopen($ebookmaker_log, "r");
    if ($fh) {
        while (($line = fgets($fh)) !== false) {
            $matches = null;
            if (preg_match('/:([\w\.]+) output in (.+)$/', $line, $matches)) {
                $output_artifacts[$matches[1]] = "$url_basedir/" . $matches[2];
            }
        }
        fclose($fh);
    }
    if ($output_artifacts) {
        $data["output_artifacts"] = $output_artifacts;
    }

    $response = json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    output_json_response($response, 200);
}

function json_exception_handler(Throwable $exception): void
{
    $response = json_encode(
        ["error" => $exception->getMessage()],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    append_output_log("JSON interface encountered an exception: " . $exception->getMessage());

    output_json_response($response, 500);
}

function html_exception_handler(Throwable $exception): void
{
    echo "<p style='color: red'>\n";
    echo htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8');
    echo "\n</p>";

    append_output_log("Web interface encountered an exception: " . $exception->getMessage());
}
