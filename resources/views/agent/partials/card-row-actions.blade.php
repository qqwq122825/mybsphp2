@php
    $used = $card->activated_at !== null || in_array($card->status, ['active', 'expired', 'consumed'], true);
    $revoked = in_array($card->status, ['revoked', 'consumed'], true) || $card->revoked_at !== null || $card->user_status === 'revoked';
    $locked = $card->card_is_frozen || $card->user_status === 'frozen';
    $canFreeze = ! $used || $locked
        || ($card->status === 'active' && $card->expires_at !== null && $card->timerRemainingSeconds() > 0);
@endphp
@if(! $revoked)
    @if($canFreeze)
        <form method="post" action="{{ route('agent.cards.action', $card) }}">
            @csrf
            <input type="hidden" name="action" value="{{ $locked ? 'unfreeze' : 'freeze' }}">
            <button type="submit" @if($used) onclick="return confirm('{{ $locked ? '确认解冻？冻结期间的时长会自动补回。' : '确认冻结？现有登录将失效，解冻时补回冻结期间的时长。' }}')" @endif>{{ $locked ? '解冻' : '冻结' }}</button>
        </form>
    @endif
    @if(! empty($renewal))
        @php
            $priceLabel = number_format($renewal['price'] / 100, 2, '.', '');
            $seconds = $renewal['seconds'];
            $durationLabel = $seconds % 86400 === 0 ? intdiv($seconds, 86400).' 天'
                : ($seconds % 3600 === 0 ? intdiv($seconds, 3600).' 小时'
                : ($seconds % 60 === 0 ? intdiv($seconds, 60).' 分钟' : $seconds.' 秒'));
        @endphp
        <form method="post" action="{{ route('agent.cards.action', $card) }}">
            @csrf
            <input type="hidden" name="action" value="renew">
            <input type="hidden" name="renewal_id" value="{{ (string) \Illuminate\Support\Str::ulid() }}">
            <input type="hidden" name="renewal_price_cents" value="{{ $renewal['price'] }}">
            <input type="hidden" name="renewal_seconds" value="{{ $seconds }}">
            <button type="submit" onclick="return confirm('确认扣除 {{ $priceLabel }} 点并续费 {{ $durationLabel }}？')">续费</button>
        </form>
    @endif
    @if(($purchased ?? true) && $card->agentDeleteEligible())
        <form method="post" action="{{ route('agent.cards.action', $card) }}">
            @csrf
            <input type="hidden" name="action" value="delete_card">
            <button type="submit" class="is-danger" title="未激活或激活未满24小时、仍有效的自购卡可退回实际购卡金额">删卡退款</button>
        </form>
    @endif
    @if($used)
        <form method="post" action="{{ route('agent.cards.action', $card) }}">
            @csrf
            <input type="hidden" name="action" value="unbind">
            <button type="submit">解绑</button>
        </form>
    @endif
@endif
