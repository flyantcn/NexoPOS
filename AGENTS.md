# NexoPOS 多店铺开发约束（DSH/AGENTS.md必读）

## 🚨 三条最致命铁律（违反会导致 500 或数据事故）

1. 所有 artisan 命令必须带 `-u www-data -T`，否则生成 root 属主文件 → 500。
2. 改代码后必须重启 `queue-worker`，否则队列执行旧代码。
3. 严禁触碰 `/opt/nexopos-production`、FCC 8082、LiteLLM 4000、生产 8080。

## 运行环境
- 主机：Lubuntu 192.168.1.51，用户 cui，rootless Podman
- 开发目录：/home/cui/nexopos-dev
- Compose（必须两个文件叠加，缺 override 会丢 redis 端口映射）：
  `podman-compose -p nexopos-dev -f podman-compose.dev.yml -f compose.override.lubuntu.yml`
- Web 端口 8081（生产 8080，严禁混用）
- 开发 Nginx：挂载 docker/nginx.conf → 容器内 /etc/nginx/conf.d/default.conf，fastcgi_pass php:9000（走容器网络）
- ⚠️ `docker/nginx.dev.conf` **已废弃**（当前指向 `host.containers.internal:9001`，误挂会直接 502），不要使用
- 生产 Nginx：/opt/nexopos-production/docker/nginx.conf（prod 目录内独立的文件，内容含 $php_upstream+resolver ），仅查看不修改
- 生产目录 /opt/nexopos-production、FCC 8082、LiteLLM 4000 —— 严禁触碰

## 容器名与网络（dev）

- 网络：`nexopos-net`（bridge）
- `nexopos-php`：容器内服务名 `php`，监听 9000
- `nexopos-nginx`：宿主 8081 → 容器 80，挂载 `./docker/nginx.conf → /etc/nginx/conf.d/default.conf:ro`，`fastcgi_pass php:9000`
- `nexopos-db`：宿主 3307 → 容器 3306（MariaDB 11，库 `nexopos_dev`，用户 `nexopos` / 密码 `nexopos_secret`，root 密码 `root_secret`）
- `nexopos-redis`：宿主 6380 → 容器 6379
- `nexopos-worker`：队列 worker（`php artisan queue:work`），改代码后必须重启 `podman-compose ... restart queue-worker`

## 铁律
1. 所有 artisan 命令必须带 `-u www-data -T`：
   `podman-compose -p nexopos-dev -f podman-compose.dev.yml -f compose.override.lubuntu.yml exec -u www-data -T php php artisan <cmd>`

2. 权限修复（rootless 下 `chown` 无效，必须用 `podman unshare chmod`）：

   ```bash
   podman unshare chmod -R 777 ~/nexopos-dev/storage ~/nexopos-dev/bootstrap/cache ~/nexopos-dev/database ~/nexopos-dev/config
   podman unshare chmod 0755 ~/nexopos-dev/public ~/nexopos-dev/public/modules ~/nexopos-dev/public/modules-lang
   ```

   容器 `up -d` / `restart` 后必做一次

3. 模块符号链接（宿主机手动 `ln -s`，不要用 `modules:symlink`，它在 rootless 下会因权限失败）：

   ```bash
   cd ~/nexopos-dev
   rm -f public/modules/nsmultistore
   ln -s /var/www/html/modules/NsMultiStore/Public public/modules/nsmultistore
   podman unshare chmod 0755 public/modules
   ```


  ⚠️ 此链接在宿主机是**断链**（目标 `/var/www/html/...` 仅容器内有效），属正常现象。

## .env 关键配置（dev）

必须满足，否则会 419 / `Session store not set on request` 500：

```ini
APP_URL=http://192.168.1.51:8081
SESSION_DOMAIN=192.168.1.51
SANCTUM_STATEFUL_DOMAINS=192.168.1.51:8081,127.0.0.1:8081,localhost:8081
```



## 数据库凭据（dev）

- 容器内部：`DB_HOST=db`、`DB_PORT=3306`、`DB_DATABASE=nexopos_dev`、`DB_USERNAME=nexopos`、`DB_PASSWORD=nexopos_secret`
- 宿主机映射端口：3307（仅工具连用）
- root 密码：`root_secret`

## 模块系统

- 模块：NsMultiStore（已启用）
- dev 环境：`NsMultiStoreServiceProvider::boot()` 已 `loadMigrationsFrom(__DIR__ . '/../Migrations')`，新增迁移后 `php artisan migrate` 即可，无需 `--path`
- **测试环境例外**：`modules:migrate` 命令因 `ucwords($namespace)` 大小写 bug 扫不到 `NsMultiStore/Migrations/`，测试环境必须显式 `--path=modules/NsMultiStore/Migrations`
- 路由注册：`Route::middleware('api')->prefix('api')->group(__DIR__ . '/../Routes/api.php')`,`Routes/api.php` 内不要再写 `'api'` 前缀
- 控制台命令：`SyncGlobalProductsCommand`（`ns-multistore:sync-global-products`）

## 作用域注册

- `Product`：`NsMultiStoreServiceProvider::boot()` 中手动 `Product::addGlobalScope(app(StoreScope::class))`
- 会员及其他模型：通过 `StoreScoped` trait 自动挂载
- `StoreScope` 对 `nexopos_products` 放行 `store_id IS NULL`（全局商品池）

## ⚠️ StoreScope 必须保留 bound() 检查

`modules/NsMultiStore/Scopes/StoreScope.php` 第 32 行**已经改成**：

```php
$storeIds = app()->bound( 'visible_store_ids' ) ? app( 'visible_store_ids' ) : [];
```

不要改回 `app( 'visible_store_ids' )`——CLI / 未登录场景（`Helper::installed()` 为 false，模块 provider 不加载）会抛 `BindingResolutionException`。

## ⚠️ Customer 模型的 deleted_at

