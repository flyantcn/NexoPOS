#!/bin/bash
export XDG_RUNTIME_DIR=${XDG_RUNTIME_DIR:-/run/user/1000}
REPO_ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
OUT_DIR="${E2E_OUT_DIR:-$(cd "$(dirname "$0")" && pwd)/screenshots}"
mkdir -p "$OUT_DIR"
RUN="podman exec -u www-data -w /var/www/html ${E2E_PHP_CONTAINER:-nexopos-php} php -r"
BOOT='require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
case "$1" in
  backup)
    $RUN "$BOOT"'use Illuminate\Support\Facades\DB; file_put_contents("storage/e2e-suggested-backup.json", json_encode(["products"=>DB::table("nexopos_products")->where("scope","store")->where("store_id",7)->pluck("category_id","id")->all(),"categories"=>DB::table("nexopos_products_categories")->pluck("total_items","id")->all(),"options"=>DB::table("nsmultistore_store_options")->where("store_id",7)->pluck("value","key")->all()]));'
    cp "$REPO_ROOT/storage/e2e-suggested-backup.json" "$OUT_DIR/e2e-suggested-backup.json"
    python3 -c 'import json,sys;d=json.load(open(sys.argv[1]));print("BACKUP products=%d categories=%d options=%d"%(len(d["products"]),len(d["categories"]),len(d["options"])))' "$OUT_DIR/e2e-suggested-backup.json"
    ;;
  diff)
    $RUN "$BOOT"'use Illuminate\Support\Facades\DB; $b=json_decode(file_get_contents("storage/e2e-suggested-backup.json"),true); $p=DB::table("nexopos_products")->whereIn("id",array_keys($b["products"]))->pluck("category_id","id")->all(); $cp=[]; foreach($b["products"] as $id=>$cat){if((int)($p[$id]??-1)!==(int)$cat)$cp[$id]=(int)$cat;} $c=DB::table("nexopos_products_categories")->pluck("total_items","id")->all(); $cc=[]; foreach($c as $id=>$t){if(!isset($b["categories"][$id]))$cc[$id]=null;elseif((int)$t!==(int)$b["categories"][$id])$cc[$id]=(int)$b["categories"][$id];} $o=DB::table("nsmultistore_store_options")->where("store_id",7)->pluck("value","key")->all(); $co=[]; foreach($o as $k=>$v){if(!isset($b["options"][$k]))$co[$k]=null;elseif((string)$v!==(string)$b["options"][$k])$co[$k]=(string)$b["options"][$k];} foreach($b["options"] as $k=>$v){if(!isset($o[$k]))$co[$k]=(string)$v;} file_put_contents("storage/e2e-suggested-changed.json",json_encode(["products"=>$cp,"categories"=>$cc,"options"=>$co]));'
    cp "$REPO_ROOT/storage/e2e-suggested-changed.json" "$OUT_DIR/e2e-suggested-changed.json"
    python3 -c 'import json,sys;d=json.load(open(sys.argv[1]));print("DIFF products=%d categories=%d options=%d"%(len(d["products"]),len(d["categories"]),len(d["options"])))' "$OUT_DIR/e2e-suggested-changed.json"
    ;;
  restore)
    $RUN "$BOOT"'use Illuminate\Support\Facades\DB; $d=json_decode(file_get_contents("storage/e2e-suggested-changed.json"),true); foreach($d["categories"] as $id=>$t){if($t===null){DB::table("nexopos_products_categories")->where("id",$id)->delete();}else{DB::table("nexopos_products_categories")->where("id",$id)->update(["total_items"=>$t]);}} foreach($d["products"] as $id=>$cat){DB::table("nexopos_products")->where("id",$id)->update(["category_id"=>$cat]);} $cats=array_values(array_unique(array_merge(array_keys($d["categories"]),array_values($d["products"])))); foreach($cats as $catId){$count=DB::table("nexopos_products")->where("category_id",$catId)->count();DB::table("nexopos_products_categories")->where("id",$catId)->update(["total_items"=>$count]);} foreach($d["options"] as $k=>$v){if($v===null){DB::table("nsmultistore_store_options")->where("store_id",7)->where("key",$k)->delete();}else{DB::table("nsmultistore_store_options")->where("store_id",7)->where("key",$k)->update(["value"=>$v]);}} echo "RESTORED products=".count($d["products"])." categories=".count($d["categories"])." options=".count($d["options"]).PHP_EOL;'
    ;;
  cleanup)
    rm -f "$REPO_ROOT/storage/e2e-suggested-*.json" "$OUT_DIR/e2e-suggested-backup.json" "$OUT_DIR/e2e-suggested-changed.json"
    ;;
esac
