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
    'htm' => ['text/html', 'text/plain'],
    'html' => ['text/html', 'text/plain'],
    'xhtml' => ['text/html', 'application/xhtml+xml', 'text/xml', 'application/xml', 'text/plain'],
    'css' => ['text/css', 'text/plain'],
    'svg' => ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'],
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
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
    'wav' => ['audio/x-wav', 'audio/wav', 'audio/vnd.wave'],
    // A compressed MusicXML file is a zip archive, which fileinfo reports as application/zip.
    'mxl' => ['application/zip', 'application/vnd.recordare.musicxml'],
    'pdf' => ['application/pdf'],
];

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
}