`Customer` 用了 `SoftDeletes`，`deleted_at` 列已确认存在（`nexopos_users.deleted_at`，`timestamp NULL`），`migrations` 表有记录。补齐迁移文件：`database/migrations/update/2026_11_06_000000_add_soft_deletes_to_users_table.php`（带 `Schema::hasColumn` 幂等检查）。**不要删除这个迁移**，否则 dashboard 会 500。

⚠️ 该迁移位于 `database/migrations/update/` 子目录，Laravel 默认不扫描子目录，`migrate:status` 看不到属正常现象，不代表未执行。如需重跑或新增子目录迁移，必须显式带路径：

```bash
php artisan migrate --path=database/migrations/update/<文件名>.php --force
```

## ⚠️ 模型 Mass Assignment 陷阱

以下模型**没有 `$fillable`**（Laravel 默认 `$guarded = ['*']`），`->create([...])` 会静默丢弃字段或抛 `MassAssignmentException`：

- `Product`：必须 `Product::forceCreate(...)` 或 `$product->forceFill([...])->save()`
- `TaxGroup`：同上
- `UserAttribute`：`$fillable = ['language']`，写 `user_id`/`theme` 必须 `UserAttribute::forceCreate(...)`

其他模型同理，编辑前先 `grep -nE "fillable|guarded" app/Models/<Model>.php`。

## 商品隔离业务规则

- 全局商品池：`nexopos_products.store_id IS NULL`
- 门店本地商品：`store_id = N`
- 门店上架目录：`nexopos_store_products`（`is_active` 控上下架、`quantity` 门店库存、`price_override` 可空）
- 门店下架：只改 `nexopos_store_products.is_active = false`
- 全局软下架：`nexopos_products.status = 'unavailable'`，不删记录
- 库存流水：`nexopos_products_histories` 带 `store_id`
- 店铺类型：single/franchise 强隔离，chain 通过 `computeVisibleStoreIds()` 聚合

### 自动上架机制（已实现）

`NsMultiStoreServiceProvider::boot()` 注册 `Product::created` 监听器：

- 全局商品（`store_id IS NULL`）创建时自动为所有活跃店铺插入 `nexopos_store_products` 记录（`is_active=true`）
- 用 `firstOrCreate` 幂等，与 `ProductIsolationService::createGlobalProduct()` 不冲突
- try-catch + `Log::error` 兜底，上架失败不阻塞商品创建
- 历史孤儿商品用 `ns-multistore:sync-global-products` 回填

## 第二期 B 方案：分类隔离决策（Step 1 固化）

状态：2026-12-10 已固化 10 项拍板；隐藏问题 1 已拍板方案 B（专用权限 `nexopos.delete.own-store.categories`）。Step 2 等待执行前 SELECT 二次确认。

### 已拍板的 10 项决策

1. 平台商品分类下拉：仅显示 `store_id IS NULL` 的公共分类。
2. 店铺商品分类下拉：`store_id IS NULL OR store_id = current_store_id`。
3. 店长建分类的 `store_id`：`filterPostInputs()` + 模型 `creating` 事件双保险。
4. PUT 编辑冻结 `store_id`，忽略前端传值。
5. 平台公共分类由应用层禁止重名；DB 索引 `(store_id, parent_id, name)` 仅用于加速查询，非唯一。
6. 现有 10 条分类全部回填 `store_id = NULL`（平台公共）。
7. 店长不能编辑/删除平台公共分类。
8. chain 分类本期不做。
9. 导入解析去掉 `withoutGlobalScopes()`，只命中公共分类 + 当前店私有分类。
10. CLI/queue 创建分类默认 `store_id = NULL`。

### 隐藏问题 1：店长删除自有分类（已拍板方案 B）

方案 B：不恢复店长 `nexopos.delete.categories`；新增专用权限 `nexopos.delete.own-store.categories`，仅允许删除 `store_id = current_store_id` 的本店私有分类。

- 权限定义：`database/permissions/categories.php` 新增 `nexopos.delete.own-store.categories`（名称 `Delete Own Store Categories`，描述 `允许店长删除本店私有分类`）；`database/permissions/store-admin-role.php` 授予该新权限，继续不授予 `nexopos.delete.categories`（第一阶段撤销保持）。
- 新 migration：`modules/NsMultiStore/Migrations/2026_12_11_000100_grant_delete_own_store_categories_permission.php`，`firstOrCreate` 权限、授予 `nexopos.store.administrator`、清所有 storeadmin 用户缓存；`down()` 移除关联 + 权限 + 清缓存。
- `ProductCategoryCrud` 采用 `$permissions['delete'] = true`，在 `beforeDelete()` 显式判断：`nexopos.delete.categories` 放行任意（超管）；`nexopos.delete.own-store.categories` 且 `store_id = current_store_id` 放行；其余抛 `NotAllowedException`。理由：`CrudService::allowedTo()` 把 `false` 解释为无条件拒绝、把字符串解释为在 `beforeDelete()` 之前的硬门禁；`true` 才是“跳过框架检查”，让单一守卫完整处理两种权限。`beforeDelete()` 必须返回空值，返回 `$id` 会被 CRUD 控制器当作提前响应而跳过删除。
- 有商品引用时拒绝删除：`Product::withoutGlobalScopes()->where( 'category_id', $id )->count()`，>0 时提示“该分类下有 N 个商品，请先移动商品”。`ProductCategory::setDependencies()` 的通用拦截保留作兜底。
- `setActions()` 的 delete 按钮：超管（有 `nexopos.delete.categories`）所有分类都显示；店长仅 `store_id === current_store_id` 显示。

### 隐藏问题 2：子分类可见性

