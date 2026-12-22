import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc';
import { readSoftwareForm, formSubmission } from '../../resources/js/admin-ui/read-software.js';

test('file manager keeps uploads and CSRF outside the software settings form', () => {
    const files = { action: '/admin/applications/app/files', csrf: 'csrf', api_url: '/AppEn.php?appid=1002&md5=fixture', api_name: 'file.get', rows: [], page: 1, total: 0, per_page: 20 };
    const dom = new JSDOM(`<main data-element-config><div data-config-form data-default-config-tab="files"><button data-config-tab="files"><strong>文件管理</strong></button><form action="/admin/applications/app" method="post"><input name="_token" type="hidden" value="csrf"><input name="_method" type="hidden" value="PUT"></form><section data-config-panel="files"><script type="application/json" data-application-files-config>${JSON.stringify(files)}</script><form method="post" enctype="multipart/form-data" action="${files.action}"><input type="file" name="file"><input name="file_key" value="update"></form></section></div></main>`, { url: 'https://license.example' });
    const page = readSoftwareForm(dom.window.document.querySelector('main'));
    assert.deepEqual(page.files, files);
    assert.equal(page.activeTab, 'files');
    assert.deepEqual(page.tabs, [{ name: 'files', label: '文件管理' }]);
    assert.deepEqual(Object.fromEntries(formSubmission(page, {})), { _token: 'csrf', _method: 'PUT' });
    dom.window.close();
});

test('Element Plus file manager compiles and does not shadow the page prop', () => {
    const source = readFileSync(new URL('../../resources/js/admin-ui/FileManager.vue', import.meta.url), 'utf8');
    const { descriptor, errors } = parse(source); assert.deepEqual(errors, []);
    const script = compileScript(descriptor, { id: 'files-test' });
    assert.equal(script.bindings.page, 'props');
    const template = compileTemplate({ id: 'files-test', source: descriptor.template.content, compilerOptions: { bindingMetadata: script.bindings } });
    assert.deepEqual(template.errors, []);
    assert.match(source, /new FormData/); assert.match(source, /X-CSRF-TOKEN/);
    assert.match(source, /ElMessageBox\.confirm/); assert.match(source, /prop="original_name"/);
    assert.match(source, /1024 \* 1024/); assert.doesNotMatch(source, /v-html/);
});

test('file tab hides the unrelated save button in both form implementations', () => {
    const form = readFileSync(new URL('../../resources/js/admin-ui/SoftwareForm.vue', import.meta.url), 'utf8');
    const native = readFileSync(new URL('../../public/assets/js/mybsphp.js', import.meta.url), 'utf8');
    assert.match(form, /!\['proxy', 'files', 'tipa'\]\.includes\(activeTab\)/);
    assert.match(native, /\['proxy', 'files', 'tipa'\]\.includes\(name\)/);
});

test('default-file upload has no manual identifiers and retains only file input', () => {
    const source = readFileSync(new URL('../../resources/js/admin-ui/FileManager.vue', import.meta.url), 'utf8');
    assert.doesNotMatch(source, /v-model="fileKey"|v-model="version"|v-model="enabled"|@click="replace/);
    assert.match(source, /body\.append\('file', file\)/);
    assert.doesNotMatch(source, /body\.append\('file_key'|body\.append\('version'|body\.append\('enabled'/);
    assert.match(source, /启用此文件/);
    const blade = readFileSync(new URL('../../resources/views/admin/applications/files.blade.php', import.meta.url), 'utf8');
    assert.doesNotMatch(blade, /name="file_key"|name="version"/);
});


test('file management hides duplicate AppEn address but retains download rules and hash copy', () => {
    const vue = readFileSync(new URL('../../resources/js/admin-ui/FileManager.vue', import.meta.url), 'utf8');
    const blade = readFileSync(new URL('../../resources/views/admin/applications/files.blade.php', import.meta.url), 'utf8');
    for (const source of [vue, blade]) {
        assert.doesNotMatch(source, /内置 App API|客户端请求地址|ep-file-api|api=file\.get|BSphpSeSsL=SESSION|key=DEVICE/);
        assert.doesNotMatch(source, /page\.api_url|applicationFiles\['api_url'\]/);
        assert.match(source, /5 秒/);
        assert.match(source, /同一 IP/);
        assert.match(source, /410/);
    }
    assert.match(vue, /copyText\(row\.sha256\)/);
    assert.doesNotMatch(vue, /ElInput/);
    const settings = readFileSync(new URL('../../resources/views/admin/applications/form.blade.php', import.meta.url), 'utf8');
    assert.match(settings, /服务器地址/);
    assert.match(settings, /data-copy="\{\{ \$serverAddress \}\}"/);
});


test('file manager force-update policy uses an independent audited PATCH and does not expose API address', () => {
    const vue = readFileSync(new URL('../../resources/js/admin-ui/FileManager.vue', import.meta.url), 'utf8');
    const blade = readFileSync(new URL('../../resources/views/admin/applications/files.blade.php', import.meta.url), 'utf8');
    assert.match(vue, /force_update: enabled/);
    assert.match(vue, /model-value="row\.force_update"/);
    assert.match(vue, /setForceUpdate\(row, value\)/);
    assert.match(blade, /name="force_update"/);
    for (const source of [vue, blade]) {
        assert.match(source, /强制更新默认关闭/);
        assert.doesNotMatch(source, /内置 App API|page\.api_url/);
    }
});
