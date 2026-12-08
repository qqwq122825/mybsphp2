import test from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import { readAdminList } from '../../resources/js/admin-ui/read-list.js';
import { readFileSync } from 'node:fs';
test('status header preserves a server sort URL, clean label, direction and accessible hint', () => {
 const doc=new JSDOM(`<div data-list-kind="users"><section class="bsphp-user-panel"><header><h2>软件用户管理</h2></header><form class="admin-filter-bar"><input type="hidden" name="status_sort" value="asc"></form><table><thead><tr><th data-column-label="状态" data-sort-href="/admin/users?keyword=x&amp;status_sort=desc" data-sort-order="asc" data-sort-title="切换状态倒序"><a>状态 ↑</a></th><th>备注</th></tr></thead><tbody><tr><td>正常</td><td>测试</td></tr></tbody></table></section></div>`,{url:'https://example.test/admin/users'}).window.document;
 const page=readAdminList(doc.querySelector('[data-list-kind]'));
 assert.equal(page.columns[0].label,'状态');
 assert.deepEqual(page.columns[0].sort,{href:'/admin/users?keyword=x&status_sort=desc',order:'asc',title:'切换状态倒序'});
 assert.equal(page.columns[1].sort,null);
 assert.deepEqual(page.filter.hidden,[['status_sort','asc']]);
 const vue=readFileSync(new URL('../../resources/js/admin-ui/AdminList.vue',import.meta.url),'utf8');
 assert.match(vue,/#header/); assert.match(vue,/:href="column.sort.href"/);
});