- Eloquent 关系闭包在查询执行时才解析，不是关系定义时；所以 `subCategories()` 可安全使用读取容器的统一 scope。
- 新增统一可见范围：`ProductCategory::scopeVisibleToCurrentStore()`。规则：平台超管不过滤；店长 `whereNull( 'store_id' )->orWhere( 'store_id', current_store_id )`；无店铺上下文的 Web 请求返回空集；CLI/queue 仅公共分类。
- `subCategories()` 关系应用该 scope，POS 的 `with( 'subCategories' )` 自动继承；CRUD 列表、`ProductCategoryService` 子级查询、商品表单下拉共用该 scope，避免多处重复条件。
- 商品表单下拉需区分场景：`FormInput::searchSelectOptions()` 第 5 个参数 `$query` 会被 `ns-search-select.vue` 拼到 `/api/crud/ns.products-categories` 查询串（`resources/ts/components/ns-search-select.vue:226-238`）。平台商品传 `category_context=platform`（只看公共），店铺商品传 `category_context=store`（公共+本店）；`ProductCategoryCrud::hook()` 读取该参数。
- POS 验收注意：`ns_pos_hide_empty_categories=yes` 时 `applyHideCategories()` 会隐藏没有任何可售商品的分类，即使可见性 scope 正确也会看不到；浏览器验收需给分类绑定 `status=available`、`stock_management=disabled` 的商品，或临时把设置改成 `no`，验证后恢复。
- 后台分类编辑路由实际为 `/dashboard/products/categories/edit/{id}`（不是 `/categories/{id}/edit`）。店长访问公共/他店分类编辑页由 `CategoryController::editCategory()` 显式调用 `ProductCategoryCrud::assertCanUpdateCategory()` 返回 403，避免用 404 掩盖越权。

### 隐藏问题 3：边缘调用点

- `CouponCrud.php:282`：优惠券表无 `store_id`/`scope`，`Coupon` 模型也无 `StoreScoped`，当前是平台级；分类下拉只显示公共分类，避免全局券引用店铺私有分类。若未来优惠券改为店铺级，再切到“公共+本店”。
- `ProductCrudBulkConfig.php:25`：批量编辑作用于商品，必须隔离；改为统一可见范围（公共+本店），不做平台-only。
- `ReportService.php:781`：`Order` 模型已使用 `StoreScoped`，订单数据已按当前店铺可见；分类查询复用统一可见 scope（超管全量、店长可见范围），防止报表里出现不可见分类名称。
- MCP：`routes/ai.php:11-12` 使用 `auth:sanctum` + `throttle:mcp`，调用者有用户身份；`UpdateCategoryTool` / `CreateCategoryTool` 当前直接 Eloquent 写入，需改继承 `AuthorizedTool` 并复用可见/写权限守卫，禁止店长改公共或其他店分类。
- `ProductCategoryService::getUsingName()`：仓库内除定义外无调用点（仅 `TaxService::getUsingName()` 是另一方法），可安全改为“按当前可见范围查找”；无认证上下文时只查公共分类。
- `tests/Feature/Mcp/CategoriesMcpTest.php` 与 `tests/Unit/McpAuthorizationSecurityTest.php` 的属主为 `UNKNOWN:UNKNOWN`，当前开发用户只有读执行权限；MCP 分类归属守卫测试因此放在 `modules/NsMultiStore/Tests/Feature/ProductCategoryIsolationTest.php`，后续修正属主后可迁回。
- `app/BulkEditor/ProductCrudBulkConfig.php` 存在，但本代码库没有 BulkEditor 模块类（`Modules\BulkEditor\Contracts\BulkEditorConfiguration` 缺失），类加载即失败；BulkConfig 行为测试未覆盖，当前只有源码断言，待 BulkEditor 模块可用后补行为测试。
- Coupon 是平台级资源：分类下拉、保存校验均只允许 `store_id IS NULL` 的公共分类；`filterPostInputs()` / `filterPutInputs()` 与 `beforePost()` / `beforePut()` 双重校验。
- `CrudService::getEntries()` 遍历 join relation 时不可复用基础表名变量 `$table`；否则带别名的 relation（如 `nexopos_products_categories as parent`）会覆盖基础表，后续 `exclude_id` 拼出 `nexopos_products_categories as parent.id <> ?` 并触发 MariaDB 1064/500。relation 局部变量使用 `$relationTable`，基础 `$table` 保留给 `exclude_id` 等主表条件。

### 隐藏问题 4：CLI 创建分类

- `GenerateCategoriesCommand::parentCategory()` 在 CLI 查找 `--parent` 时应只查 `store_id IS NULL` 的公共父分类，避免公共分类挂到某店私有父级下。
- 创建通过 `ProductCategoryGeneratorService` → `ProductCategoryService::create()`；模型 `creating` 事件按决策 10 兜底 `store_id = NULL`，CLI 不报错。

## 队列 worker

改代码后重启 worker，否则加载旧代码：


```bash
podman-compose -p nexopos-dev -f podman-compose.dev.yml -f compose.override.lubuntu.yml restart queue-worker
```


## Git 纪律

- 稳定基线（tag）：
  - `codebuddy-backup-20261108` — CodeBuddy 交接时的快照
  - `dsh-baseline-20261109` — 切到 dsh 时的快照
  - `dsh-fix-global-product-autopublish-20261110` — Product::created 监听器 + 4 场景测试
  - `dsh-fix-store-create-500-20261110` — 测试 setUp 补 UserAttribute
- 严禁 `git reset --hard` / `git clean` 到 **`232231b74`（多店铺模块起始提交）之前**的提交
- 只 `git add` 明确改过的文件，**禁止 `git add -A` / `git add .`**（`chmod` 产生的 mode 变化会带进来）
- 若 `git status` 突然显示几百个 modified，先跑 `git config core.fileMode false`
- 不要删除 `storage/framework/*/.gitignore` 和 `storage/logs/.gitignore`（删了会导致缓存目录被误提交）
- `docker/nginx.conf` 不能被 `.gitignore` 忽略（compose 挂载的必需文件）
- 新功能从 `feature/*` 分支开发

## Agent 操作纪律
- 启动/重启/停止容器前，先说明意图并等用户确认
- 跑任何 `migrate`、`db:seed`、`migrate:fresh`、`db:wipe` 前，必须等用户明确批准
- 读取数据库只读查询（SELECT/DESCRIBE）无需确认
- **改完 PHP 文件必须跑 `vendor/bin/pint --dirty --format agent`**
- 改完业务代码必须重启 `queue-worker`


