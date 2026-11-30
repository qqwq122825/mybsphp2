# 软件文件管理：每个 App 一个默认文件接口

软件配置 → 文件管理。上传表单只保留“选择文件”和“上传文件”，不用填写文件标识、版本号或下载地址。支持没有后缀的主程序文件；不会修改文件字节，不自动安装或执行。

## 后台选择文件

- 每个软件独立管理多个文件，文件名可以相同；每次上传都新增一条记录，不覆盖、删除旧文件。
- 第一次上传自动启用。以后上传的文件默认未启用，点击“启用此文件”才切换；同一软件同时只启用一个文件。
- 切换时自动停用原文件，文件仍保留，可随时切回；其他软件的启用状态不受影响。
- 可以下载、删除、停用。停用或删除当前文件后，接口返回“文件不存在或已停用”，不擅自切换到其他文件。上传后续文件也不会自动解除这一停用状态。
- 文件存储在 `storage/app/private/application-files/`，单文件上限 100 MB。后台操作使用现有软件修改权限、CSRF 与审计日志。
- 旧版同一软件若有多个启用文件，升级迁移会只保留其中最后上传的一份为启用，其余文件保留、停用。

## 内置 App API：只走 AppEn

文件申请统一使用现有软件 AppEn 地址（后台文件管理页可复制），不再提供独立的 JSON POST 文件元信息接口。旧 `/api/v2/software/{code}/file` 与 `/files/{fileKey}` 返回 404；不要把这些地址改成 GET。

加密前业务参数（字段名沿用软件通信配置，以下为默认 api/key）：

```text
api=file.get&BSphpSeSsL=SESSION&key=DEVICE
```

沿用现有 AppEn 封包、加密、验签、解密和 HTTP 传输方式，每次使用新 nonce。必须先完成登录绑定；仅申请 BSphpSeSsL.in 不算登录。不重复传卡密、不传文件名或 file_key。

成功解密正文为 `01|{JSON}`，只在第一个 `|` 处分割。JSON 字段为 `name`、`size`（字节）、`sha256`、`download_url`、`expires_at`（UTC）。失败可能直接返回普通 JSON `ok:false/error`，包括 HTTP 200 下的业务失败（如 FILE_NOT_FOUND，business_status=404）；必须同时检查 HTTP 状态和 ok:false，再决定解密。

### 一次性下载

每次调用 file.get 签发独立 download_url，有效期 5 秒，绑定申请时 IP。只能同一 IP 在签发后 5 秒内开始 GET；5 秒是请求开始窗口，不要求整个文件在 5 秒内传完。IP 不符返回 403 / FILE_DOWNLOAD_IP_MISMATCH，不消费票据。客户端普通 GET 获取原文件二进制，然后比对 SHA-256。首个通过签名、授权、黑名单及文件状态检查的 GET，在传输前通过数据库条件 UPDATE 原子领取；重复或并发请求只有一人能领取，其余返回 HTTP 410 / FILE_DOWNLOAD_USED。消费记录不依赖缓存，清缓存或重启不会恢复已用链接。上线前签发的旧链接无票据，也不能使用。

一次指一次领取尝试，不代表保证完整收到文件：断网或下载中断必须重新调用 file.get；不支持 Range/断点续传（416），HEAD 返回 405，二者均不消耗票据。未使用票据到期失效，签名过期返回 403。客户端不得预取链接。

软件关闭、会话超时/撤销、设备拉黑或授权过期均拒绝。后台切换文件后旧文件链接不可用。单次领取只能防重复，不防链接泄漏后的抢先领取，不阻止已下载文件被复制；不得宣称完整防转用。使用 HTTPS，不记录完整链接或会话。

后台上传、启停、删除及管理员下载保持原有接口和权限。AppEn 本身依旧使用现有 HTTP POST 封包，不是取消所有 POST。

### 沿用登录 IP 与心跳/CRC 处置

IP 统一沿用登录和心跳现有的 `$request->ip()` 解析规则；不再增加 FILE_DOWNLOAD_TRUSTED_PROXIES 或文件专用代理配置。仍校验申请地址和随后的 GET 所解析 IP 一致，不新增登录 IP 持久绑定字段。现有全站代理头可信边界不变，因此这不是可靠的设备身份证明；同 NAT 或可伪造代理头场景不能宣称完整防转用。

文件申请和下载均复用 ClientSessionService::heartbeat：CRC 心跳或 security.report 在现有 enforce 处置模式下将设备/会话标记为 blocked/security_blocked 后，新的 file.get 返回 401 且无 download_url，已签发链接也返回 401 且不返回文件。不会另造 CRC 协议，也不替客户端重新扫描。observe 模式仍只记录，不暗改为自动拦截；尚未上报/尚未处置的异常无法凭空得知，不能宣称“每次下载都证明 CRC 正常”。

保留签发后 5 秒开始窗口和数据库原子单次领取。一次性链接不能阻止已下载文件被复制。

## 部署

在实际部署目录备份数据库后执行：

```sh
php artisan migrate --force
npm run build
php artisan optimize:clear
```

确保 storage 可写。若需要上传接近 100 MB 的文件，PHP 可配置 `upload_max_filesize=100M`、`post_max_size=110M`，Nginx `client_max_body_size 110m`，并检查上游代理限制。无需公开私有目录、无需 storage:link。

回滚脚本只恢复源代码/构建产物，不修改生产数据库或上传文件。新增 application_file_downloads 迁移用于一次性票据；历史上传文件不变。测试使用内存 SQLite，未操作原工程数据库。
