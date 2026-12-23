<?php

//
// File validation shared by the upload pages.
//
// check_file_type() uses PHP's fileinfo extension, which identifies a file
// from its contents, and rejects a file whose contents do not match its
// extension or whose type is not a book file type. It can be used on its own,
// without the zip checks in zipcheck.php.
//

if (!class_exists("UploadError")) {
    class UploadError extends Exception
    {
    }
}

// Media types that fileinfo may report for each book file extension.
// text/plain is accepted for text types because fileinfo reports it for CSS,
// for short text files, and for text in encodings other than UTF-8.
const FILE_TYPES_BY_EXTENSION = [
    'txt' => ['text/plain'],
    // HTML that starts with an XML declaration is reported as XML.
    'htm' => ['text/html', 'text/plain', 'text/xml', 'application/xml', 'application/xhtml+xml'],
    'html' => ['text/html', 'text/plain', 'text/xml', 'application/xml', 'application/xhtml+xml'],
    'xhtml' => ['text/html', 'application/xhtml+xml', 'text/xml', 'application/xml', 'text/plain'],
    'xht' => ['text/html', 'application/xhtml+xml', 'text/xml', 'application/xml', 'text/plain'],
    'mobile' => ['text/html', 'application/xhtml+xml', 'text/xml', 'application/xml', 'text/plain'],
    'css' => ['text/css', 'text/plain'],
    'svg' => ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'],
    'rst' => ['text/plain', 'text/x-rst'],
    'xml' => ['text/xml', 'application/xml', 'text/plain'],
    'md' => ['text/plain', 'text/markdown'],
    'musicxml' => ['text/xml', 'application/xml', 'application/vnd.recordare.musicxml+xml', 'text/plain'],
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'jfif' => ['image/jpeg'],
    'png' => ['image/png'],
    'gif' => ['image/gif'],
    'bmp' => ['image/bmp', 'image/x-ms-bmp'],
    'ttf' => ['font/sfnt', 'font/ttf', 'application/x-font-ttf', 'application/font-sfnt'],
    'otf' => ['font/otf', 'font/sfnt', 'application/vnd.ms-opentype', 'application/x-font-otf'],
    'woff' => ['font/woff', 'application/font-woff'],
    'woff2' => ['font/woff2'],
    'mp3' => ['audio/mpeg'],
    'mid' => ['audio/midi', 'audio/x-midi'],
    'midi' => ['audio/midi', 'audio/x-midi'],
    'ogg' => ['audio/ogg', 'application/ogg', 'video/ogg'],
    'oga' => ['audio/ogg', 'application/ogg', 'video/ogg'],
    'wav' => ['audio/x-wav', 'audio/wav', 'audio/vnd.wave'],
    // A compressed MusicXML file is a zip archive, which fileinfo reports as application/zip.
    'mxl' => ['application/zip', 'application/vnd.recordare.musicxml'],
    'pdf' => ['application/pdf'],
];

// Text types, which are also checked for binary or UTF-16 encoding and PHP code.
const FILE_TEXT_EXTENSIONS = ['txt', 'htm', 'html', 'xhtml', 'xht', 'mobile', 'css', 'svg', 'rst', 'xml', 'md', 'musicxml'];

/** Whether a file name has a text book type, such as .html or .css. */
function is_text_file(string $name): bool
{
    return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), FILE_TEXT_EXTENSIONS, true);
}

/**
 * Reject a file whose contents do not match its extension.
 * $name is the file name as uploaded; $path is where the file is stored.
 */
function check_file_type(string $path, string $name): void
{
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!isset(FILE_TYPES_BY_EXTENSION[$extension])) {
        throw new UploadError("Disallowed file type: $name");
    }
    if (filesize($path) === 0) {
        return; // empty files have no contents to identify
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detected = $finfo->file($path);
    if ($detected === false || !in_array($detected, FILE_TYPES_BY_EXTENSION[$extension], true)) {
        $shown = $detected === false ? "unknown" : $detected;
        throw new UploadError("File contents ($shown) do not match the extension: $name");
    }
    if (is_text_file($name)) {
        check_text_contents($path, $name);
    }
}

/**
 * Reject a text file that is binary or contains PHP code.
 * fileinfo reports the encoding, and PHP's own tokenizer finds PHP tags,
 * including <?= ?>, without mistaking an <?xml declaration for PHP.
 */
function check_text_contents(string $path, string $name): void
{
    // Book text is UTF-8 or a single-byte encoding. fileinfo reports "binary"
    // for binary data, and utf-16le or utf-16be for UTF-16.
    $finfo = new finfo(FILEINFO_MIME_ENCODING);
    $encoding = (string) $finfo->file($path);
    if ($encoding === "binary" || str_starts_with($encoding, "utf-16")) {
        throw new UploadError("File contents do not match the extension: $name");
    }
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new UploadError("Unable to read uploaded file");
    }
    foreach (token_get_all($contents) as $token) {
        if (!is_array($token)) {
            continue;
        }
        $is_php = $token[0] === T_OPEN_TAG_WITH_ECHO
            || ($token[0] === T_OPEN_TAG && stripos($token[1], "<?php") === 0);
        if ($is_php) {
            throw new UploadError("File contents do not match the extension: $name");
        }
    }
}