## 测试环境初始化（sqlite）

测试库 `tests/database.sqlite` 不在 git 中，需手动重建。schema 变更后不会自动更新，需重跑。

### 步骤

1. 建 `.env.testing`（关键字段）：

   ```ini
   DB_CONNECTION=sqlite
   DB_DATABASE=/var/www/html/tests/database.sqlite
   DB_PREFIX=ns_
   APP_ENV=testing
   ```

2. 按顺序跑核心迁移（**必须用 `podman exec -e`，不能用 `podman-compose exec`**）：

   ```bash
   podman exec -e APP_ENV=testing -e DB_CONNECTION=sqlite \
     -e DB_DATABASE=/var/www/html/tests/database.sqlite -e DB_PREFIX=ns_ \
     -u www-data nexopos-php php artisan migrate --path=database/migrations/core --force
   ```

   再依次 `--path=database/migrations/create`、`--path=database/migrations/update`。

3. 模块迁移：

   ```bash
   podman exec -e APP_ENV=testing ... -u www-data nexopos-php \
     php artisan migrate --path=modules/NsMultiStore/Migrations --force
   ```

   （**不要用 `modules:migrate`**，有 ucwords 大小写 bug）

4. 插入 admin 用户 + UserAttribute（**dashboard 视图渲染必须**，缺了会 500）：

   ```bash
   podman exec -e APP_ENV=testing ... -u www-data nexopos-php php artisan tinker --execute='
     $user = new \App\Models\User();
     $user->forceFill(["username"=>"admin","email"=>"admin@test.local","password"=>bcrypt("password"),"active"=>true])->save();
     $user->assignRole("admin");
     \App\Models\UserAttribute::forceCreate(["user_id"=>$user->id,"theme"=>"light","language"=>"en"]);
   '
   ```

5. 跑测试：

   ```bash
   podman exec -e APP_ENV=testing ... -u www-data nexopos-php \
     ./vendor/bin/phpunit -c tests/phpunit.multistore.xml
   ```

### 环境变量覆盖陷阱

`podman-compose exec` 会被 compose 的 `environment`（`DB_CONNECTION=mysql`、`DB_DATABASE=nexopos_dev`）覆盖，**必须用 `podman exec -e ...`** 显式传入 sqlite 配置。

### 测试代码陷阱

- `assertDatabaseHas/Missing` 表名**不要加 `ns_` 前缀**——connection prefix 会自动加，手动加变 `ns_ns_`
- `Product`/`TaxGroup`/`UserAttribute` 没有 fillable，`->create([...])` 会失败，必须 `forceCreate`
- 测试类 `setUp()` 里 `Artisan::call('modules:migrate', ...)` 要 try-catch 兜底（ucwords bug）
- 需要数据隔离的场景在 `setUp()` 里显式 `StoreProduct::query()->delete(); Store::query()->delete()`

## 测试

合并前必须通过多店铺测试：


```bash
podman exec -e APP_ENV=testing -e DB_CONNECTION=sqlite \
  -e DB_DATABASE=/var/www/html/tests/database.sqlite -e DB_PREFIX=ns_ \
  -u www-data nexopos-php ./vendor/bin/phpunit -c tests/phpunit.multistore.xml
```



## E2E 注意事项

dev（8081）和 prod（8080）同 IP，浏览器 `XSRF-TOKEN` 按域名存不按端口，两个应用会互相覆盖。跑 E2E 时不要同时开 dev 和 prod 标签页，或 dev 用无痕窗口。

## prod 部署流程（如需上线）

**永远 dev → 仓库 → prod，不要 `rsync` dev 到 prod**：

```bash
# dev 上：改代码 → git add 明确文件 → commit → push
# prod 上：
cd /opt/nexopos-production
cp .env /tmp/prod.env.bak.$(date +%F_%H%M%S)
git pull
podman-compose -p nexopos-production -f podman-compose.prod.yml exec -u www-data -T php composer install --no-dev 2>&1 | tail -5
podman-compose -p nexopos-production -f podman-compose.prod.yml exec -u www-data -T php php artisan migrate --force
podman restart nexopos-prod-php nexopos-prod-nginx
curl -I -s http://192.168.1.51:8080 | head -1
```

**prod 上禁止**：`down`、`down -v`、`ns:reset`、`migrate:fresh`、`db:seed`、直接改业务代码。

## 已知问题（待修）

