<?php

//
// Zip upload checks shared by the upload pages.
//
// validate_zip_entries() checks every entry's name, type and contents rules
// before anything is written. extract_zip_safely() then extracts one entry at
// a time, checking sizes and contents while writing. Both throw UploadError.
//

if (!class_exists("UploadError")) {
    class UploadError extends Exception
    {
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
        if (skip_zip_entry($name) || strtolower($name) === "output.txt") {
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
            if (is_resource($in)) {
                fclose($in);
            }
            throw new UploadError("Unable to extract zip entry: $name");
        }
        try {
            [$stat, $bytes, $head, $crc] = copy_zip_entry($zip, $i, $in, $out, $name, $total);
        } finally {
            // Close both files even when a check above rejects the entry.
            fclose($in);
            fclose($out);
        }
        if ($stat === false || hexdec(hash_final($crc)) !== $stat['crc']) {
            throw new UploadError("Damaged file in zip: $name");
        }
        check_head_matches_extension($name, $head, $bytes);
        chmod($target, 0644);
    }
}

/**
 * Copy one zip entry to an open file, checking sizes and text contents while writing.
 * $total is the byte count for the whole zip so far, updated here.
 * Returns the entry's stat data, bytes written, first 512 bytes, and CRC hash.
 *
 * @param resource $in
 * @param resource $out
 * @return array{0: array<string, int|string>|false, 1: int, 2: string, 3: \HashContext}
 */
function copy_zip_entry(ZipArchive $zip, int $i, $in, $out, string $name, int &$total): array
{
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
    return [$stat, $bytes, $head, $crc];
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
