@extends('admin.layout')

@section('title', $application->name.' · 软件用户管理')

@push('head')
    @vite('resources/js/admin-ui.js')
@endpush

@section('content')
    <div data-element-list data-list-kind="users" data-form-errors="{{ json_encode($errors->getMessages()) }}" data-user-old="{{ json_encode(collect(old())->only(['_ui_detail_target', 'expires_at', 'bound_device', 'account_concurrency_limit', 'machine_concurrency_limit', 'note'])->all()) }}">
    @php
        $listTime = now()->toImmutable();
        $statusSort = $statusSort ?? '';
        $nextStatusSort = match ($statusSort) { 'asc' => 'desc', 'desc' => null, default => 'asc' };
        $statusSortUrl = request()->fullUrlWithQuery(['status_sort' => $nextStatusSort, 'page' => null]);
        $statusSortTitle = match ($statusSort) {
            'asc' => '按状态倒序（异常优先）', 'desc' => '恢复默认排序', default => '按状态正序（正常优先）',
        };
        $statusSortIcon = match ($statusSort) { 'asc' => '↑', 'desc' => '↓', default => '↕' };
        $formatRemainingValidity = static function ($expiresAt) use ($listTime): string {
            if (!$expiresAt) return '永久';
            $remaining = $expiresAt->getTimestamp() - $listTime->getTimestamp();
            if ($remaining <= 0) return '已到期';
            $days = intdiv($remaining, 86400);
            $hours = intdiv($remaining % 86400, 3600);
            $minutes = intdiv($remaining % 3600, 60);
            $parts = [];
            if ($days > 0) $parts[] = $days.'天';
            if ($hours > 0) $parts[] = $hours.'小时';
            if ($minutes > 0) $parts[] = $minutes.'分';
            return $parts === [] ? '不足1分钟' : implode('', $parts);
        };
    @endphp
    <section class="dashboard-panel bsphp-user-panel">
        <header class="bsphp-card-list-header">
            <h2>软件用户管理 - {{ $application->name }}</h2>
            <span class="bsphp-mode-chip">{{ $userType === 'card' ? '卡串验证模式' : '账号登录模式' }}</span>
        </header>

        <x-admin.filter-bar button-label="⌕" :icon-only="true"
            :action="route('admin.applications.users.index', ['adminPath' => $adminPath, 'application' => $application])">
            <x-slot:hidden><input type="hidden" name="status_sort" value="{{ $statusSort }}"></x-slot:hidden>
            <x-slot:field><select aria-label="搜索字段"><option>{{ $userType === 'card' ? '充值卡号(激活码)' : '用户名' }}</option></select></x-slot:field>
            <x-slot:keyword><input name="keyword" value="{{ request('keyword') }}" placeholder="请输入"></x-slot:keyword>
            <x-slot:sort><select name="sort">
                <option value="latest" @selected(request('sort', 'latest') === 'latest')>排序倒序</option>
                <option value="oldest" @selected(request('sort') === 'oldest')>排序正序</option>
            </select></x-slot:sort>
        </x-admin.filter-bar>

        <form class="bsphp-card-table-wrap bsphp-user-table-wrap uses-admin-data-table" method="post"
              action="{{ route('admin.application-users.maintenance.run', ['adminPath' => $adminPath]) }}">
            @csrf
            <input type="hidden" name="selection_mode" value="ids">
            <input type="hidden" name="application_id" value="{{ $application->id }}">
            <input type="hidden" name="scope" value="all">
            <input type="hidden" name="confirmed" value="1">
            <input type="hidden" name="id_list" value="" data-user-bulk-ids>
            <x-admin.table-frame frame-class="software-user-table-component">
                <x-slot:toolbar><div><button type="button" data-user-bulk-open>批量操作</button></div><span>冻结后会阻止继续登录；表格可横向滚动查看全部字段。</span></x-slot:toolbar>
                @if($userType === 'card')
                    <table class="bsphp-card-table bsphp-user-table">
                        <thead><tr>
                            <th class="bsphp-user-select-column"><input type="checkbox" data-card-select-all aria-label="全选"></th>
                            <th class="bsphp-user-identity-column">充值卡号(激活码)</th><th data-status-sort-header data-column-label="状态" data-sort-href="{{ $statusSortUrl }}" data-sort-order="{{ $statusSort }}" data-sort-title="{{ $statusSortTitle }}" aria-sort="{{ match ($statusSort) { 'asc' => 'ascending', 'desc' => 'descending', default => 'none' } }}"><a href="{{ $statusSortUrl }}" title="{{ $statusSortTitle }}" aria-label="状态：{{ $statusSortTitle }}">状态 <span aria-hidden="true">{{ $statusSortIcon }}</span></a></th><th>账号多开</th><th>机器用量</th>
                            <th class="bsphp-user-expiry-column">到期时间</th><th class="bsphp-user-validity-column">剩余有效期</th><th class="bsphp-user-last-online-column">最后在线</th><th class="bsphp-user-binding-column">绑定特征</th><th>备注</th><th class="bsphp-user-action-column">操作</th>
                        </tr></thead>
                        <tbody>
                        @forelse($users as $card)
                            @php
                                $accountLimit = $card->account_concurrency_limit ?: $card->cardType->account_concurrency_limit;
                                $machineLimit = $card->machine_concurrency_limit ?: $card->cardType->machine_concurrency_limit;
                                $cardExpiry = $card->effectiveExpiresAt($listTime);
                                $freezeLocked = $card->user_status === 'frozen' || $card->card_is_frozen;
                                $freezeAnchor = $card->user_status === 'frozen' && $card->user_frozen_at
                                    ? $card->user_frozen_at : $listTime;
                                $freezeRemaining = $card->timerRemainingSeconds($freezeAnchor);
                                $freezeEligible = ! in_array($card->status, ['revoked', 'consumed'], true)
                                    && $card->revoked_at === null && $card->user_status !== 'revoked'
                                    && ($freezeLocked || ($card->status === 'active' && $freezeRemaining > 0));
                            @endphp
                            <tr>
                                <td class="bsphp-user-select-column"><input type="checkbox" name="user_ids[]" value="{{ $card->id }}" data-card-select></td>
                                <td class="bsphp-user-identity-column bsphp-user-truncate" title="{{ $card->code_ciphertext }}"><code>{{ $card->code_ciphertext }}</code></td>
                                <td><x-admin.software-user-status :user="$card" /></td>
                                <td>{{ $accountLimit ?: '默认' }}</td><td>{{ $machineLimit ?: '默认' }}</td>
                                <td class="bsphp-user-expiry-column">
                                    @if($card->is_timer)
                                        --
                                    @elseif($cardExpiry)
                                        <time class="bsphp-user-expiry" datetime="{{ $cardExpiry->toIso8601String() }}" title="{{ $cardExpiry->toIso8601String() }}">{{ $cardExpiry->format('Y-m-d H:i:s') }}</time>
                                    @else
                                        永久
                                    @endif
                                </td>
                                <td class="bsphp-user-validity-column"><strong>{{ $formatRemainingValidity($card->user_status === 'frozen' ? $listTime->addSeconds($freezeRemaining) : $cardExpiry) }}{{ $card->user_status === 'frozen' ? '（冻结保时）' : '' }}</strong></td>
                                <td class="bsphp-user-last-online-column" title="{{ $card->last_online_at?->format('Y-m-d H:i:s') }}">{{ $card->last_online_at?->diffForHumans() ?? '—' }}</td>
                                <td class="bsphp-binding-value bsphp-user-truncate" title="{{ $card->bound_device_ciphertext ?: '' }}">{{ $card->bound_device_ciphertext ?: '—' }}</td>
                                <td class="bsphp-user-note-column bsphp-user-truncate" title="{{ $card->user_note ?: '' }}">{{ $card->user_note ?: '—' }}</td>
                                <td class="bsphp-user-action-column"><button class="bsphp-detail-button" type="button" data-user-detail
                                    data-freeze-action="{{ route('admin.applications.card-users.freeze', ['adminPath' => $adminPath, 'application' => $application, 'card' => $card]) }}"
                                    data-freeze-locked="{{ $freezeLocked ? '1' : '0' }}" data-freeze-enabled="{{ $freezeEligible ? '1' : '0' }}"
                                    data-freeze-remaining="{{ $freezeRemaining }}" data-freeze-at="{{ $card->user_frozen_at?->format('Y-m-d H:i:s') }}"
                                    data-title="卡号 {{ $card->code_ciphertext }}"
                                    data-action="{{ route('admin.applications.card-users.update', ['adminPath' => $adminPath, 'application' => $application, 'card' => $card]) }}"
                                    data-expires="{{ $cardExpiry?->format('Y-m-d\TH:i:s') }}"
                                    data-binding="{{ $card->bound_device_ciphertext }}" data-account-limit="{{ $card->account_concurrency_limit }}"
                                    data-machine-limit="{{ $card->machine_concurrency_limit }}" data-note="{{ $card->user_note }}">详情</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="11" class="bsphp-table-empty">无数据</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                @else
                    <table class="bsphp-card-table bsphp-user-table">
                        <thead><tr>
                            <th class="bsphp-user-select-column"><input type="checkbox" data-card-select-all aria-label="全选"></th>
                            <th class="bsphp-user-identity-column">用户名</th><th data-status-sort-header data-column-label="状态" data-sort-href="{{ $statusSortUrl }}" data-sort-order="{{ $statusSort }}" data-sort-title="{{ $statusSortTitle }}" aria-sort="{{ match ($statusSort) { 'asc' => 'ascending', 'desc' => 'descending', default => 'none' } }}"><a href="{{ $statusSortUrl }}" title="{{ $statusSortTitle }}" aria-label="状态：{{ $statusSortTitle }}">状态 <span aria-hidden="true">{{ $statusSortIcon }}</span></a></th><th>账号多开</th><th>机器用量</th><th class="bsphp-user-expiry-column">到期时间</th>
                            <th class="bsphp-user-validity-column">有效期</th><th class="bsphp-user-last-online-column">最后在线</th><th class="bsphp-user-binding-column">绑定特征</th><th>备注</th><th class="bsphp-user-action-column">操作</th>
                        </tr></thead>
                        <tbody>
                        @forelse($users as $account)
                            <tr>
                                <td class="bsphp-user-select-column"><input type="checkbox" name="user_ids[]" value="{{ $account->id }}" data-card-select></td>
                                <td class="bsphp-user-identity-column bsphp-user-truncate" title="{{ $account->username }}">{{ $account->username }}</td>
                                <td><x-admin.software-user-status :user="$account" /></td>
                                <td>{{ $account->account_concurrency_limit ?: '默认' }}</td><td>{{ $account->machine_concurrency_limit ?: '默认' }}</td>
                                <td class="bsphp-user-expiry-column">@if($account->expires_at)<time class="bsphp-user-expiry" datetime="{{ $account->expires_at->toIso8601String() }}" title="{{ $account->expires_at->toIso8601String() }}">{{ $account->expires_at->format('Y-m-d H:i:s') }}</time>@else 永久 @endif</td>
                                <td class="bsphp-user-validity-column"><strong>{{ $formatRemainingValidity($account->expires_at) }}</strong></td>
                                <td class="bsphp-user-last-online-column" title="{{ $account->last_login_at?->format('Y-m-d H:i:s') }}">{{ $account->last_login_at?->diffForHumans() ?? '—' }}</td>
                                <td class="bsphp-binding-value bsphp-user-truncate" title="{{ $account->bound_device_ciphertext ?: '' }}">{{ $account->bound_device_ciphertext ?: '—' }}</td>
                                <td class="bsphp-user-note-column bsphp-user-truncate" title="{{ $account->note ?: '' }}">{{ $account->note ?: '—' }}</td>
                                <td class="bsphp-user-action-column"><button class="bsphp-detail-button" type="button" data-user-detail
                                    data-title="账号 {{ $account->username }}"
                                    data-action="{{ route('admin.applications.account-users.update', ['adminPath' => $adminPath, 'application' => $application, 'account' => $account]) }}"
                                    data-expires="{{ $account->expires_at?->format('Y-m-d\TH:i:s') }}"
                                    data-binding="{{ $account->bound_device_ciphertext }}" data-account-limit="{{ $account->account_concurrency_limit }}"
                                    data-machine-limit="{{ $account->machine_concurrency_limit }}" data-note="{{ $account->note }}">详情</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="11" class="bsphp-table-empty">无数据</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                @endif
                <x-slot:footer>
                    <span data-page="{{ $users->currentPage() }}" data-total="{{ $users->total() }}" data-per-page="{{ $users->perPage() }}">共 {{ $users->total() }} 条数据</span>
                    @if($users->hasPages())<div class="pager">{{ $users->links() }}</div>@else<span>已显示全部数据</span>@endif
                </x-slot:footer>
            </x-admin.table-frame>

            <x-admin.window-dialog class="user-bulk-dialog" data-user-bulk-dialog content-class="user-bulk-dialog-card">
                    <x-slot:heading><small>BULK OPERATION</small><h3>应用账号批量维护</h3></x-slot:heading>
                    <div class="user-bulk-dialog-body">
                        <div class="bulk-mode-line"><b>A.ID批量处理</b><span class="bulk-radio is-checked"></span><strong>通过索引ID维护</strong></div>
                        <label class="bulk-id-line"><strong>ID：</strong><input data-user-bulk-id-display readonly><small>已选择 <b data-user-bulk-count>0</b> 个软件用户</small></label>
                        <div class="bulk-mode-line"><b>B.筛选选处理</b><span class="bulk-radio"></span><strong>通过范围选择维护</strong></div>
                        <div class="bulk-maintenance-actions"><b>选择维护功能</b><div>
                            @foreach(['add_time'=>'添加时间N(秒/点)','subtract_time'=>'减少时间N(秒/点)','freeze'=>'冻结账号','unfreeze'=>'解除冻结','set_expiry'=>'到期时间N(点/时间截)','bind_feature'=>'绑定特征N','delete'=>'删除(谨慎操作)'] as $actionValue=>$actionLabel)
                                <label><input type="radio" name="action" value="{{ $actionValue }}" required><span>{{ $actionLabel }}</span></label>
                            @endforeach
                        </div><small>选择要执行的结果功能</small></div>
                        <label class="bulk-value-line" data-user-bulk-value-row hidden><strong>维护值 N：</strong><input name="action_value" data-user-bulk-value><small data-user-bulk-value-help></small></label>
                        <p class="bulk-warning"><strong>注意</strong>在批量操作数据库时请先备份相关数据库，数据无价。</p>
                    </div>
                    <footer><button type="button" data-user-bulk-close>取消</button><button class="button button-primary" type="submit">确认操作</button></footer>
            </x-admin.window-dialog>
        </form>
    </section>

    <x-admin.window-dialog class="bsphp-user-detail-card" data-user-detail-dialog :workspace="false">
        <x-slot:heading><small>用户详情</small><h3 data-user-detail-title>编辑软件用户</h3></x-slot:heading>
        <form method="post" data-user-detail-form>
            @csrf @method('PUT')
            <div class="bsphp-user-detail-fields">
                <label><span>到期时间</span><input type="datetime-local" name="expires_at" step="1"></label>
                <label><span>绑定特征</span><input name="bound_device" maxlength="160" placeholder="后台显示完整特征"></label>
                <label><span>账号同时在线数</span><input type="number" name="account_concurrency_limit" min="-1" max="100" required><small>0 使用软件默认，-1 关闭此项</small></label>
                <label><span>机器同时使用量</span><input type="number" name="machine_concurrency_limit" min="-1" max="100" required><small>0 使用软件默认，-1 关闭此项</small></label>
                <label class="detail-note"><span>备注</span><textarea name="note" maxlength="500" rows="4"></textarea></label>
            </div>
            <div class="bsphp-quick-time" data-quick-time>
                <span>快速加时</span>
                @foreach([1, 3, 7, 30] as $quickDays)
                    <button type="button" data-quick-days="{{ $quickDays }}">+{{ $quickDays }} 天</button>
                @endforeach
                <small>从当前到期时间往后加（已到期则从现在算），点确认保存后生效</small>
            </div>
            <footer><button type="button" data-user-detail-close>取消</button><button class="button button-primary" type="submit">确认保存</button></footer>
        </form>
    </x-admin.window-dialog>
    </div>
@endsection