- `nexopos_products` 没有 `is_active` 列，软下架用 `status`（`available`/`unavailable`）
- `modules:migrate` 命令在 Linux 上因 `ucwords` 大小写 bug 扫不到 `NsMultiStore/Migrations/`，dev 环境靠 `loadMigrationsFrom` 兜底，测试环境必须 `--path`
- `tests/database.sqlite` 是预生成的静态库，不随 `migrate` 自动更新，schema 变更后需重跑子目录迁移
- `StoreCreateTest::test_the_stores_list_page_is_reachable` 依赖 `admin->attribute->theme`，测试 setUp 必须补 `UserAttribute::forceCreate`
- dashboard 视图依赖多个全局变量（`theme`、`menus`、`dateService` 等），测试环境渲染完整 HTML 需要较完整的基础数据，优先用 API 层断言或轻量 `assertStatus(200)`
- **dev 环境模块迁移自动发现实际未生效**：`php artisan migrate` 不扫 `modules/NsMultiStore/Migrations/`，需 `--path=modules/NsMultiStore/Migrations --force`。待排查 `loadMigrationsFrom` 为何不生效。
- **CLI 场景商品查询不过滤**：`StoreScope` 在 `visible_store_ids` 为空时直接 return，CLI 命令跑商品查询会看到全部商品。`ns-multistore:sync-global-products` 依赖此行为。
- **未选店铺时商品列表返回全部**：`visible_store_ids = []` 时 `StoreScope` 不过滤，用户登录后未选店铺会看到所有店铺商品。待产品决策是否改为"空列表"。
- **测试环境 Provider 静态 `$hooksRegistered` 导致后续测试 app 实例缺绑定**：`ProductScopeTest` 等测试类需要在自己的 `setUp()` 里按 `Provider::register()` 的方式补回 `current_store_id` / `current_store` / `visible_store_ids` 绑定和 `StoreService` singleton。根因待排查（可能是 provider 静态缓存跨测试实例未重置）。
- **PHP 容器重启后 nginx 502（已根治，改用 resolver 动态解析）**：旧配置 `fastcgi_pass php:9000` 静态解析在 php 重启换 IP 后仍连旧 IP（`Host is unreachable`）→ 502，必须重建 nginx。**2026-12-18 已根治**：dev `docker/nginx.conf` 与 prod `docker/nginx.prod.conf` 均改为 `resolver <网关> valid=2s ipv6=off; set $php_upstream "php:9000"; fastcgi_pass $php_upstream; fastcgi_connect_timeout 2s;`，dev 网关 DNS=`10.89.7.1`、prod=`10.89.1.1`（**两网络 DNS 不同，配置不能混用**）。prod compose 挂载已从 `./docker/nginx.conf` 切到 `./docker/nginx.prod.conf`。重启 php 后无需重建 nginx，DNS 自愈到新 IP。注意 `up -d nginx` 的 `--requires` 会连带重启 php 导致 IP 再变，需确认 nginx 与 php IP 一致后再 curl。详见下方「Podman 4.9.3 rootless 运行时坑」第 6 条。
- **Podman 容器 `state improper` / `stopping` 卡死**：dsh 污染 `XDG_RUNTIME_DIR` 后可能残留。修复：`export XDG_RUNTIME_DIR="/run/user/$(id -u)"` + `podman rm -f <容器名>` + 重建。**每次开新终端跑 podman 命令前先确认 `$XDG_RUNTIME_DIR` 正确**。
- **开发环境模块未启用导致隔离失效**：dev 环境 `nexopos_modules` 表未记录 `NsMultiStore` 或 status 为 No 时，Provider 不加载，`StoreScope` 挂载失败，导致数据全量泄露。排查时务必先跑 `php artisan modules:list` 确认状态。
- **CrudService 绕过 Eloquent 作用域**：NexoPOS 的列表页不走 Eloquent，`StoreScope` 不生效。必须依赖 `ProductCrudFilter`（监听 `CrudHookEvent`）手动拼接底层 SQL。
- **空店铺上下文导致的越权**：旧代码用 `Auth::check()` 判断 CLI 场景，导致中间件加载顺序靠后时误判未登录放行全表。已修复为 `app()->runningInConsole()` + 已登录一律返回空集。
- **测试数据 factory 覆写错误**：使用 `forceFill` 造数时，如果未显式保存或触发事件，可能被模型默认值或 update hook 覆写成默认值（如 store 被覆写为 chain），造数后务必 `SELECT` 确认。
- **API 绕过 Eloquent 作用域产生幽灵商品**：NexoPOS 的 API（如 `POST /api/products`）直接调用 `ProductService::create()`，完全绕过了 `ProductCrud::filterPostInputs()`。如果此时没有店铺上下文，会以默认值 `scope='store', store_id=NULL` 落库，变成谁都看不见的幽灵商品。**已在 `Product::creating` 模型事件中加了兜底拦截**，未来涉及核心模型的写操作，务必在 `creating/saving` 事件中做好最后防线。
- **新用户首次登录提示权限不足**：NexoPOS 核心将权限缓存为 `ns-all-permissions-{$user_id}`（1小时）。用户刚创建或绑定店铺时，缓存过早写入导致空权限。已在 `NsMultiStoreServiceProvider` 中监听 `User`、`UserRoleRelation`、`UserStoreRelation` 的 `saved/deleted` 事件，自动清理该缓存。
- **OrderPayment 跨店缺口**：表 `nexopos_orders_payments` 无 `store_id` 列，`OrderPayment` 模型未挂 `StoreScoped`，但 `nexopos.store.cashier` 角色持有 `nexopos.make-payment.orders` / `nexopos.refund.orders` 权限。直接查询 `OrderPayment`（如 `OrdersService.php` 多处）会跨店读取支付记录；经 `$order->payments()` 关系访问时受父 `Order` 全局 scope 间接保护。本轮不修，后续单独评估（需给表加 `store_id` + 回填 + 加 trait）。
- **模块 migration 异步执行**：CodeBuddy/后台化命令可能在未显式报告时已执行 modules/NsMultiStore/Migrations 下的迁移。判断是否已执行以 nexopos_modules_migrations 表为准，不以 artisan migrate 输出（Nothing to migrate / 被转后台）为准。migration 前 SELECT 若发现记录已存在且三方（权限、角色关联、migration 记录）自洽，可跳过 migration 直接继续，但要 dump 基线并记录来源不明。
- **ModulesService::$options 初始化时序问题**：`$options` 为 typed property，仅在构造函数 Helper::installed() 为真时初始化，但 ModulesService.php:272 也在同条件分支访问。构造时未安装、访问时已安装的 CLI/定时任务场景会抛 'Typed property must not be accessed before initialization'。生产日志有 12 次记录（11/16–12/15，多集中在整点），与本次同步无关。修复方向：构造时无条件初始化 $options，或访问前做延迟初始化/空检查。后续单独修复。
- **prod 分类基线**：prod 已导入便利店模板 51 个公共分类（store_id=null，admin 创建）作为基线，总分类 53（2 原有测试分类 + 51 便利店：一级 11 / 二级 42）。店长后续可基于公共分类微调或补充本店私有分类；模板再次导入时 platform scope 按 store_id IS NULL 查重会命中已存在分类（幂等跳过）。
- **注意"糖果"共存**：id=2 糖果（一级，admin 早期创建）+ id=13 糖果（二级，零食下，模板导入新建）——同名不同层级是 2 个独立分类，合理。如需清理旧 id=2，单独评估。




<laravel-boost-guidelines>





