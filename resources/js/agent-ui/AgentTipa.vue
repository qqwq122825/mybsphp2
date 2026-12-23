<script setup>
import { ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElDialog, ElEmpty, ElInput, ElOption, ElPagination, ElSelect } from 'element-plus';
import { DocumentCopy, Link } from '@element-plus/icons-vue';
import { copyText } from '../admin-ui/forms';

const props = defineProps({ data: Object, csrf: String, preview: Boolean });
const pending = ref('');
const result = ref(null);
const error = ref('');

function navigate(url, page = 1) {
    if (props.preview || !url || pending.value) return;
    const target = new URL(url, window.location.href);
    if (page > 1) target.searchParams.set('page', page);
    window.location.assign(target.href);
}

async function issue(file) {
    if (props.data.readOnly || props.preview || pending.value || !file.issue) return;
    pending.value = file.id;
    error.value = '';
    result.value = null;
    try {
        const response = await fetch(file.issue, {
            method: 'POST', cache: 'no-store', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': props.csrf },
        });
        if (response.redirected || [401, 419].includes(response.status)) throw new Error('登录已过期，请重新登录。');
        if (response.status === 429) throw new Error('生成过于频繁，请稍后再试。');
        if (response.status === 404 || response.status === 403) throw new Error('此版本不可用，请刷新后重新选择。');
        if (!response.ok) throw new Error('生成失败，请稍后再试。');
        const data = await response.json();
        if (!data.url || !data.expires_at) throw new Error('未收到链接，请刷新后重试。');
        result.value = { name: file.name, url: data.url, expires: data.expires_at };
    } catch (e) {
        error.value = e.message || '生成失败，请稍后再试。';
    } finally { pending.value = ''; }
}
</script>

<template>
    <el-card shadow="never" class="agent-tipa">
        <template #header><strong>TIPA 下载</strong></template>
        <el-empty v-if="!data.apps.length" description="暂无可分发的 TIPA 文件" />
        <template v-else>
            <el-alert title="每位用户请单独生成一条链接" type="info" :closable="false" show-icon
                      description="链接未使用时生成 1 小时后失效；首次下载后 30 秒内可重复下载，重复点击不续期。请仅复制发给收件人。" />
            <div class="software">
                <span>选择软件</span>
                <el-select :model-value="data.selected" filterable aria-label="选择软件" :disabled="!!pending || preview"
                           @change="url => navigate(url)">
                    <el-option v-for="app in data.apps" :key="app.url" :value="app.url" :label="app.label" />
                </el-select>
            </div>
            <el-alert v-if="error" :title="error" type="error" :closable="false" />
            <div v-for="file in data.rows" :key="file.id" class="version">
                <div><strong>{{ file.name }}</strong>
                    <p v-if="file.release">版本 {{ file.release.version || '—' }} · Build {{ file.release.build || '—' }}</p>
                    <p v-else>版本未识别</p>
                    <p>{{ (file.size / 1048576).toFixed(2) }} MB · {{ file.time }} 上传（北京时间）</p>
                </div>
                <el-button v-if="file.issue && !data.readOnly" type="primary" :icon="Link"
                           :loading="pending === file.id" :disabled="!!pending || preview" @click="issue(file)">获取下载链接</el-button>
            </div>
            <el-pagination v-if="data.total > data.perPage" layout="prev, pager, next" :pager-count="5"
                           :current-page="data.page" :page-size="data.perPage" :total="data.total"
                           @current-change="n => navigate(data.selected, n)" />
        </template>
        <el-dialog :model-value="!!result" title="一次性下载链接" width="min(92vw, 500px)" append-to-body @close="result = null">
            <template v-if="result">
                <strong style="overflow-wrap:anywhere">{{ result.name }}</strong>
                <p>首次下载前有效至 {{ result.expires }}（北京时间）；开始下载后仅 30 秒可重试。</p>
                <el-input :model-value="result.url" readonly aria-label="一次性下载链接" @focus="$event.target.select()" />
                <el-button type="primary" style="width:100%;margin-top:16px" :icon="DocumentCopy" @click="copyText(result.url)">复制链接</el-button>
            </template>
        </el-dialog>
    </el-card>
</template>

<style scoped>
.agent-tipa { width: 100%; max-width: 960px; margin: 0 auto; }
.software, .version { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 18px 0; }
.software .el-select { flex: 1; min-width: 160px; max-width: 420px; }
.version { justify-content: space-between; border-top: 1px solid var(--el-border-color-lighter); }
.version > div { min-width: 0; overflow-wrap: anywhere; }
.version p { margin: 6px 0 0; font-size: 13px; color: var(--el-text-color-secondary); }
@media (max-width: 600px) { .version .el-button { width: 100%; } }
</style>
