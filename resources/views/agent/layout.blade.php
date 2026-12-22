<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', '代理控制台') - {{ $appName }}</title>
    <link rel="stylesheet" href="/assets/css/mybsphp.css?v={{ @filemtime(public_path('assets/css/mybsphp.css')) }}">
    <link rel="stylesheet" href="/assets/css/agent.css?v=20260906-status">
    <script src="/assets/js/custom-select.js?v=20260910-element-software" defer></script>
    <script src="/assets/js/mybsphp.js?v={{ @filemtime(public_path('assets/js/mybsphp.js')) }}" defer></script>
    @vite('resources/js/agent-ui.js')
</head>
<body class="agent-portal-page">
@php($agentSupport = request()->attributes->get(\App\Auth\AgentSupportSession::ATTRIBUTE) ? '管理员查看模式：不能扣点或修改数据，点击退出返回代理管理。' : null)
<div data-element-agent data-app-name="{{ $appName }}" data-page-url="{{ request()->fullUrl() }}" data-balance="{{ $agent->agent_balance_cents }}" data-form-errors="{{ json_encode($errors->getMessages()) }}" data-success="{{ $agentSupport ?? (session('success') ?: session('status')) }}">
@include('partials.toasts')
<div class="agent-shell" data-agent-shell>
    <aside class="agent-sidebar">
        <a class="agent-sidebar-brand" href="{{ route('agent.dashboard') }}">BSPH-代理</a>
        <nav class="agent-nav" aria-label="代理平台导航">
            <a class="{{ request()->routeIs('agent.dashboard') ? 'is-active' : '' }}" href="{{ route('agent.dashboard') }}"><i>⌂</i><span>中控台</span></a>
            <a class="{{ request()->routeIs('agent.cards.index') ? 'is-active' : '' }}" href="{{ route('agent.cards.index') }}"><i>▤</i><span>卡管理</span></a>
            <a class="{{ request()->routeIs('agent.tools.query') ? 'is-active' : '' }}" href="{{ route('agent.tools.query') }}"><i>⌕</i><span>卡密查询</span></a>
            <a class="{{ request()->routeIs('agent.cards.purchase') ? 'is-active' : '' }}" href="{{ route('agent.cards.purchase') }}"><i>⌑</i><span>余额制卡</span></a>
            <a class="{{ request()->routeIs('agent.tipa.*') ? 'is-active' : '' }}" href="{{ route('agent.tipa.index') }}"><i>↓</i><span>TIPA 下载</span></a>
            <a class="{{ request()->routeIs('agent.finance') ? 'is-active' : '' }}" href="{{ route('agent.finance') }}"><i>➤</i><span>财务管理</span></a>
        </nav>
    </aside>

    <header class="agent-topbar">
        <div class="agent-topbar-actions">
            <button type="button" data-agent-sidebar-toggle aria-label="切换侧栏">☷</button>
            <button type="button" onclick="window.location.reload()" aria-label="刷新">↻</button>
        </div>
        <div class="agent-account-menu">
            <span>{{ $agent->username }}({{ $agent->agent_level }}星)</span>
            <form method="post" action="{{ route('agent.logout') }}">@csrf<button type="submit">退出</button></form>
        </div>
    </header>

    <main class="agent-main">
        @if($agentSupport)<p role="status">{{ $agentSupport }}</p>@endif
        @yield('content')
    </main>
</div>
</div>
<script>
(()=>{const shell=document.querySelector('[data-agent-shell]'),button=document.querySelector('[data-agent-sidebar-toggle]');button?.addEventListener('click',()=>shell?.classList.toggle('is-sidebar-collapsed'));})();
</script>
@stack('scripts')
</body>
</html>
