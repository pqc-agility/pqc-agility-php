#!/usr/bin/env bash
# Starts a disposable PostgreSQL 19 with TLS on 127.0.0.1:15432 (container pqca-postgres), and loads
# the schema, the policy pack, and the test users. For CI: uses /tmp/pg-tls and sudo.
set -euo pipefail
cd "$(dirname "$0")/.."
PW=$(openssl rand -hex 16)
echo "::add-mask::$PW"
bash rust/ci/postgres-tls-certs.sh
docker run -d --name pqca-postgres -e POSTGRES_PASSWORD="$PW" -e POSTGRES_DB=pqca -p 15432:5432 \
  -v /tmp/pg-tls:/tls:ro postgres:19.0 -c ssl=on -c ssl_cert_file=/tls/server.crt \
  -c ssl_key_file=/tls/server.key -c ssl_groups=X25519MLKEM768:X25519:prime256v1
for i in $(seq 1 90); do docker exec pqca-postgres env PGPASSWORD="$PW" psql -h127.0.0.1 -U postgres -d pqca -c "SELECT 1" >/dev/null 2>&1 && break; sleep 2; done
for f in rust/spec/schema/postgresql/0*.sql rust/spec/policy-packs/core/2026.12.4/pack.postgresql.sql rust/ci/postgres-test-users.sql; do
  docker exec -i pqca-postgres env PGPASSWORD="$PW" psql -q -v ON_ERROR_STOP=1 -h127.0.0.1 -U postgres -d pqca < "$f"
done
