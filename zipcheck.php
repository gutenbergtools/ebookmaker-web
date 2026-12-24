<?php

//
// Zip upload checks shared by the upload pages.
//
// validate_zip_entries() checks every entry's name before anything is written,
// and caps the number of files and folders. Only then does extract_zip_safely()
// extract one entry at a time, checking sizes while writing. Both throw
// UploadError.
//
// These checks protect the server. Whether a file's contents match its name is
// left to ebookmaker, which checks every file it opens.
//

if (!class_exists("UploadError")) {
    class UploadError extends Exception
    {
    }
}

// Zip limits: at most 10,000 entries, 1,000 folders and 1 GB unpacked, counting
// real bytes.
const ZIP_MAX_ENTRIES = 10000;
const ZIP_MAX_DIRS = 1000;
const ZIP_MAX_BYTES = 1024 * 1024 * 1024;
const ZIP_MAX_RATIO = 100;        // checked once an entry unpacks past 64 KB
const ZIP_MAX_PATH = 1024;
const ZIP_MAX_NAME = 255;
const ZIP_MAX_DEPTH = 20;

// Final extensions must not be server-side scripts, executables, server
// configuration files, or nested archives, which are never unpacked here.
const ZIP_FORBIDDEN_EXTENSIONS = [
    'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps',
    'cgi', 'pl', 'py', 'rb', 'sh', 'shtml', 'exe', 'dll', 'so', 'htaccess', 'ini',
    'zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar',
];

/** Reject a zip with unsafe names, links, or too many files or folders before anything is written. */
function validate_zip_entries(ZipArchive $zip): void
{
    if ($zip->numFiles > ZIP_MAX_ENTRIES) {
        throw new UploadError("Zip has too many files (limit is " . ZIP_MAX_ENTRIES . ")");
    }
    $seen = [];
    $folders = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false) {
            throw new UploadError("Unable to read zip entry name");
        }
        $stat = $zip->statIndex($i);
        if ($stat === false || $stat['encryption_method'] !== 0) {
            throw new UploadError("Unreadable or encrypted zip entry: $name");
        }
        // The top 16 bits hold the Unix file mode. 0x4000 is a directory and
        // 0x8000 a regular file; reject links, FIFOs, sockets, devices, and any
        // other type. Zero is accepted for zips with no Unix mode bits, as on Windows.
        $opsys = 0;
        $attr = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && !in_array(($attr >> 16) & 0xF000, [0, 0x8000, 0x4000], true)) {
            throw new UploadError("Zip entry is a link or special file: $name");
        }

        $is_dir = str_ends_with($name, "/");
        $parts = explode("/", rtrim($name, "/"));
        // Control characters are rejected because NUL can truncate a path and
        // newlines can forge log lines; other controls can hide characters in listings.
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
        if (skip_zip_entry($name)) {
            continue;
        }

        // Count every folder the entry creates, so "a/b/c.txt" adds three.
        $prefix = "";
        foreach ($is_dir ? $parts : array_slice($parts, 0, -1) as $part) {
            $prefix .= "$part/";
            $folders[$prefix] = true;
        }
        if ($is_dir) {
            continue;
        }

        if (!is_allowed_zip_file_name(end($parts))) {
            throw new UploadError("Disallowed file in zip: $name");
        }
        // Lower case catches names that collide on case-insensitive filesystems.
        $key = strtolower(join("/", $parts));
        if (isset($seen[$key])) {
            throw new UploadError("Duplicate file found in zip: $name");
        }
        $seen[$key] = true;
    }
    if (count($folders) > ZIP_MAX_DIRS) {
        throw new UploadError("Zip has too many folders (limit is " . ZIP_MAX_DIRS . ")");
    }
}

/**
 * Whether a file name is safe to keep in the public cache: not hidden and with
 * at most one dot, so another extension cannot hide behind the final one.
 */
function is_safe_file_name(string $base): bool
{
    return !str_starts_with($base, ".")
        && !str_ends_with($base, ".")
        && !str_ends_with($base, " ")
        && substr_count($base, ".") <= 1;
}

