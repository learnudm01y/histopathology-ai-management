# A throwaway Linux box for e2e.py: rclone (crypt over a local folder standing
# in for Google Drive), zstd, GNU tar, Python and MariaDB standing in for MySQL.
#   docker build -t histo-backup-e2e deploy/backup/tests
#   docker run --rm -v "$PWD/deploy/backup:/src:ro" histo-backup-e2e
# Any Alpine-based image works as BASE (--build-arg BASE=...).
ARG BASE=alpine:3.22
FROM ${BASE}
RUN apk add --no-cache python3 rclone zstd tar mariadb mariadb-client
ENTRYPOINT []
CMD ["python3", "/src/tests/e2e.py"]
