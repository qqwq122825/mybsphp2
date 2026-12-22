@extends('agent.layout')
@section('title', 'TIPA 下载')
@section('content')
    <h1>TIPA 下载</h1>
    <script type="application/json" data-agent-tipa>@json($tipa)</script>
    <p>请选择软件和文件版本，生成一次性下载链接。此功能需要启用 JavaScript。</p>
@endsection
