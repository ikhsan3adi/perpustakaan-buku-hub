#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

DB_HOST="${DB_HOST:-db}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-db_book_library}"
DB_USER="${DB_USER:-bookhub}"
DB_PASSWORD="${DB_PASSWORD:-bookhub_secret}"
APP_BASE_URL="${APP_BASE_URL:-http://localhost:8080/}"
CI_ENVIRONMENT="${CI_ENVIRONMENT:-development}"

echo "[entrypoint] Generating .env"
cat > .env <<EOF
CI_ENVIRONMENT = ${CI_ENVIRONMENT}

app.baseURL = '${APP_BASE_URL}'

database.default.hostname = ${DB_HOST}
database.default.database = ${DB_NAME}
database.default.username = ${DB_USER}
database.default.password = ${DB_PASSWORD}
database.default.DBDriver = MySQLi
database.default.port = ${DB_PORT}

amountFinesPerDay = 1000
EOF

echo "[entrypoint] Waiting for database at ${DB_HOST}:${DB_PORT} ..."
until php -r '
try {
    new PDO(
        "mysql:host=" . getenv("DB_HOST") . ";port=" . getenv("DB_PORT"),
        getenv("DB_USER"),
        getenv("DB_PASSWORD"),
        [PDO::ATTR_TIMEOUT => 3]
    );
    exit(0);
} catch (Throwable $e) {
    exit(1);
}
'; do
    sleep 2
done
echo "[entrypoint] Database is ready"

echo "[entrypoint] Running migrations"
php spark migrate --all

echo "[entrypoint] Seeding initial data (idempotent)"
php spark db:seed SuperAdminSeeder

echo "[entrypoint] Fixing permissions"
mkdir -p writable/cache writable/logs writable/session writable/debugbar writable/uploads \
    public/uploads/book_cover \
    public/uploads/qr_codes/members \
    public/uploads/qr_codes/loans

if [ -d /opt/bookhub-defaults/book_cover ]; then
    cp -an /opt/bookhub-defaults/book_cover/. public/uploads/book_cover/ 2>/dev/null || true
fi

chown -R www-data:www-data writable public/uploads || true
chmod -R a+rX public/uploads || true

echo "[entrypoint] Starting: $*"
exec "$@"
