#!/bin/bash
export XDG_RUNTIME_DIR=${XDG_RUNTIME_DIR:-/run/user/1000}
OUT_DIR="${E2E_OUT_DIR:-$(cd "$(dirname "$0")" && pwd)/screenshots}"
mkdir -p "$OUT_DIR"
: "${E2E_DB_PASS:?Missing required environment variable: E2E_DB_PASS}"
DB="podman exec ${E2E_DB_CONTAINER:-nexopos-db} mariadb -u${E2E_DB_USER:-nexopos} -p${E2E_DB_PASS} ${E2E_DB_NAME:-nexopos_dev} -N -B"
case "$1" in
  backup)
    $DB -e "SELECT \`key\`, value FROM nsmultistore_store_options WHERE store_id=7;" > "$OUT_DIR/h-options-baseline.tsv"
    wc -l "$OUT_DIR/h-options-baseline.tsv"
    ;;
  restore)
    python3 - "$OUT_DIR/h-options-baseline.tsv" > "$OUT_DIR/h-options-restore.sql" <<'PY'
import sys
lines=[l.rstrip('\n').split('\t',1) for l in open(sys.argv[1]) if '\t' in l]
def q(s): return "'" + s.replace("\\","\\\\").replace("'","\\'") + "'"
print("DELETE FROM nsmultistore_store_options WHERE store_id=7;")
for k,v in lines:
    print(f"INSERT INTO nsmultistore_store_options (`key`, `value`, store_id) VALUES ({q(k)}, {q(v)}, 7);")
PY
    podman exec -i ${E2E_DB_CONTAINER:-nexopos-db} mariadb -u${E2E_DB_USER:-nexopos} -p${E2E_DB_PASS} ${E2E_DB_NAME:-nexopos_dev} < "$OUT_DIR/h-options-restore.sql"
    $DB -e "SELECT \`key\` FROM nsmultistore_store_options WHERE store_id=7;"
    ;;
esac