=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.4
- laravel/framework (LARAVEL) - v12
- laravel/mcp (MCP) - v0
- laravel/prompts (PROMPTS) - v0
- laravel/reverb (REVERB) - v1
- laravel/sanctum (SANCTUM) - v4
- laravel/telescope (TELESCOPE) - v5
- phpunit/phpunit (PHPUNIT) - v11
- laravel/boost (BOOST) - v2
- laravel/pint (PINT) - v1
- vue (VUE) - v3
- laravel-echo (ECHO) - v2
- tailwindcss (TAILWINDCSS) - v4

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

For any work touching NexoPOS modules, especially files under `modules/`, module routes, providers, listeners, settings, CRUD, permissions, migrations, POS integrations, frontend assets, Vue/TypeScript module code, menus, widgets, view injection, or module tests, you MUST load and apply the `create-nexopos-module` skill before reading or editing implementation files. Treat this as mandatory even for small fixes and convention questions.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Always use `search-docs` before making code changes. Do not skip this step. It returns version-specific docs based on installed packages automatically.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.

## Product import temporary files

- 导入临时文件自动清理：`ns-multistore:cleanup-import-files`，由 `modules/NsMultiStore/Console/Kernel.php` 调度，每天 03:00（Asia/Shanghai）清理 7 天前的 `imports/*.csv` 和 `imports/errors/*.csv`。手动执行：`--days=N` 指定天数，`--dry-run` 只列不删。
- 分类全局共享（未隔离），店长可建/可改/不可删；`displays_on_pos` 只联动本店 `scope='store'` 商品，平台超管只联动 `scope='platform'` 商品，不影响 platform/chain/其他店。chain 商品状态不随分类联动，后续评估。B 方案（加 `store_id`）为下一轮目标态。
- 商品导入分类隔离风险：`nexopos_products_categories` 没有 `store_id` / `scope`，分类是全局共享；导入按名称严格匹配且**不自动创建**，一级分类限定 `parent_id IS NULL OR parent_id = 0`，二级分类限定 `parent_id = 一级分类ID`；重名时按 `id` 升序取第一条。
- 导入判重与 SKU 预检统一走 `StoreScope` 默认查询：同店/连锁可见范围内条码相同则跳过；SKU 冲突加 `-2`、`-3` 后缀并在导入结果/错误 CSV 中提示。跨店本地商品互不可见，SKU 可以重复；platform 超管导入按全局池查重。
- 门店导入不把 platform 商品当作条码重复：仅当条码命中 platform 商品时，停用当前店对应的 `nexopos_store_products.is_active=false`，不改 `nexopos_products.status`，也不影响其他店铺；SKU 预检显式覆盖本店私有商品与 platform 商品（无论 `status` / `is_active`），命中只加 `-2/-3` 后缀，不下架。`ImportProductsJob::handle()` 会按任务携带的店铺/操作者重建 `current_store_id` / `current_store` / `visible_store_ids`，保证同步与异步导入行为一致。
- chain 商品不支持门店覆盖：门店/连锁导入的条码判重仍按 `StoreScope` 可见范围包含 chain 商品，命中同条码即跳过；SKU 预检范围与条码判重一致：本店私有商品 + 所有 platform 商品 + 连锁体系内 chain 商品（`store_id IN visible_store_ids`）。platform 超管导入只查 platform 商品。
- `resources/ts/components/ns-product-import-button.vue` 的 `importUrl` 由后端 `ProductCrud@getCrudConfig` filter 注入到 `crudConfig.productImportUrl`，组件从 `config` prop 读取；改导入路由时只需改后端路由名解析，不再改 Vue 组件。

## 本轮验证记录与遗留待办

- `RenderCrudTableFooterEventListener` 是核心 Listener：`app/Listeners/RenderCrudTableFooterEventListener.php` 必须保留。曾误迁到 `modules/NsMultiStore/Listeners/`，导致模块禁用时订单 footer、商品数量弹窗、商品历史、库存调整详情消失。多店铺功能增强不应把核心 Listener 搬进模块；正确做法是核心保留，模块如需扩展则新建独立 Listener 监听同一事件。
- SKU/barcode 查重范围随上下文变化：导入层已统一按可见范围（本店 + platform + chain）处理；核心 Web 路径仍受 `StoreScope` 影响，后续做架构调整统一。
- `StoreOwnershipTest::test_store_admin_can_open_own_store_settings` 偶发失败是测试自身 flaky：`assertSee( $store->name )` 默认按 HTML 转义，期望 `O&#039;Conner-Hauck`，而 JSON form-config 响应里是原始 `O'Conner-Hauck`；只有 Faker 生成含撇号的店铺名时触发，与分类权限/多店隔离无关。后续可改成 `assertSee( $store->name, false )` 消除抖动。

## 运维坑：pts/0 形态 queue:work 反复重生

- `ps aux` 里看到 `php artisan queue:work` 带 `pts/0` 且 kill 后 PID 变化、形态不变，通常是 podman 容器 worker（`nexopos-worker` / `nexopos-prod-worker`）的 `conmon --full-attach -t` 伪终端表现，不是宿主机 wrapper 循环。
- 排查顺序：`pstree -p <pid>` → `ps -o pid,ppid,user,tty,cmd -p <pid>`；若 PPID 是 `conmon`，用 `podman ps --format '{{.Names}} {{.Pid}}'` 对上容器名，**不要盲目反复 kill 宿主机 PID**。
- 这类 worker 用 dev .env（mysql jobs 表），不写 `tests/database.sqlite`，不阻塞测试库重建；真正常见损坏原因是 PHPUnit 并发或中断。重建前只需确认 `ps aux | grep -E 'phpunit|multistore\.xml' | grep -v grep` 为空。
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Podman 4.9.3 rootless 运行时坑

