# NexoPOS 多店铺 E2E 回归脚本

本目录归档 dev 8081 多店铺 POS 的 Playwright（Node ESM 直接调用 `playwright` 库）端到端回归脚本。脚本按 A–I 全功能回归清单整理，仅依赖仓库已有 `node_modules/playwright` 与系统 Chrome，不新增第三方依赖，也不通过 `playwright.config.ts` 的 test runner 执行。

## 前置条件

- dev 服务运行于 `http://192.168.1.51:8081`（`E2E_BASE_URL` 可覆盖），Podman 容器 `nexopos-php`、`nexopos-db`、`nexopos-worker` 正常。
- `/usr/bin/google-chrome`（`E2E_CHROME_PATH` 可覆盖），`XDG_RUNTIME_DIR` 默认 `/run/user/1000`。
- 登录凭据与 DB 密码**不入库**，必须显式通过环境变量传入，缺失时脚本立即报错退出。
- 脚本从仓库根目录或任意目录执行均可；DB 备份/还原辅助脚本使用 `podman exec` 访问 dev 容器。

## 环境变量

| 变量 | 默认值 | 说明 |
|---|---|---|
| `E2E_USER` | 无（必填） | 登录账号，缺则退出 |
| `E2E_PASS` | 无（必填） | 登录密码，缺则退出 |
| `E2E_DB_PASS` | 无（必填） | dev MariaDB 密码，仅辅助 `.sh` 与 `config.db.pass()` 使用 |
| `E2E_BASE_URL` | `http://192.168.1.51:8081` | dev 地址 |
| `E2E_OUT_DIR` | `scripts/e2e/screenshots/` | 截图与临时 JSON 快照输出目录（已 `.gitignore`） |
| `E2E_CHROME_PATH` | `/usr/bin/google-chrome` | Chrome 可执行文件路径 |
| `E2E_DB_USER` / `E2E_DB_NAME` | `nexopos` / `nexopos_dev` | dev DB 账号与库名 |
| `E2E_PHP_CONTAINER` / `E2E_DB_CONTAINER` / `E2E_WORKER_CONTAINER` | `nexopos-php` / `nexopos-db` / `nexopos-worker` | Podman 容器名 |

`lib/config.mjs` 负责环境变量校验与默认值；`lib/common.mjs` 提供 `launch()`、`login()`、`clearOverlays()`、`shot()`、`assert()`、`norm()` 公共封装。

## 运行方式

```bash
export E2E_USER='<dev 账号>' E2E_PASS='<dev 密码>' E2E_DB_PASS='<dev DB 密码>'
node scripts/e2e/e2e-reorder-ui.mjs          # 只读类脚本
node scripts/e2e/e2e-store-order.mjs save    # 写操作类，需先备份再还原
node scripts/e2e/e2e-store-order.mjs restore
```

`package.json` 中的 `e2e:*` 命令为常用入口（变量仍需先 export）：`npm run e2e:cart-tabs`、`npm run e2e:cleanup`、`npm run e2e:shift`、`npm run e2e:reorder-ui`、`npm run e2e:store-order`、`npm run e2e:reorder-restore`。

## 脚本 → 功能映射

| 脚本 | 覆盖功能 | 数据影响 |
|---|---|---|
| `reg-shift-sales.mjs` | A 开班→收银→组合付款→交接班→关班完整对账 | 写订单/收银台，需 DB 快照还原 |
| `e2e-refund.mjs` | A 退款、交接班退款列、历史详情与差额对账 | 写订单/退款/收银台，需 DB 快照还原 |
| `e2e-round16.mjs` | A 抹零切换/取消恢复与总计 | 仅内存购物车，无写库 |
| `e2e-round18.mjs` | A/B 折数口径（9 折/8.5 折）、折扣叠加、历史详情无折数文案 | 仅内存购物车，无写库 |
| `e2e-cart-tabs.mjs` | C 多标签页创建/切换/9 上限/结账后标签重置/挂单 | `POST /api/orders` 已 stub，无写库 |
| `e2e-cart-tabs-live.mjs` | C 实时布局（侧栏宽度/垂直标签/左右顺序） | 无写库 |
| `e2e-defaults-on-new-tab.mjs` | C 新标签默认客户/订单类型、隔离、清空与重置 | 无写库 |
| `e2e-cart-tabs-hold.mjs` | D 挂单多标签行为 | `POST /api/orders` 已 stub，无写库 |
| `reg-hold-history.mjs` | D 挂单直接提交、默认标题、订单弹窗四标签与改名/备注/折扣/加商品/恢复付款 | 写订单，需 DB 快照还原 |
| `reg-cart-delete-clear.mjs` | E 删除商品减量 3→2→1→移除、清空购物车二次确认与默认值恢复 | 仅内存购物车，无写库 |
| `e2e-suggested-categories.mjs` | F 系统推荐预览/覆盖率/词库/防噪/缺口分类 | 写分类与商品，自动调用 `suggested-e2e-db.sh` 还原 |
| `e2e-auto-categories.mjs` | F 自动分类规则执行/排除/防噪 | 写商品分类，自动调用 `auto-rules-db.sh` 还原 |
| `e2e-progress.mjs` | F 进度条排队/运行/完成/失败与 worker 重启恢复 | 写分类与商品，自动调用 `suggested-e2e-db.sh` 还原，并临时停启 worker |
| `reg-cleanup.mjs` | G 分类清理弹窗样式/关闭/停用与删除/平台锁定 | 写分类，自动调用 `category-cleanup-e2e-db.sh` 还原 |
| `e2e-store-order.mjs` | H 店铺级排序覆盖（L1/L2/商品）、恢复默认、`sort_by=price_asc` | 写 store options，需 `h-options.sh backup/restore` |
| `e2e-reorder-ui.mjs` | H 拖拽弹窗 6 列/5 列布局、展开收起、拖拽保存 | 写 store options，需 `h-options.sh backup/restore` |

辅助脚本：`category-cleanup-e2e-db.sh`、`suggested-e2e-db.sh`、`auto-rules-db.sh`（`backup|diff|restore|cleanrule|cleanup`），`h-options.sh`（`backup|restore`）。

## 数据还原注意事项

- 写订单/收银台的脚本（`reg-shift-sales.mjs`、`e2e-refund.mjs`、`reg-hold-history.mjs`）会真实落库，运行前应对 dev DB 做完整备份并按 ID 精确还原；不要在 prod 上执行任何脚本。
- F/G/H 脚本内含自动备份/还原逻辑，但 H 的 `h-options.sh` 需手工在前后调用 `backup`、`restore` 才能恢复 `ns_pos_category_order` / `ns_pos_product_order` 原值。
- 截图与临时 JSON 快照默认写入 `scripts/e2e/screenshots/`（已加入 `.gitignore`），可用 `E2E_OUT_DIR` 覆盖。
