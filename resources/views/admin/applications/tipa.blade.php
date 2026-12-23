@php
    $tipaConfig = [
        'url' => route('admin.tipa.index', ['adminPath' => $adminPath, 'application' => $application]),
        'csrf' => csrf_token(),
    ];
@endphp
<script type="application/json" data-tipa-config>@json($tipaConfig)</script>
<section class="dashboard-panel form-panel form-panel-wide" data-tipa-native>
    <header><h2>TIPA 管理</h2><em>仅当前软件</em></header>
    <p>链接未使用时生成 1 小时后失效；首次下载后 30 秒内可重复下载，重复点击不续期。拿到链接的人无需登录，请仅发给收件人。</p>
    <label>选择 .tipa 文件（最大 100 MB）<input type="file" accept=".tipa"></label>
    <button type="button" class="button button-primary" data-upload>上传 TIPA</button>
    <p role="status"></p>
    <label hidden data-result><span></span><input readonly aria-label="一次性下载链接"></label>
    <div data-rows></div>
    <button type="button" class="button" data-prev>上一页</button>
    <button type="button" class="button" data-next>下一页</button>
</section>