1. `podman exec` 报 `crun: error opening file .../status: No such file or directory` 时，先检查 `XDG_RUNTIME_DIR` 是否被错误指到类似 `.../deepseek-harness/.../.xdg-runtime` 的路径。所有 podman 命令前内联 `XDG_RUNTIME_DIR=/run/user/1000` 即可绕过，例如 `XDG_RUNTIME_DIR=/run/user/1000 timeout 30 podman exec -u www-data nexopos-php php -v`。只有宿主机终端也报同样错误时，才需要 `sudo reboot`。
2. 绝对不要运行 `podman system migrate`：在 rootless 下它会停止所有容器（包括生产容器），且卡死容器对 SIGKILL 也可能无响应。
3. `nexopos-worker` 的 `stdin_open/tty` 会让 `podman start` 卡住。临时方案是在 php 容器内后台跑队列：`podman exec -d -u www-data nexopos-php php artisan queue:work --sleep=3 --tries=3 --max-time=3600`，并确认只有 1 个进程。根本解决是移除 worker 的 `stdin_open/tty` 或升级 Podman；实施前需用户确认。
4. **worker 以 root 写缓存导致 FPM 500**：`nexopos-worker`（`queue:work`）以 root 运行，处理任务时经 `ModulesServiceProvider` 调 `Helper::installed()`，把 `ns-core-installed` 缓存（TTL 60s）写成 root 属主；到期重写时 FPM 的 www-data 写不进，`InstalledStateMiddleware` 抛 `file_put_contents ... Permission denied` → 进度端点 500（宿主看属主为 `cui:cui`，因 rootless 映射 `0→1000`）。**修复**：`chown -R www-data:www-data storage/framework/cache` 仅一次性；持久方案是 ACL（www-data 容器 UID 82 → 宿主 100081）：
   ```bash
   XDG_RUNTIME_DIR=/run/user/1000 podman unshare sh -lc \
     "setfacl -R -m u:82:rwX '$CACHE' && find '$CACHE' -type d -exec setfacl -m d:u:82:rwX {} +"
   ```
   （`$CACHE` 为宿主绝对路径，dev=`/home/cui/nexopos-dev/storage/framework/cache`，prod=`/opt/nexopos-production/storage/framework/cache`）。验证：`getfacl` 见 `default:user:100081:rwx`，且 www-data 能以 `r+` 打开 root 属主文件。
5. **queue worker command 的 `--queue` 队列分流**：导入任务（`ImportProductsJob`）用独立 `imports` 队列，避免被产品创建/更新连带的 `ComputeCategoryProductsJob` + `BroadcastableModelEventOccurred`（每产品 1 条，数千条）饿死。worker command 必须为 `php artisan queue:work --queue=imports,default --sleep=3 --tries=3 --max-time=3600`（`--queue=imports,default` 严格优先消费 imports 再回 default）。**该 command 必须写进 git 的 compose 文件**（dev=`podman-compose.dev.yml`、prod=`podman-compose.prod.yml`，两者均被 git 追踪），不要只留本地：否则 prod `git pull` 会覆盖或产生未提交 M。注意 `podman restart` 不会重读 compose 的 command，改 command 后必须 `podman-compose ... up -d --force-recreate queue-worker`。
6. **nginx resolver 根治 php 重启 502 + DNS 偶发超时（2026-12-18 方案 2 接受现状）**：`docker/nginx.conf`（dev，DNS=`10.89.7.1`）/ `docker/nginx.prod.conf`（prod，DNS=`10.89.1.1`）改用 `resolver <网关> valid=2s ipv6=off` + `set $php_upstream "php:9000"` + `fastcgi_pass $php_upstream` + `fastcgi_connect_timeout 2s`；prod compose 挂载切到 `nginx.prod.conf`。**验证标准**：重启 php 后用「轮询至 200（每 2s 一次，最多 60s）」而非固定 `sleep 8` 后单次 curl——Podman rootless aardvark-dns 偶发查询超时是上游已知 bug（issue #389：容器重启 SIGHUP 刷新窗口丢包），前几次可能超时，几十秒内自愈，**绝不永久 502**，无需重建 nginx。**不采用**：静态 IP（方案 3，podman-compose 1.0.6 忽略 `ipv4_address`，issue #1090/#817/#678/#1299，且需删网重建全部容器）、`resolver_timeout 1s`（把"慢但成功"变"1s 快速 502"，失败率反升）。

## 故障链复盘：--requires 竞态 → rootlessport 整体失效 → tc.log 损坏 → ENOSYS（2026-12-21）

一次 prod nginx 重建引发连锁故障，最终靠**第 3 次 reboot** 恢复。以下为关键陷阱与定性方法，避免重蹈覆辙。

### 触发与放大链

1. `podman-compose up -d nginx` 的 `--requires` 会连带重启依赖容器（php/db/redis），此时再手动 `podman restart nexopos-prod-php` 形成**双重重启竞态**，php-fpm 两次收到 SIGTERM 退出。
2. 恢复时用 `podman-compose exec` 跑 artisan 会注入 compose 的 `environment`（`DB_DATABASE=nexopos_dev` / `DB_PASSWORD=nexopos_secret`），覆盖 prod `.env` 的 `nexopos`/`123456` → `SQLSTATE[HY000][1045] Access denied`。**所有 prod artisan 必须用 `podman exec -u www-data nexopos-prod-php php artisan ...` 直连**（dev 测试同理，见「环境变量覆盖陷阱」）。
3. `podman stop/rm` 频繁报 `timed out waiting for file /run/user/1000/libpod/tmp/exits/<id>`（conmon 退出文件假死）：容器实际已停但状态卡 `Stopping`。**处理**：直接重试 `podman rm -f`（第一次超时让容器转 `Exited`，第二次即成功），不要反复 kill。
4. 删容器时若报 `has dependent containers which must be removed before it`，按依赖顺序删：nginx → php → worker → db。

### rootlessport 端口转发整体失效（本次核心故障）