/** Whether a zip entry's file name is safe to extract into the public cache. */
function is_allowed_zip_file_name(string $base): bool
{
    if (!is_safe_file_name($base)) {
        return false;
    }
    $extension = strtolower(pathinfo($base, PATHINFO_EXTENSION));
    // PHP turns a NUL byte in a stored name into a space, so ignore spaces here.
    return !in_array(str_replace(" ", "", $extension), ZIP_FORBIDDEN_EXTENSIONS, true);
}

/**
 * Extract a checked zip one entry at a time, checking sizes while writing.
 * Each folder is confirmed to be inside $dirname, and existing files are never overwritten.
 */
function extract_zip_safely(ZipArchive $zip, string $dirname): void
{
    $root = realpath($dirname);
    if ($root === false) {
        throw new UploadError("Working directory is missing");
    }
    $bytes_extracted = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false) {
            throw new UploadError("Unable to read zip entry name");
        }
        // The page writes its own log to output.txt before extraction.
        if (skip_zip_entry($name) || strtolower($name) === "output.txt") {
            continue;
        }
        $is_dir = str_ends_with($name, "/");
        $parts = explode("/", rtrim($name, "/"));
        $file_name = $is_dir ? "" : array_pop($parts);
        $folder = $root;
        foreach ($parts as $part) {
            $folder .= "/$part";
            if (!is_dir($folder) && !@mkdir($folder, 0755)) {
                throw new UploadError("Unable to create folder for zip entry: $name");
            }
            $real = realpath($folder);
            if ($real === false || !str_starts_with($real . "/", $root . "/")) {
                throw new UploadError("Zip entry would extract outside the working directory: $name");
            }
        }
        if ($is_dir) {
            continue;
        }

        $target = $folder . "/" . $file_name;
        $in = @$zip->getStream($name);
        $out = @fopen($target, "xb"); // fails if anything already exists there
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            throw new UploadError("Unable to extract zip entry: $name");
        }
        try {
            [$stat, $crc] = copy_zip_entry($zip, $i, $in, $out, $name, $bytes_extracted);
        } finally {
            // Close both files even when a check above rejects the entry.
            fclose($in);
            fclose($out);
        }
        if (hexdec(hash_final($crc)) !== $stat['crc']) {
            throw new UploadError("Damaged file in zip: $name");
        }
        chmod($target, 0644);
    }
}

/**
 * Copy one zip entry to an open file, checking sizes while writing.
 * $bytes_extracted is the byte count for the whole zip so far, updated here.
 * Returns the entry's stat data and CRC hash.
 *
 * @param resource $in
 * @param resource $out
 * @return array{0: array<string, int|string>, 1: \HashContext}
 */
function copy_zip_entry(ZipArchive $zip, int $i, $in, $out, string $name, int &$bytes_extracted): array
{
    $stat = $zip->statIndex($i);
    if ($stat === false) {
        throw new UploadError("Unable to read zip entry: $name");
    }
    $compressed = (int) $stat['comp_size'];
    // Count bytes actually copied; sizes recorded in the zip can be forged.
    // ZipArchive does not report CRC errors while reading, so compute it here.
    [$entry_bytes, $crc] = [0, hash_init("crc32b")];
    while (!feof($in)) {
        $data = @fread($in, 1024 * 1024);
        if ($data === false || fwrite($out, $data) !== strlen($data)) {
            throw new UploadError("Unable to extract zip entry: $name");
        }
        hash_update($crc, $data);
        $length = strlen($data);
        $entry_bytes += $length;
        $bytes_extracted += $length;
        if ($bytes_extracted > ZIP_MAX_BYTES) {
            throw new UploadError("Zip contents are too large (limit is 1 GB uncompressed)");
        }
        // A recorded compressed size of 0 cannot be trusted unless the entry is stored, not compressed.
        $stored = (int) $stat['comp_method'] === 0;
        // The ratio check stops a zip bomb before it reaches the total byte limit.
        if ($entry_bytes > 64 * 1024 && !$stored && ($compressed === 0 || $entry_bytes > $compressed * ZIP_MAX_RATIO)) {
            throw new UploadError("Zip entry expands too much: $name");
        }
    }
    return [$stat, $crc];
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
        $path = $item->getPathname();
        if ($item->isDir() && !$item->isLink()) {
            if (!@rmdir($path)) {
                throw new UploadError("Unable to remove folder: $path");
            }
        } elseif (!@unlink($path)) {
            throw new UploadError("Unable to remove file: $path");
        }
    }
}
