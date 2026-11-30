# 登录 / helper 首次心跳运行参数（联调副本，未部署）

## 顺序

1. 主程序按现有 AppEn/Wire v3 登录，并附加 `ih={"cm":0,"role":"launcher"}`。自检失败时仍发送 `cm=1`，但本地绝不授权启动。
2. 登录只建立会话；卡密协议 fields[2]、账号协议 fields[3] 为空，JSON payload/encrypted_payload 为空。不再从登录获取 a1/a2/a3。
3. 主程序可在有效会话下协商 mdh 文件版本；bootstrap v2 只交接会话、设备、有效期、startID，不含 world/a1/a2/a3。
4. helper 自检后首次发心跳：现有 `api=timeout.ic`（账号软件为 timeout.lg），原 BSphpSeSsL/key/appsafecode，再加 `runtime_request=1`、`ih={"cm":0,"role":"helper"}`。
5. 会话/设备/授权/黑名单正常，明确 cm=0 且无 tm/dc/c 异常、角色 helper、运行参数配置有效时，才下发运行参数。首次未收到合法 a1 不放行读取/绘制；主程序登录成功不等于 runtimeAllowed。
6. 后续心跳 runtime_request=0，不重复下发这三个值；helper 内存内沿用 a1，仍受有限租期与周期心跳控制。首次网络失败可在有效会话内重试；服务端不将 runtime_request 视为不可伪造的一次性证明。

## 数据来源与响应位置

后台现有 verification_data 填：

```text
0x16a627b0,0x21ADEC,0x610A0
```

分别对应 a1/a2/a3。兼容只配置一个 32 位非零十六进制 a1；三个值时必须全部合法，不部分下发。不是写死到客户端。

| 从0开始的位置 | 内容 |
|---|---|
| 0..3 | 原 code / session / appsafecode / server_time |
| 4 | 原旋转上报令牌 |
| 5 | 原日级校验 |
| 6 | a1，现有日级 secondary 编码，10位十六进制 |
| 7 | a2，同上；单值配置时为空 |
| 8 | a3，同上；单值配置时为空 |
| 9 | runtime-v1 |

仍由现有 Wire v3 外层认证/加密。客户端验证外层、session/safe-code 回显及日级校验后解析运行参数。当前只用 a1 设置 worldRVA，a2/a3 只解析、不接入其他功能；不把明文参数写入状态日志或 bootstrap。

## CRC 异常及对外表现

- 登录或心跳 ih.cm=1：处置模式 enforce 会沿现有链路记录 CRC、拉黑设备，已有会话进入 security_blocked。卡密登录对外仍是“卡密不存在”。
- 已拉黑会话再次心跳：code=5026，fields[6..8] 均空，fields[9]=卡密不存在；客户端显示“卡密不存在”。不返回运行参数。
- observe 仍只记录，不擅自修改后台策略，但 CRC 异常心跳同样不返回参数；disabled 也不能令 cm=1 获发参数。缺失/格式错误/非helper提示不发参数。
- 本地自检失败会先关闭运行权限，再发异常上报；无论服务器响应或网络失败，都不因该请求重新放行。
- **cm 和 role 是客户端上报，不是远程可信证明。**不能保证已被攻击者控制的客户端一定如实报告；这里是条件下发与处置机制，不是不可绕过的反篡改认证。

## 发布与验证边界

登录数据字段改变，依赖登录 a1 的旧客户端不兼容，客户端和服务端必须配套发布；本轮只修改原有两组 MODIFIED_FILE。无线上代码/数据库/设备安装改动。保留版本协商、先删后下载及现有下载 SHA/签名检查；固定旧SHA仍可能拒绝新 mdh，不声称任意跨版本热更新已成功。真机权限、签名、安装和HUD尚未测试。
