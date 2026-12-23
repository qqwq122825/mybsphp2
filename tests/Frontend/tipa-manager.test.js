import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import { readSoftwareForm, formSubmission } from '../../resources/js/admin-ui/read-software.js';

const config = { url: '/admin/applications/a/tipa', csrf: 'admin-csrf' };
const markup = readFileSync(new URL('../../resources/views/admin/applications/tipa.blade.php', import.meta.url), 'utf8')
    .split('@endphp')[1].replace('@json($tipaConfig)', JSON.stringify(config));
const html = '<main data-software-config-native><div data-config-form data-default-config-tab="basic">' +
    '<button data-config-tab="basic"><strong>基本配置</strong></button><button data-config-tab="files"><strong>文件管理</strong></button>' +
    '<button data-config-tab="tipa"><strong>TIPA 管理</strong></button><form><input type="hidden" name="_token" value="settings">' +
    '<div data-config-panel="basic"></div><div data-config-submit-bar></div></form><div hidden data-config-panel="tipa">' +
    markup + '</div></div></main>';

test('TIPA tab metadata stays out of normal settings updates', t => {
    const dom = new JSDOM(html);
    t.after(() => dom.window.close());
    const page = readSoftwareForm(dom.window.document.querySelector('main'));
    assert.deepEqual(page.tabs.slice(-2).map(tab => tab.label), ['文件管理', 'TIPA 管理']);
    assert.deepEqual(page.tipa, config);
    assert.deepEqual(Object.fromEntries(formSubmission(page, {})), { _token: 'settings' });
});

test('native fallback lazily lists packages and shows the link without fetching it', async t => {
    const dom = new JSDOM(html, { runScripts: 'outside-only', url: 'https://example.test/admin/applications/a/edit' });
    t.after(() => dom.window.close());
    const { window } = dom;
    const { document } = window;
    const requests = [];
    window.fetch = async (path, options) => {
        requests.push([path, options.method, options.headers['X-CSRF-TOKEN']]);
        return { ok: true, json: async () => options.method === 'GET'
            ? { rows: [{ public_id: 'abc', original_name: '<b>test</b>.tipa', created_at: '10:10' }], total: 1, per_page: 20, page: 1 }
            : { url: 'https://example.test/api/tipa/example', expires_at: '11:10' } };
    };
    window.eval(readFileSync(new URL('../../public/assets/js/mybsphp.js', import.meta.url), 'utf8'));
    assert.equal(requests.length, 0);
    document.querySelector('[data-config-tab="tipa"]').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(document.querySelector('[data-config-submit-bar]').style.display, 'none');
    assert.equal(document.querySelector('[data-rows] b'), null);
    document.querySelector('[data-rows] button').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(requests, [[config.url + '?page=1', 'GET', config.csrf], [config.url + '/abc/links', 'POST', config.csrf]]);
    assert.equal(document.querySelector('[data-result] input').value, 'https://example.test/api/tipa/example');
    assert.match(document.querySelector('[data-result]').textContent, /11:10/);
});


test('TIPA hints describe a fixed first-download retry window, not immediate invalidation', () => {
    const admin = readFileSync(new URL('../../resources/js/admin-ui/TipaManager.vue', import.meta.url), 'utf8');
    const agent = readFileSync(new URL('../../resources/js/agent-ui/AgentTipa.vue', import.meta.url), 'utf8');
    const native = readFileSync(new URL('../../resources/views/admin/applications/tipa.blade.php', import.meta.url), 'utf8');
    for (const text of [admin, agent, native]) {
        assert.match(text, /30 秒/);
        assert.match(text, /不续期/);
        assert.doesNotMatch(text, /只能下载一次|仅可下载一次|首次下载即失效|中断后需重新生成/);
    }
    assert.match(admin, /首次下载前有效至/);
    assert.match(agent, /首次下载前有效至/);
});
