# ebookmaker docker image

This is a lightweight container with ebookmaker, Calibre, EpubCheck and the
Nu HTML validator.

## Build

Build the docker images with the desired version of ebookmaker.

```bash
docker build --tag ebookmaker:latest --build-arg EBOOKMAKER_VERSION=0.14.8 .
```

## Run

To confirm it's working:
```bash
docker run --rm --network none --cap-drop ALL --security-opt no-new-privileges --user 0:0 \
    ebookmaker:latest \
    ebookmaker --version
```

To build a book:
```bash
docker run --rm --network none --cap-drop ALL --security-opt no-new-privileges --user 0:0 \
    -v /path/to/book-folder:/job ebookmaker:latest \
    ebookmaker --verbose --validate --max-depth 3 \
        --output-dir /job/out \
        --make epub3 --ebook 9999 \
        file://job/book.html
```

`--user 0:0` is for rootless Docker and makes the new files yours.
Use one of these in its place if that is not your setup:

| Setup | Replace `--user 0:0` with |
| --- | --- |
| Docker set up with sudo | `--user "$(id -u):$(id -g)"` |
| Podman, and write `/job:Z` instead of `/job` | `--userns=keep-id:uid=65532,gid=65532` |

## Requirements

Docker or Podman on a 64 bit x86 machine, and about 2.5 GB of free disk space.