- 症状：所有映射端口（8080/8081/临时 8181）都是 TCP `Connected` → 发 `GET /` → `Recv failure: Connection reset by peer`（curl exit 56），且 **nginx access log 无新记录**（请求根本没进 nginx）。
- 定性步骤（按顺序）：
  1. **curl 必须加 `--noproxy '*'`**——沙箱注入 `http_proxy=127.0.0.1:39123`，否则连的是代理，输出无效。
  2. 容器内 `netstat -ltnp | grep :80` 确认 nginx 监听；`tail /var/log/nginx/access.log` 会卡死（它是 `/dev/stdout` 符号链接），改用 `podman logs --tail N <nginx>` 看请求是否到达。
  3. 容器内 `wget 127.0.0.1` refused 但 `nc -vz 127.0.0.1 80` = open——busybox wget 走 IPv6 的假象，不能作为判据。
  4. `ss -ltnp | grep <port>` 看 rootlessport 是否监听；`readlink /proc/<rootlessport>/ns/net` 与容器 `State.Pid` 的 ns 对比（本次相同，排除跨 netns/IP 变化）。
  5. **决定性实验**：起临时容器绑新端口（如 `podman run --rm -d --name test -p 8181:80 nginx:1.27-alpine`），curl 8181。若新容器也 reset → rootlessport 层整体故障，不是特定端口残留。
- **不要 kill rootlessport**（7553/7734 这类不占端口的是 dev db/redis 内部通信通道）：kill 后 dev php → db 报 `MySQL server has gone away`，且会触发 db 的 tc.log 损坏。
- 本次结论：重建 nginx、kill 全部 rootlessport、清 netns 均无效；**只有 reboot 能重置 rootlessport 转发层**。第 1 次 reboot 修好了 DB/conmon 但没修好 rootlessport；第 3 次 reboot 才彻底恢复。

### MariaDB tc.log 损坏（force stop/重启 db 后）

- 症状：`Bad magic header in tc log` → `Can't init tc log` → `Aborting`，容器反复 `starting → unhealthy`。
- 修复：备份并移除损坏的 tc.log。因 rootless 下 `podman unshare` 报 `newuidmap: Operation not permitted`（沙箱限制），改用**临时容器挂载卷**操作：
  ```bash
  podman run --rm -v <volume>:/data docker.io/library/nginx:1.27-alpine \
    sh -lc 'mv /data/tc.log /data/tc.log.bak-$(date +%F)'
  ```
- dev db 移除 tc.log 后仍遇 ENOSYS（见下），最终仍靠 reboot 恢复。

### syscall ENOSYS 扩散（宿主运行时层退化）

- 症状：MariaDB entrypoint 报 `line 115: /dev/null: Function not implemented`、`line 116: /usr/bin/awk: Function not implemented`，`awk: libsigsegv.so.2: Error 38`；nginx 报 `unlink() /run/nginx.pid failed (38: Function not implemented)`。
- 定性：临时 mariadb 容器和 prod db 里 `awk` 都正常（`awk 'BEGIN{print 1+1}'` = 2）、SecurityOpt 都为空、镜像相同 → 只有特定容器出现 ENOSYS，是宿主 syscall/netns 层残留状态，**容器层操作（重建容器/清 tc.log/清 netns）全部无效，只有 reboot 能修**。
- netns 失效伴随 `setns: Invalid argument` + `/run/user/1000/netns/netns-<uuid>` 退化成 0 字节普通文件：`unlink` 掉失效文件后 `podman start` 可解。

### 运维纪律（血泪）

- **reboot 前必须做 DB volume 离线备份**，且**备份不能放 `/tmp`**（systemd-tmpfiles 会清空）：放持久化路径如 `/home/cui/backups/nexopos-<date>/`，并生成 SHA256SUMS。备份用临时容器挂载卷 tar（alpine拉不下来时用本地已有的 `nginx:1.27-alpine`）。
- sandbox 下 `sudo reboot` 被 `no new privileges` 拦截，需用户在本机终端执行；`podman system migrate` 铁律禁用（见上第 2 条）。
- 沙箱 `curl` 默认走代理，**所有本机端口验证必须 `--noproxy '*'`**。
- 恢复顺序：先确认 prod 数据容器 healthy + 站点 200 → 再处理 dev；dev db 冷启动需等 healthy（约 15s），用 `podman exec <db> mariadb-admin ping -u root -proot_secret` 确认。
- reboot 后 prod 容器按 `restart: unless-stopped` 自动起，dev 容器是 `Created` 需手动 `podman-compose ... up -d` 拉起（含本次被删的 nginx/php/worker）。

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== laravel/v12 rules ===

# Laravel 12

- CRITICAL: ALWAYS use `search-docs` tool for version-specific Laravel documentation and updated code examples.
- Since Laravel 11, Laravel has a new streamlined file structure which this project uses.

## Laravel 12 Structure

- In Laravel 12, middleware are no longer registered in `app/Http/Kernel.php`.
- Middleware are configured declaratively in `bootstrap/app.php` using `Application::configure()->withMiddleware()`.
- `bootstrap/app.php` is the file to register middleware, exceptions, and routing files.
- `bootstrap/providers.php` contains application specific service providers.
- The `app/Console/Kernel.php` file no longer exists; use `bootstrap/app.php` or `routes/console.php` for console configuration.
- Console commands in `app/Console/Commands/` are automatically available and do not require manual registration.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.
- Laravel 12 allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== phpunit/core rules ===

# PHPUnit

- This application uses PHPUnit for testing. All tests must be written as PHPUnit classes. Use `php artisan make:test --phpunit {name}` to create a new test.
- If you see a test using "Pest", convert it to PHPUnit.
- Every time a test has been updated, run that singular test.
- When the tests relating to your feature are passing, ask the user if they would like to also run the entire test suite to make sure everything is still passing.
- Tests should cover all happy paths, failure paths, and edge cases.
- You must not remove any tests or test files from the tests directory without approval. These are not temporary or helper files; these are core to the application.

## Running Tests

- Run the minimal number of tests, using an appropriate filter, before finalizing.
- To run all tests: `php artisan test --compact`.
- To run all tests in a file: `php artisan test --compact tests/Feature/ExampleTest.php`.
- To filter on a particular test name: `php artisan test --compact --filter=testName` (recommended after making a change to a related file).

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

</laravel-boost-guidelines>
