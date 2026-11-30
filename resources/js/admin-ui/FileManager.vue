<script setup>
import { ref } from 'vue';
import { ElAlert, ElButton, ElInput, ElMessage, ElMessageBox, ElPagination, ElSwitch, ElTable, ElTableColumn, ElTag, ElUpload } from 'element-plus';
import { copyText } from './forms';

const props = defineProps({ page: Object, preview: Boolean });
const state = ref({ ...props.page });
const fileKey = ref('update');
const version = ref('');
const enabled = ref(true);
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
        if (!/^[A-Za-z0-9_-]{1,64}$/.test(fileKey.value)) throw new Error('文件标识限 1–64 位字母、数字、下划线或短横线');
        const file = selected.value[0]?.raw;
        if (!file) throw new Error('请先选择要上传的文件');
        if (file.size > 100 * 1024 * 1024) throw new Error('文件不能超过 100 MB');
        const body = new FormData();
        body.append('file_key', fileKey.value); body.append('version', version.value);
        body.append('enabled', enabled.value ? '1' : '0'); body.append('file', file);
        const data = await send(props.page.action, { method: 'POST', body });
        if (data) { state.value = data; selected.value = []; upload.value?.clearFiles(); ElMessage.success(data.message); }
    });
}
function replace(row) { fileKey.value = row.file_key; version.value = row.version || ''; enabled.value = row.enabled; upload.value?.clearFiles(); selected.value = []; ElMessage.info('请选择新文件，再点击上传 / 替换文件'); }
async function toggle(row) {
    await perform(async () => {
        const data = await send(row.action, { method: 'PATCH', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ enabled: !row.enabled }) });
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
        <el-alert title="私有文件，验证后下载" description="按软件独立管理更新包和配置文件。相同文件标识上传即替换；客户端须已登录，并携带 BSphpSeSsL 和设备标识获取 5 分钟有效的地址。停用或删除后不能继续下载。" type="info" :closable="false" show-icon />
        <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon style="margin-top:16px" />
        <div class="ep-file-upload-grid">
            <label>文件标识<el-input v-model="fileKey" maxlength="64" placeholder="例如 update" :disabled="busy" /></label>
            <label>版本号<el-input v-model="version" maxlength="64" placeholder="例如 1.0.0（可选）" :disabled="busy" /></label>
            <label>客户端可下载<el-switch v-model="enabled" active-text="启用" inactive-text="停用" :disabled="busy" /></label>
        </div>
        <el-upload ref="upload" v-model:file-list="selected" :auto-upload="false" :limit="1" :disabled="busy" :on-exceed="() => ElMessage.warning('请先移除已选文件，再选择新文件')">
            <el-button :disabled="busy">选择文件</el-button>
            <template #tip><p class="ep-field-help">单文件不超过 100 MB；上传限制还受服务器 PHP / Nginx 配置影响。</p></template>
        </el-upload>
        <el-button type="primary" :loading="busy" :disabled="!selected.length" @click="save">上传 / 替换文件</el-button>
        <div class="ep-file-api"><strong>客户端请求地址</strong><el-input :model-value="page.api_url" readonly><template #append><el-button @click="copyText(page.api_url)">复制</el-button></template></el-input><p class="ep-field-help">POST JSON：BSphpSeSsL、device_id。将 FILE_KEY 替换为文件标识；AppEn 加密接口使用 api=file.get、file_key、BSphpSeSsL 和 key。</p></div>
        <el-table :data="state.rows" empty-text="暂无文件，请先上传更新包或配置文件" border stripe>
            <el-table-column prop="file_key" label="文件标识" min-width="120" />
            <el-table-column prop="version" label="版本号" width="110" />
            <el-table-column prop="original_name" label="文件名" min-width="190" show-overflow-tooltip />
            <el-table-column label="大小" width="110"><template #default="{ row }">{{ size(row.size) }}</template></el-table-column>
            <el-table-column prop="updated_at" label="更新时间（北京时间）" width="180" />
            <el-table-column label="状态" width="90"><template #default="{ row }"><el-tag :type="row.enabled ? 'success' : 'info'">{{ row.enabled ? '启用' : '停用' }}</el-tag></template></el-table-column>
            <el-table-column label="操作" min-width="280" fixed="right"><template #default="{ row }">
                <el-button link type="primary" tag="a" :href="row.download_url">下载</el-button>
                <el-button link type="primary" :disabled="busy" @click="replace(row)">替换</el-button>
                <el-button link :disabled="busy" @click="copyText(row.sha256)">校验值</el-button>
                <el-button link type="warning" :disabled="busy" @click="toggle(row)">{{ row.enabled ? '停用' : '启用' }}</el-button>
                <el-button link type="danger" :disabled="busy" @click="remove(row)">删除</el-button>
            </template></el-table-column>
        </el-table>
        <el-pagination :current-page="state.page" :page-size="state.per_page" :total="state.total" :disabled="busy" layout="total, prev, pager, next" @current-change="loadPage" />
    </section>
</template>

<style scoped>
.ep-file-manager { display:grid; gap:20px; padding:8px 0 24px; }
.ep-file-upload-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:20px; }
.ep-file-upload-grid label { display:grid; gap:8px; font-size:14px; color:var(--el-text-color-regular); }
.ep-file-api { display:grid; gap:10px; }
</style>
