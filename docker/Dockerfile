# ebookmaker image.
# kindle and kf8 files. Ships Calibre, EpubCheck and the Nu HTML validator.
# Calibre is installed with its own installer, see
# https://calibre-ebook.com/download_linux

# Versions
ARG EBOOKMAKER_VERSION=0.14.8
ARG EPUBCHECK_VERSION=5.4.0
ARG EPUBCHECK_SHA256=33350c61038e71dfb3d45a76aed04bf5481e6d5500cb780f6e98db8bbd15a28c
ARG CALIBRE_VERSION=9.21.0
ARG CALIBRE_INSTALLER_SHA256=8d35dcca806a80aa4bdfc69ddb151c5d0f277ad9aefb80e9941fae2f287d9bc4

ARG PYTHON_IMAGE=docker.io/library/python:3.12-slim-trixie@sha256:df5f432ededef71dda688441d1e57f631b2427541ac6cce5cf65da41745d3f76
ARG JAVA_IMAGE=docker.io/library/eclipse-temurin:21-jdk-jammy@sha256:22f88be5b263ffcbe2e2d70eeea13478a6010736146194f0bfb7f68d91d5bbf1


# Small Java runtime plus both validators.
FROM ${JAVA_IMAGE} AS java-runtime
ARG EPUBCHECK_VERSION
ARG EPUBCHECK_SHA256
RUN apt-get update \
     && apt-get install -y --no-install-recommends ca-certificates curl unzip \
     && rm -rf /var/lib/apt/lists/*

RUN curl -fsSL -o /tmp/epubcheck.zip \
          "https://github.com/w3c/epubcheck/releases/download/v${EPUBCHECK_VERSION}/epubcheck-${EPUBCHECK_VERSION}.zip" \
     && echo "${EPUBCHECK_SHA256}  /tmp/epubcheck.zip" | sha256sum -c - \
     && mkdir -p /opt/epubcheck \
     && unzip -q /tmp/epubcheck.zip -d /tmp \
     && mv /tmp/epubcheck-${EPUBCHECK_VERSION}/* /opt/epubcheck/ \
     && curl -fsSL -o /opt/vnu.jar \
          "https://github.com/validator/validator/releases/download/latest/vnu.jar" \
     && jlink \
          --add-modules java.base,java.compiler,java.datatransfer,java.desktop,java.instrument,java.logging,java.management,java.naming,java.net.http,java.prefs,java.rmi,java.scripting,java.security.jgss,java.security.sasl,java.sql,java.transaction.xa,java.xml,java.xml.crypto,jdk.charsets,jdk.crypto.ec,jdk.localedata,jdk.unsupported,jdk.zipfs \
          --strip-debug \
          --no-man-pages \
          --no-header-files \
          --compress=2 \
          --output /opt/java-runtime \
     && /opt/java-runtime/bin/java -jar /opt/epubcheck/epubcheck.jar --version \
     && /opt/java-runtime/bin/java -jar /opt/vnu.jar --version


# Final image based on python image
FROM ${PYTHON_IMAGE} AS runtime

# Calibre brings its own copy of Qt but relies on the system for the libraries
# Qt needs, so Debian's Qt 6 runtime goes in and apt keeps that set complete.
# libcairo2, fonts-noto-cjk, and fonts-noto are needed by the cover drawing
# code in libgutenberg, which ebookmaker uses.
RUN apt-get update \
     && apt-get install -y --no-install-recommends \
          ca-certificates wget xz-utils xdg-utils \
          libqt6gui6 libqt6widgets6 qt6-qpa-plugins \
          libcairo2 fonts-noto-cjk fonts-noto \
     && rm -rf /var/lib/apt/lists/*

RUN groupadd --gid 65532 ebookmaker \
     && useradd --uid 65532 --gid 65532 --home-dir /tmp --no-create-home --shell /usr/sbin/nologin ebookmaker

# Calibre, installed into /opt/calibre with the official binary installer.
# The installer checks its own download against calibre's published signature.
# isolated=y keeps everything inside that folder.
ARG CALIBRE_VERSION
ARG CALIBRE_INSTALLER_SHA256
RUN wget -nv -O /tmp/linux-installer.sh https://download.calibre-ebook.com/linux-installer.sh \
     && echo "${CALIBRE_INSTALLER_SHA256}  /tmp/linux-installer.sh" | sha256sum -c - \
     && sh /tmp/linux-installer.sh install_dir=/opt isolated=y version=${CALIBRE_VERSION} \
     && rm -rf /tmp/linux-installer.sh /tmp/calibre-installer-cache

# Install requested ebookmaker version and precompile into bytecode
ARG EBOOKMAKER_VERSION
RUN python -m venv /opt/venv \
     && /opt/venv/bin/pip install --no-cache-dir \
          setuptools==84.2.1 \
          ebookmaker==${EBOOKMAKER_VERSION} \
     && /opt/venv/bin/python -c "import compileall; compileall.compile_path(maxlevels=10)" \
     && rm -rf /opt/venv/bin/pip* \
          /opt/venv/lib/python3.12/site-packages/pip* \
          /opt/venv/lib/python3.12/site-packages/setuptools*

COPY --from=java-runtime /opt/java-runtime /opt/java-runtime
COPY --from=java-runtime /opt/epubcheck /opt/epubcheck
COPY --from=java-runtime /opt/vnu.jar /opt/vnu/vnu.jar
COPY ebookmaker.conf /etc/ebookmaker.conf

# Cleanup & check that all tools work after build
RUN chmod -R go-w /opt \
     && rm -rf /usr/local/bin/pip* /usr/local/lib/python3.*/site-packages/pip* \
     && /opt/venv/bin/ebookmaker --version \
     && /opt/java-runtime/bin/java -jar /opt/epubcheck/epubcheck.jar --version \
     && /opt/java-runtime/bin/java -jar /opt/vnu/vnu.jar --version \
     && /opt/calibre/ebook-convert --version

ENV PATH="/opt/venv/bin:/opt/java-runtime/bin:/opt/calibre:${PATH}" \
    HOME=/tmp \
    TMPDIR=/tmp \
    PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    QT_QPA_PLATFORM=offscreen

USER 65532:65532
WORKDIR /tmp
