<div class="admin-form-grid software-config-panel" id="software-panel-files" role="tabpanel" data-config-panel="files" hidden>
    <script type="application/json" data-application-files-config>{!! json_encode($applicationFiles, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    <section class="dashboard-panel form-panel form-panel-wide">
        <header><div><span>SOFTWARE FILES</span><h2>文件管理</h2></div><em>当前软件独立存储</em></header>
        <div class="panel-body stack-form">
            <p>每个软件使用一个固定接口，客户端不需要传文件名或文件标识。第一个文件默认启用；后续上传先保留，点击启用才切换，每个软件同时只启用一个文件。</p>
            <form method="post" action="{{ $applicationFiles['action'] }}" enctype="multipart/form-data">
                @csrf
                <label class="field"><span>上传文件</span><input type="file" name="file" required><small>支持无后缀文件，单个文件最大 100 MB；文件内容不转码，不会自动安装或执行。</small></label>
                <button type="submit" class="button button-primary">上传文件</button>
            </form>
            <p>客户端下载链接有效期 5 秒，绑定申请时 IP，同一 IP 的首次有效 GET 即作废，重复下载返回 410。中断后请重新申请，不支持断点续传。</p>
            <p>强制更新默认关闭：已有旧缓存可继续使用且不返回下载地址；开启后版本不一致才要求更新。没有可用缓存仍需下载。</p>
            <div style="overflow-x:auto"><table class="peer-presence-table">
                <thead><tr><th>文件名</th><th>版本 / Build</th><th>大小</th><th>更新时间（北京时间）</th><th>状态</th><th>强制更新</th><th>操作</th></tr></thead>
                <tbody>
                @forelse($applicationFiles['rows'] as $row)
                    <tr>
                        <td title="SHA-256: {{ $row['sha256'] }}">{{ $row['original_name'] }}</td>
                        <td>{{ $row['release'] ? $row['release']['version'].' / '.$row['release']['build'] : '未带版本' }}</td>
                        <td>{{ number_format($row['size'] / 1024, 1) }} KB</td><td>{{ $row['updated_at'] }}</td><td>{{ $row['enabled'] ? '当前启用' : '未启用' }}</td>
                        <td><form method="post" action="{{ $row['action'] }}">@csrf @method('PATCH')<input type="hidden" name="force_update" value="{{ $row['force_update'] ? '0' : '1' }}"><button type="submit" class="button">{{ $row['force_update'] ? '关闭强制更新' : '开启强制更新' }}</button></form></td>
                        <td>
                            <a class="button" href="{{ $row['download_url'] }}">下载</a>
                            <form method="post" action="{{ $row['action'] }}" style="display:inline">@csrf @method('PATCH')<input type="hidden" name="enabled" value="{{ $row['enabled'] ? '0' : '1' }}"><button class="button" type="submit">{{ $row['enabled'] ? '停用' : '启用此文件' }}</button></form>
                            <form method="post" action="{{ $row['action'] }}" style="display:inline" onsubmit="return confirm('确认删除此文件？原下载地址将立即失效。')">@csrf @method('DELETE')<button class="button" type="submit">删除</button></form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7">暂无文件，请上传无后缀的主程序文件。</td></tr>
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
