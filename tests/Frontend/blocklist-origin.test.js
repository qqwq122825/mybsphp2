import test from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import { readAdminList, contentText } from '../../resources/js/admin-ui/read-list.js';
test('blacklist original reason, code, evidence, time and current hit survive the table adapter', () => {
 const document=new JSDOM(`<div data-list-kind="logs"><section class="admin-table-shell"><header><h2>黑名单请求日志</h2></header><table><thead><tr><th>真实原因</th><th>客户端提示</th></tr></thead><tbody><tr><td><strong>进入黑名单：套卡探测达到阈值</strong><small>原因码：C0 · 全局设备黑名单</small><small>套卡探测 CARD_EXPIRED 达到 3 次 / 120 秒</small><small>历史记录回查 · 封禁记录时间 2026-12-20 02:59:01</small><small>本次拦截：设备已进入安全封控。（DEVICE_BLOCKED）</small></td><td>卡密不存在</td></tr></tbody></table></section></div>`).window.document;
 const page=readAdminList(document.querySelector('[data-list-kind]'));const reason=contentText(page.rows[0].cells[0].content);
 for (const part of ['进入黑名单：套卡探测达到阈值','原因码：C0','CARD_EXPIRED','120 秒','历史记录回查','2026-12-20 02:59:01','DEVICE_BLOCKED']) assert.ok(reason.includes(part),part);
 assert.equal(page.rows[0].cells[1].text,'卡密不存在');
});
