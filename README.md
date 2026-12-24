# ebookmaker-web
This is the simple web-based front-end for ebookmaker found at
https://ebookmaker.pglaf.org/

## Deployment

Clone this repo somewhere accessible to your web server.

Create a place for the ebookmaker output. This needs to be accessible from
the web and writeable by the web server. A common location is `./cache/`.
ebookmaker-web will create a subdirectory for each upload in this location
and the web server may be configured to show filesystem contents for
these subdirectories (for Apache, `Options Indexes`). To prevent users from
seeing the full list of subdirectories you can create an empty
`./cache/index.htm` file. Directory listings are optional; see the cache
configuration below.

The upload checks need the PHP `fileinfo` and `zip` extensions, which are
enabled by default in most PHP builds.

The checks on this side only protect the server: a zip is refused if any entry
is not a regular file or folder (symlinks, FIFOs, devices, sockets, and other
special files), has an unsafe name, or if it has too many files or folders, or
expands too much. Whether a file's contents match its name is checked by
ebookmaker, so use an ebookmaker version that includes those checks.

The cache holds uploaded files, so configure the web server to serve them
only as plain files. Nothing in the cache may run as code, change the
server configuration, or run script in the browser.

Directory listings stay on for the cache, because the result page links to
each job folder and relies on the listing to show the files. The empty
`cache/index.htm` described above keeps the list of job folders hidden.

For Apache, with `mod_headers` enabled:

```apache
<Directory "/htdocs/ebookmaker/cache">
    # Serve files as they are: no CGI, server-side includes or .htaccess.
    AllowOverride None
    Options -ExecCGI -Includes +Indexes -FollowSymLinks
    RemoveHandler .php .phtml .pht .php3 .php4 .php5 .php7 .php8 .phps .phar .shtml .cgi .pl .py
    RemoveType .php .phtml .pht .php3 .php4 .php5 .php7 .php8 .phps .phar .shtml

    # Stop browsers guessing file types or running script from uploaded files.
    Header always set X-Content-Type-Options "nosniff"
    Header always set Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self'; media-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; sandbox allow-same-origin allow-downloads"
</Directory>

# With PHP-FPM, PHP must be disabled in a Location, not a Directory,
# because FilesMatch and If are applied after Directory. The <If true> is
# needed when the php-fpm handler is itself set inside <If>, and is
# harmless with Debian's default php-fpm configuration.
<Location /cache>
    <If true>
        SetHandler none
    </If>
</Location>
```

If the site runs mod_php instead of PHP-FPM, add `php_flag engine off`
inside the `Directory` block. Do not use `php_flag` with PHP-FPM, where it
returns an error.

For nginx, never pass anything under `/cache/` to PHP-FPM. The `^~` on the
`/cache/` location makes nginx skip every regular-expression location for
these files, including any `location ~ \.php$` block that hands files to
PHP-FPM, so they are only ever served as files. The `index` line makes nginx
serve `cache/index.htm` in place of the folder list:

```nginx
location ^~ /cache/ {
    autoindex on;
    index index.htm;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self'; media-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; sandbox allow-same-origin allow-downloads" always;
    try_files $uri $uri/ =404;
}
```

`script-src 'none'` and `sandbox` stop script in uploaded files. The other
sources let a book's own images, styles, fonts and audio still show when
someone opens its HTML from the cache, and `allow-downloads` lets files be
saved from the folder listing.

Install [ebookmaker](https://github.com/gutenbergtools/ebookmaker) and its
dependencies and make it accessible to run as the web server.

Configure `ebookmaker-web` by creating a `config.php` file in the base
directory setting the following variables to match your environment.
```php
<?php
// Directory to place ebookmaker output
$tmpdir = "/htdocs/ebookmaker/cache";

// URL to access ebookmaker output. $mybaseurl/cache/ should point to $tmpdir
// and be accessible from the web.
$mybaseurl = "https://ebookmaker.pglaf.org";

// Command to run ebookmaker
$prog = "/path/to/venv/bin/ebookmaker";

// Command to run HTML validator
$validator = "/usr/bin/java -jar /usr/local/bin/vnu.jar --verbose --stdout";

// tool versions to display to the user
$ebookmaker_version = "0.13.4";
$validator_version = "24.7.30";
$epubcheck_version = "5.2.1";
```

Create a crontab to clean up the contents of `$tmpdir`, periodically deleting
directories and files older than a certain period of time (eg 3 days). For example,

```
10 5 * * * /usr/bin/find /data/htdocs/ebookmaker/cache/ -maxdepth 1 -ctime +3 -type d -print | /usr/bin/xargs /bin/rm -rf {} \;
```
