# 软件文件管理

软件配置 → 文件管理。文件属于单个软件；不会改动登录返回字段或验证数据 a[2]。

## 后台操作

- 文件标识例如 `update` 或 `config`，1–64 位字母、数字、下划线、短横线。
- 版本号可选；上传相同标识替换原文件，版本号与软件基本配置的版本号各自独立。
- 支持下载、启用/停用、替换、删除和复制 SHA-256 校验值；列表每页 20 条。
- 需要现有“修改软件”权限；写操作使用 CSRF 校验并记录审计日志。
- 单文件上限 100 MB，存储在 `storage/app/private/application-files/`，不是公开静态文件；不会执行上传内容。
- 替换、删除会删除旧文件。请在操作前自行保留需要的历史更新包；不提供版本历史。

## 客户端

仅调用 `BSphpSeSsL.in` 获取连接标记不够，必须完成卡密/账号登录绑定。

现有 AppEn 加密接口：加密前的参数为：

```text
api=file.get&file_key=update&BSphpSeSsL=SESSION&key=DEVICE
```

继续使用现有 AppEn 封包与响应解密流程。成功解密后的正文是 `01|{JSON}`，仅在第一个 `|` 处分割；JSON 字段与下方 data 一致。认证失败保持既有错误响应规则；不存在的文件在 AppEn 中沿用业务 404 / HTTP 200 约定。

也提供 HTTPS JSON 接口（软件代号替换 1002）：

```http
POST /api/v2/software/1002/files/update
Content-Type: application/json

{"BSphpSeSsL":"SESSION","device_id":"DEVICE"}
```

成功响应的 `data` 含：`file_key`, `version`, `name`, `size`（字节）, `sha256`, `download_url`, `expires_at`（UTC）。下载地址 5 分钟有效，不含明文会话标记；取文件时再次校验会话、设备、软件状态及卡密/账号有效期。

未登录、超时、撤销、冻结、错误设备或其他软件的会话不能取文件。地址签名被修改/过期返回 403；文件停用、删除、内容被替换、磁盘文件不存在时原地址不能下载。相同内容重新上传的地址在有效期内仍可下载相同字节。

下载完成后客户端必须自行校验 SHA-256，再由客户端决定是否安装/替换；此功能不自动执行或安装文件。下载地址仍是短期凭据，不应公开、写入客户端普通日志或转发给其他人；部署必须使用 HTTPS。

## 部署

从修改副本应用补丁到原工程后，在部署目录执行（根据服务器调整 PHP 路径）：

```sh
/opt/homebrew/opt/php@8.3/bin/php artisan migrate --force
npm run build
/opt/homebrew/opt/php@8.3/bin/php artisan optimize:clear
```

备份数据库后再迁移。确保 `storage` 可写；生产环境设置 PHP `upload_max_filesize=100M`、`post_max_size=110M`，Nginx `client_max_body_size 110m`（并检查上游代理限制）。不要把私有文件目录链接到 public，也不需要 `storage:link`。

回滚脚本只恢复本次改动的源代码，不更改生产数据库、不删除已上传数据。删除新增表或更新包需要单独备份并明确执行。自动化测试仅使用独立内存 SQLite，未操作原工程生产数据库。
