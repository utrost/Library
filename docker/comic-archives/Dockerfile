ARG NEXTCLOUD_IMAGE=nextcloud:34.0.6-apache
FROM ${NEXTCLOUD_IMAGE}
# Use the distribution's archive readers and their matching security updates.
RUN sed -i 's/^Components: main$/Components: main non-free/' /etc/apt/sources.list.d/debian.sources \
    && apt-get update \
    && apt-get install -y --no-install-recommends python3-rarfile unrar 7zip tesseract-ocr tesseract-ocr-eng tesseract-ocr-deu \
    && rm -rf /var/lib/apt/lists/*
