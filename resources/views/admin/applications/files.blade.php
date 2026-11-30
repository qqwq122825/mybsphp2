<div class="admin-form-grid software-config-panel" id="software-panel-files" role="tabpanel" data-config-panel="files" hidden>
    <script type="application/json" data-application-files-config>{!! json_encode($applicationFiles, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    <section class="dashboard-panel form-panel form-panel-wide">
        <header><div><span>SOFTWARE FILES</span><h2>文件管理</h2></div><em>当前软件独立存储</em></header>
        <div class="panel-body stack-form">
            <p>上传更新包或配置文件；相同文件标识会替换旧文件。文件存放在私有目录，客户端登录成功后凭 BSphpSeSsL 和设备标识获取 5 分钟有效的下载地址。</p>
            <form method="post" action="{{ $applicationFiles['action'] }}" enctype="multipart/form-data">
                @csrf
                <label class="field"><span>文件标识</span><input name="file_key" value="{{ old('file_key', 'update') }}" pattern="[A-Za-z0-9_-]+" maxlength="64" required><small>例如 update；用于客户端请求，支持字母、数字、下划线和短横线。</small></label>
                <label class="field"><span>版本号</span><input name="version" value="{{ old('version') }}" maxlength="64" placeholder="例如 1.0.0"></label>
                <label class="field"><span>文件</span><input type="file" name="file" required><small>单个文件最大 100 MB，服务器同时需要允许相应的上传大小。</small></label>
                <label class="field"><span>客户端可下载</span><select name="enabled"><option value="1">启用</option><option value="0" @selected(old('enabled') === '0')>停用</option></select></label>
                <button type="submit" class="button button-primary">上传 / 替换文件</button>
            </form>
            <p>客户端接口：<code>{{ $applicationFiles['api_url'] }}</code>（POST，传 BSphpSeSsL、device_id；FILE_KEY 替换为文件标识）</p>
            <div style="overflow-x:auto"><table class="peer-presence-table">
                <thead><tr><th>文件标识 / 版本</th><th>文件名</th><th>大小</th><th>更新时间（北京时间）</th><th>状态</th><th>操作</th></tr></thead>
                <tbody>
                @forelse($applicationFiles['rows'] as $row)
                    <tr>
                        <td>{{ $row['file_key'] }} / {{ $row['version'] ?: '未设置' }}</td><td title="SHA-256: {{ $row['sha256'] }}">{{ $row['original_name'] }}</td>
                        <td>{{ number_format($row['size'] / 1024, 1) }} KB</td><td>{{ $row['updated_at'] }}</td><td>{{ $row['enabled'] ? '启用' : '停用' }}</td>
                        <td>
                            <a class="button" href="{{ $row['download_url'] }}">下载</a>
                            <form method="post" action="{{ $row['action'] }}" style="display:inline">@csrf @method('PATCH')<input type="hidden" name="enabled" value="{{ $row['enabled'] ? '0' : '1' }}"><button class="button" type="submit">{{ $row['enabled'] ? '停用' : '启用' }}</button></form>
                            <form method="post" action="{{ $row['action'] }}" style="display:inline" onsubmit="return confirm('确认删除此文件？原下载地址将立即失效。')">@csrf @method('DELETE')<button class="button" type="submit">删除</button></form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">暂无文件，请先上传更新包或配置文件。</td></tr>
                @endforelse
                </tbody>
            </table></div>
            <p>共 {{ $applicationFiles['total'] }} 个文件。
                @if($applicationFiles['page'] > 1)<a href="?config_tab=files&amp;file_page={{ $applicationFiles['page'] - 1 }}">上一页</a>@endif
                @if($applicationFiles['page'] * $applicationFiles['per_page'] < $applicationFiles['total'])<a href="?config_tab=files&amp;file_page={{ $applicationFiles['page'] + 1 }}">下一页</a>@endif
            </p>
        </div>
    </section>
</div>
