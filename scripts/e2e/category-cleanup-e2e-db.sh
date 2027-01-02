#!/bin/bash
export XDG_RUNTIME_DIR=${XDG_RUNTIME_DIR:-/run/user/1000}
REPO_ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
OUT_DIR="${E2E_OUT_DIR:-$(cd "$(dirname "$0")" && pwd)/screenshots}"
mkdir -p "$OUT_DIR"
RUN="podman exec -u www-data -w /var/www/html ${E2E_PHP_CONTAINER:-nexopos-php} php -r"
BOOT='require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
case "$1" in
  backup)
    $RUN "$BOOT"'use Illuminate\Support\Facades\DB; file_put_contents("storage/e2e-cleanup-backup.json", json_encode(["categories"=>DB::table("nexopos_products_categories")->where(function($q){$q->whereNull("store_id")->orWhere("store_id",7);})->get()->keyBy("id")->all(),"products"=>DB::table("nexopos_products")->where("scope","store")->where("store_id",7)->pluck("category_id","id")->all(),"options"=>DB::table("nsmultistore_store_options")->where("store_id",7)->pluck("value","key")->all()]));'
    cp "$REPO_ROOT/storage/e2e-cleanup-backup.json" "$OUT_DIR/e2e-cleanup-backup.json"
    python3 -c 'import json,sys;d=json.load(open(sys.argv[1]));print("BACKUP cats=%d products=%d options=%d"%(len(d["categories"]),len(d["products"]),len(d["options"])))' "$OUT_DIR/e2e-cleanup-backup.json"
    ;;
  restore)
    $RUN "$BOOT"'use Illuminate\Support\Facades\DB; $b=json_decode(file_get_contents("storage/e2e-cleanup-backup.json"),true); $now=DB::table("nexopos_products_categories")->pluck("id")->all(); foreach($b["categories"] as $id=>$row){ if(!in_array((int)$id,$now)){ DB::table("nexopos_products_categories")->insert((array)$row); } else { DB::table("nexopos_products_categories")->where("id",$id)->update(["name"=>$row["name"],"parent_id"=>$row["parent_id"],"store_id"=>$row["store_id"],"displays_on_pos"=>$row["displays_on_pos"],"total_items"=>$row["total_items"],"position"=>$row["position"],"description"=>$row["description"]]); } } foreach($b["products"] as $id=>$cat){ DB::table("nexopos_products")->where("id",$id)->update(["category_id"=>$cat]); } foreach($b["categories"] as $id=>$row){ $count=DB::table("nexopos_products")->where("category_id",$id)->count(); DB::table("nexopos_products_categories")->where("id",$id)->update(["total_items"=>$count]); } $o=DB::table("nsmultistore_store_options")->where("store_id",7)->pluck("value","key")->all(); foreach($o as $k=>$v){ if(!isset($b["options"][$k])) DB::table("nsmultistore_store_options")->where("store_id",7)->where("key",$k)->delete(); } foreach($b["options"] as $k=>$v){ DB::table("nsmultistore_store_options")->where("store_id",7)->where("key",$k)->update(["value"=>$v]); } echo "RESTORED cats=".count($b["categories"])." products=".count($b["products"]).PHP_EOL;'
    ;;
  cleanup)
    rm -f "$REPO_ROOT/storage/e2e-cleanup-backup.json" "$OUT_DIR/e2e-cleanup-backup.json"
    ;;
esac
