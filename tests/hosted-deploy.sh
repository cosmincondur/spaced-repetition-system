#!/bin/sh
# Run only against the disposable PostgreSQL container in the CI smoke test.
set -eu

runtime_password=$(openssl rand -hex 32)
RECALL_MIGRATION_PASSWORD=$(openssl rand -hex 32)
export RECALL_MIGRATION_PASSWORD
docker compose -f compose.yaml -f compose.local.yaml exec -T db psql -X -v ON_ERROR_STOP=1 -U recall -d recall <<SQL
CREATE DATABASE recall_hosted_test;
\connect recall_hosted_test
CREATE ROLE recall_runtime LOGIN PASSWORD '$runtime_password';
CREATE ROLE recall_migrator LOGIN PASSWORD '$RECALL_MIGRATION_PASSWORD';
GRANT USAGE, CREATE ON SCHEMA public TO recall_migrator;
GRANT USAGE ON SCHEMA public TO recall_runtime;
SQL

export DATABASE_URL="postgresql://recall_runtime:$runtime_password@db:5432/recall_hosted_test"
export RECALL_DEPLOYMENT_MODE=hosted
export RECALL_PUBLIC_ORIGIN=https://recall.example.invalid
docker compose up -d --wait --wait-timeout 90 app

check_login() {
    docker compose exec -T app php -r '
        $context = stream_context_create(["http" => ["ignore_errors" => true, "header" => [
            "Host: recall.example.invalid", "X-Forwarded-Proto: https", "X-Forwarded-For: 192.0.2.24",
        ]]]);
        $body = file_get_contents("http://127.0.0.1:8080/login", false, $context);
        $status = http_get_last_response_headers()[0] ?? "";
        echo $status, PHP_EOL;
        exit(str_contains($status, " ".$argv[1]." ") && ("200" !== $argv[1] || str_contains($body, "_csrf_token")) ? 0 : 1);
    ' "$1"
}

check_login 503
if docker compose exec -T -e RECALL_MIGRATION_PASSWORD= app php bin/console doctrine:migrations:migrate --no-interaction; then
    echo "Hosted migration accepted a missing password"
    exit 1
fi
docker compose exec -T app php bin/console doctrine:migrations:migrate --no-interaction
check_login 200
docker compose exec -T app php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec -T app php bin/console about --no-interaction
