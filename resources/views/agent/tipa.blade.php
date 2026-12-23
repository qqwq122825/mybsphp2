@extends('agent.layout')
@section('title', 'TIPA 下载')
@section('content')
    <h1>TIPA 下载</h1>
    <script type="application/json" data-agent-tipa>@json($tipa)</script>
    <p>请选择软件和文件版本生成下载链接。未使用时 1 小时有效，首次下载后 30 秒内可重复下载，重复点击不续期。此功能需要启用 JavaScript。</p>
@endsection
