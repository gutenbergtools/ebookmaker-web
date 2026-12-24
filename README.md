# ebookmaker-web
This is the simple web-based front-end for ebookmaker found at
https://ebookmaker.pglaf.org/

## Deployment

Clone this repo somewhere accessible to your web server.

Create a place for the ebookmaker output. This needs to be accessible from
the web and writeable by the web server. A common location is `./cache/`.
ebookmaker-web will create a subdirectory for each upload in this location
and the web server should be configured to show filesystem contents for
these subdirectories (for Apache, `Options Indexes`). To prevent users from
seeing the full list of subdirectories you can create an empty
`./cache/index.htm` file.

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

## Running ebookmaker with Docker

Rather than installing ebookmaker and the dependencies directly on the host,
you can use the included docker image in `docker/` and have `ebookmaker-web`
run them in the container. It's recommended that you use a rootless docker
install as the web server for further protection.

```bash
# become the www-data user
sudo machinectl shell www-data@

# build the docker image with the desired ebookmaker version
cd docker/
docker build --tag ebookmaker:latest --build-arg EBOOKMAKER_VERSION=0.14.8 .
```

Your `config.php` file will then look something like this:
```php
<?php
// Directory to place ebookmaker output
$tmpdir = "/htdocs/ebookmaker/cache";

// URL to access ebookmaker output. $mybaseurl/cache/ should point to $tmpdir
// and be accessible from the web.
$mybaseurl = "https://ebookmaker.pglaf.org";

// Base docker command
$docker_run = "docker run --rm --network none --cap-drop ALL --security-opt no-new-privileges --user 0:0 -v $tmpdir:$tmpdir ebookmaker:latest";

// Command to run ebookmaker
$prog = "$docker_run ebookmaker";

// Command to run HTML validator
$validator = "$docker_run /opt/java-runtime/bin/java -jar /opt/vnu/vnu.jar";

// tool versions to display to the user
$ebookmaker_version = "0.14.8";
$validator_version = "26.12.22";
$epubcheck_version = "5.4.0";
```
