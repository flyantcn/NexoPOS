#!/bin/bash
export XDG_RUNTIME_DIR=${XDG_RUNTIME_DIR:-/run/user/1000}
REPO_ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
OUT_DIR="${E2E_OUT_DIR:-$(cd "$(dirname "$0")" && pwd)/screenshots}"
mkdir -p "$OUT_DIR"
cd "$REPO_ROOT"
RUN="podman exec -u www-data -w /var/www/html ${E2E_PHP_CONTAINER:-nexopos-php} php -r"
BOOT='require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
case "$1" in
  backup)
    $RUN "$BOOT"'file_put_contents("storage/e2e-auto-backup.json", json_encode(Illuminate\Support\Facades\DB::table("nexopos_products")->where("scope","store")->where("store_id",7)->pluck("category_id","id")->all()));'
    cp storage/e2e-auto-backup.json "$OUT_DIR/e2e-auto-backup.json"
    echo "BACKUP_COUNT=$(python3 -c 'import json,sys;print(len(json.load(open(sys.argv[1]))))' "$OUT_DIR/e2e-auto-backup.json")"
    ;;
  diff)
    $RUN "$BOOT"'
    $backup = json_decode(file_get_contents("storage/e2e-auto-backup.json"), true);
    $current = Illuminate\Support\Facades\DB::table("nexopos_products")->whereIn("id", array_keys($backup))->pluck("category_id","id")->all();
    $changed = [];
    foreach ($backup as $id => $cat) {
        if ((int)($current[$id] ?? -1) !== (int)$cat) $changed[$id] = (int)$cat;
    }
    file_put_contents("storage/e2e-auto-changed.json", json_encode($changed));
    '
    cp storage/e2e-auto-changed.json "$OUT_DIR/e2e-auto-changed.json"
    echo "CHANGED_COUNT=$(python3 -c 'import json,sys;print(len(json.load(open(sys.argv[1]))))' "$OUT_DIR/e2e-auto-changed.json")"
    ;;
  restore)
    $RUN "$BOOT"'
    $changed = json_decode(file_get_contents("storage/e2e-auto-changed.json"), true);
    $cats = [];
    foreach ($changed as $id => $cat) {
        Illuminate\Support\Facades\DB::table("nexopos_products")->where("id", $id)->update(["category_id" => $cat]);
        $cats[$cat] = true;
    }
    foreach (array_keys($cats) as $catId) {
        $count = Illuminate\Support\Facades\DB::table("nexopos_products")->where("category_id", $catId)->count();
        Illuminate\Support\Facades\DB::table("nexopos_products_categories")->where("id", $catId)->update(["total_items" => $count]);
    }
    echo "RESTORED=" . count($changed) . PHP_EOL;
    '
    ;;
  cleanrule)
    $RUN "$BOOT"'echo "RULE_DELETED=" . Illuminate\Support\Facades\DB::table("nsmultistore_store_options")->where("store_id",7)->where("key","ns_auto_category_rules")->delete() . PHP_EOL;'
    ;;
  cleanup)
    rm -f storage/e2e-auto-backup.json storage/e2e-auto-changed.json "$OUT_DIR/e2e-auto-backup.json" "$OUT_DIR/e2e-auto-changed.json"
    ;;
esac
