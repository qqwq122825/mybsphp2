<script setup>
import { ref } from 'vue';
import { ElAlert, ElButton, ElMessage, ElMessageBox, ElPagination, ElSwitch, ElTable, ElTableColumn, ElTag, ElUpload } from 'element-plus';
import { copyText } from './forms';

const props = defineProps({ page: Object, preview: Boolean });
const state = ref({ ...props.page });
const selected = ref([]);
const busy = ref(false);
const error = ref('');
const upload = ref();
async function send(url, options = {}) {
    if (props.preview) { ElMessage.info('预览模式不修改文件'); return null; }
    const response = await fetch(url, { cache: 'no-store', credentials: 'same-origin', ...options, headers: {
        Accept: 'application/json', 'X-CSRF-TOKEN': props.page.csrf, ...options.headers,
    } });
    const data = await response.json();
    if (!response.ok) throw new Error(Object.values(data.errors || {}).flat().join('；') || data.message || '操作失败，请稍后重试');
    return data;
}
async function perform(action) {
    if (busy.value) return;
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message || '操作失败'; }
    finally { busy.value = false; }
}
async function save() {
    await perform(async () => {
        const file = selected.value[0]?.raw;
        if (!file) throw new Error('请先选择要上传的文件');
        if (file.size > 100 * 1024 * 1024) throw new Error('文件不能超过 100 MB');
        const body = new FormData();
        body.append('file', file);
        const data = await send(props.page.action, { method: 'POST', body });
        if (data) { state.value = data; selected.value = []; upload.value?.clearFiles(); ElMessage.success(data.message); }
    });
}
async function toggle(row) {
    await perform(async () => {
        const data = await send(row.action, { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ enabled: !row.enabled }) });
        if (data) { state.value = data; ElMessage.success(data.message); }
    });
}
async function setForceUpdate(row, enabled) {
    await perform(async () => {
        const data = await send(row.action, { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ force_update: enabled }) });
        if (data) { state.value = data; ElMessage.success(data.message); }
    });
}
async function remove(row) {
    try { await ElMessageBox.confirm(`确认删除“${row.original_name}”？原下载地址将立即失效。`, '删除文件', { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' }); }
    catch { return; }
    await perform(async () => {
        const data = await send(row.action, { method: 'DELETE' });
        if (data) { state.value = data; ElMessage.success(data.message); }
    });
}
async function loadPage(number) { await perform(async () => { const data = await send(`${props.page.list_url}?file_page=${number}`); if (data) state.value = data; }); }
const size = bytes => bytes >= 1048576 ? `${(bytes / 1048576).toFixed(2)} MB` : `${(bytes / 1024).toFixed(1)} KB`;
</script>

<template>
    <section class="ep-file-manager" @keydown.enter.prevent>
        <el-alert title="私有文件，验证后下载" description="每个软件一个固定接口，返回当前启用的文件。首个文件自动启用；后续上传先保留，点击启用才切换，每个软件同时只启用一个文件。客户端仍须先登录。" type="info" :closable="false" show-icon />
        <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon style="margin-top:16px" />
        <el-upload ref="upload" v-model:file-list="selected" :auto-upload="false" :limit="1" :disabled="busy" :on-exceed="() => ElMessage.warning('请先移除已选文件，再选择新文件')">
            <el-button :disabled="busy">选择文件</el-button>
            <template #tip><p class="ep-field-help">支持无后缀文件，单文件不超过 100 MB；上传限制还受服务器 PHP / Nginx 配置影响。</p></template>
        </el-upload>
        <el-button type="primary" :loading="busy" :disabled="!selected.length" @click="save">上传文件</el-button>
        <p class="ep-field-help">客户端下载链接有效期 5 秒，绑定申请时 IP，同一 IP 的首次有效 GET 即作废，重复下载返回 410。中断后请重新申请，不支持断点续传。</p>
        <p class="ep-field-help">强制更新默认关闭：已有旧缓存可继续使用且不返回下载地址；开启后，版本不一致才要求更新。没有可用缓存仍需下载。</p>
        <el-table :data="state.rows" empty-text="暂无文件，请上传无后缀的主程序文件" border stripe>
            <el-table-column prop="original_name" label="文件名" min-width="190" show-overflow-tooltip />
            <el-table-column label="版本 / Build" min-width="145"><template #default="{ row }">{{ row.release ? `${row.release.version} / ${row.release.build}` : '未带版本' }}</template></el-table-column>
            <el-table-column label="大小" width="110"><template #default="{ row }">{{ size(row.size) }}</template></el-table-column>
            <el-table-column prop="updated_at" label="更新时间（北京时间）" width="180" />
            <el-table-column label="状态" width="90"><template #default="{ row }"><el-tag :type="row.enabled ? 'success' : 'info'">{{ row.enabled ? '当前启用' : '未启用' }}</el-tag></template></el-table-column>
            <el-table-column label="强制更新" width="125"><template #default="{ row }"><el-switch :model-value="row.force_update" :disabled="busy" :aria-label="`强制更新 ${row.original_name}`" @change="value => setForceUpdate(row, value)" /></template></el-table-column>
            <el-table-column label="操作" min-width="280" fixed="right"><template #default="{ row }">
                <el-button link type="primary" tag="a" :href="row.download_url">下载</el-button>
                <el-button link :disabled="busy" @click="copyText(row.sha256)">校验值</el-button>
                <el-button link type="warning" :disabled="busy" @click="toggle(row)">{{ row.enabled ? '停用' : '启用此文件' }}</el-button>
                <el-button link type="danger" :disabled="busy" @click="remove(row)">删除</el-button>
            </template></el-table-column>
        </el-table>
        <el-pagination :current-page="state.page" :page-size="state.per_page" :total="state.total" :disabled="busy" layout="total, prev, pager, next" @current-change="loadPage" />
    </section>
</template>

<style scoped>
.ep-file-manager { display:grid; gap:20px; padding:8px 0 24px; }
</style>
