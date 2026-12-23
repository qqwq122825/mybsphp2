<script setup>
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElInput, ElMessage, ElMessageBox, ElPagination, ElTable, ElTableColumn, ElUpload } from 'element-plus';
import { DocumentCopy, Upload } from '@element-plus/icons-vue';
import { copyText } from './forms';

const props = defineProps({ page: Object, preview: Boolean });
const listing = ref({ rows: [], page: 1, total: 0, per_page: 20 });
const selected = ref([]);
const busy = ref(false);
const error = ref('');
const link = ref(null);

async function request(path = '', method = 'GET', body) {
    const response = await fetch(props.page.url + path, {
        method, body, credentials: 'same-origin', cache: 'no-store',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': props.page.csrf },
    });
    if (response.status === 413) throw new Error('文件超过服务器上传限制。');
    const data = await response.json().catch(() => null);
    if (!data) throw new Error('未能读取服务器响应，请刷新后重试。');
    if (!response.ok) throw new Error(Object.values(data.errors || {}).flat().join('；') || data.message || '操作失败，请重试。');
    return data;
}

async function perform(action) {
    if (busy.value || props.preview) return;
    busy.value = true;
    error.value = '';
    try { await action(); }
    catch (e) { error.value = e.message || '操作失败，请重试。'; }
    finally { busy.value = false; }
}

async function load(page = 1) {
    listing.value = await request('?page=' + page);
}
onMounted(() => perform(() => load()));

function upload() {
    return perform(async () => {
        const file = selected.value[0]?.raw;
        if (!file || !/\.tipa$/i.test(file.name)) throw new Error('请选择 .tipa 文件。');
        if (file.size > 100 * 1024 * 1024) throw new Error('文件不能超过 100 MB。');
        const body = new FormData();
        body.append('file', file);
        await request('', 'POST', body);
        selected.value = [];
        ElMessage.success('TIPA 上传成功');
        await load();
    });
}

function issue(row) {
    return perform(async () => {
        const data = await request('/' + row.public_id + '/links', 'POST');
        link.value = { ...data, id: row.public_id, name: row.original_name };
    });
}

async function remove(row) {
    try {
        await ElMessageBox.confirm('删除「' + row.original_name + '」后，该文件的所有链接将立即失效。', '删除 TIPA', {
            confirmButtonText: '删除', cancelButtonText: '取消', type: 'warning',
        });
    } catch { return; }
    await perform(async () => {
        await request('/' + row.public_id, 'DELETE');
        if (link.value?.id === row.public_id) link.value = null;
        const { page, rows } = listing.value;
        await load(rows.length === 1 && page > 1 ? page - 1 : page);
    });
}
</script>

<template>
    <section class="tipa-manager" aria-label="TIPA 管理" :aria-busy="busy">
        <el-alert title="首次下载后 30 秒内可重试，重复下载不续期" type="info" :closable="false" show-icon
                  description="链接未使用时生成 1 小时后失效；首次有效下载请求开启固定 30 秒窗口，窗口内可重复下载，超时需重新生成。拿到链接的人无需登录，请仅发给收件人。" />
        <div class="tipa-actions">
            <el-upload v-model:file-list="selected" accept=".tipa" :auto-upload="false" :limit="1"
                       :disabled="busy || preview" :on-exceed="() => ElMessage.warning('请先移除已选文件')">
                <el-button :disabled="busy || preview">选择文件</el-button>
            </el-upload>
            <el-button type="primary" :icon="Upload" :disabled="!selected.length || busy || preview" @click="upload">上传 TIPA</el-button>
            <span class="ep-field-help">仅支持 .tipa 文件，单个不超过 100 MB</span>
        </div>
        <el-alert v-if="error" :title="error" type="error" :closable="false" />
        <div v-if="link" class="tipa-link" role="status">
            <strong>{{ link.name }}</strong>
            <span>首次下载前有效至 {{ link.expires_at }}（北京时间）；开始下载后仅 30 秒可重试。</span>
            <el-input :model-value="link.url" readonly aria-label="一次性下载链接" @focus="$event.target.select()">
                <template #append><el-button :icon="DocumentCopy" @click="copyText(link.url)">复制链接</el-button></template>
            </el-input>
        </div>
        <el-table :data="listing.rows" row-key="public_id" border :empty-text="busy ? '正在加载…' : '暂无 TIPA 文件'">
            <el-table-column prop="original_name" label="文件名" min-width="200" show-overflow-tooltip />
            <el-table-column label="版本 / Build" min-width="150">
                <template #default="{ row }">
                    <span v-if="row.release">{{ row.release.version || '—' }} / {{ row.release.build || '—' }}</span>
                    <span v-else class="ep-field-help">未识别</span>
                </template>
            </el-table-column>
            <el-table-column label="大小" width="115"><template #default="{ row }">{{ (row.size / 1048576).toFixed(2) }} MB</template></el-table-column>
            <el-table-column prop="created_at" label="上传时间（北京时间）" width="194" />
            <el-table-column label="操作" width="210" fixed="right">
                <template #default="{ row }">
                    <el-button link type="primary" :disabled="busy || preview" @click="issue(row)">生成一次性链接</el-button>
                    <el-button link type="danger" :disabled="busy || preview" @click="remove(row)">删除</el-button>
                </template>
            </el-table-column>
        </el-table>
        <el-pagination v-if="listing.total > listing.per_page" layout="prev, pager, next" :disabled="busy"
                       :total="listing.total" :page-size="listing.per_page" :current-page="listing.page"
                       @current-change="page => perform(() => load(page))" />
    </section>
</template>

<style scoped>
.tipa-manager { display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; }
.tipa-actions { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 12px; }
.tipa-actions > div { max-width: 100%; }
.tipa-actions .ep-field-help { line-height: 32px; }
.tipa-link { display: grid; gap: 8px; padding: 16px; background: var(--el-color-primary-light-9); border-radius: 6px; overflow-wrap: anywhere; }
.tipa-link span { color: var(--el-text-color-regular); font-size: 13px; }
</style>
