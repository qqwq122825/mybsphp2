<?php

namespace App\Cards;

use App\Audit\AuditEvent;
use App\Audit\AuditLogger;
use App\Models\ApplicationClientSession;
use App\Models\Card;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Administrator software-user freeze: stop access and preserve authorization time. */
final class CardUserFreezeService
{
    public function apply(Card $target, string $action, Request $request): string
    {
        return DB::transaction(function () use ($target, $action, $request): string {
            $card = Card::query()->with('application')->lockForUpdate()->findOrFail($target->getKey());
            abort_unless($card->application_id === $target->application_id, 404);
            if (! in_array($action, ['freeze', 'unfreeze'], true)) {
                throw ValidationException::withMessages(['action' => '请选择冻结或解冻。']);
            }
            if ($card->activated_at === null || $card->revoked_at !== null
                || in_array($card->status, ['revoked', 'consumed'], true) || $card->user_status === 'revoked') {
                throw ValidationException::withMessages(['action' => '已撤销、已用完或未激活的卡不支持此操作。']);
            }

            $at = CarbonImmutable::now()->startOfSecond();
            $before = [
                'expires_at' => $card->expires_at?->toIso8601String(),
                'user_frozen_at' => $card->user_frozen_at?->toIso8601String(),
                'card_is_frozen' => $card->card_is_frozen,
                'user_status' => $card->user_status,
            ];
            $credited = 0;
            $sessionsClosed = 0;
            if ($action === 'freeze') {
                if ($card->user_status !== 'frozen'
                    && ($card->status !== 'active' || $card->application?->status !== 'active'
                        || $card->expires_at === null || $card->timerRemainingSeconds($at) <= 0)) {
                    throw ValidationException::withMessages(['action' => '已到期的卡不能冻结出新的时长，请先续费。']);
                }
                if ($card->user_status === 'frozen' && $card->user_frozen_at === null) {
                    throw ValidationException::withMessages(['action' => '缺少原冻结时间，请先核对冻结记录。']);
                }
                $card->forceFill([
                    'card_is_frozen' => true,
                    'frozen_at' => $card->card_is_frozen ? ($card->frozen_at ?? $at) : $at,
                    'user_status' => 'frozen',
                    'user_frozen_at' => $card->user_status === 'frozen' ? $card->user_frozen_at : $at,
                ]);
                $sessionsClosed = ApplicationClientSession::query()->where('card_id', $card->id)
                    ->where('status', 'active')->update(['status' => 'logged_out', 'logged_out_at' => $at, 'updated_at' => $at]);
            } else {
                if ($card->user_status === 'frozen') {
                    if ($card->user_frozen_at === null || $card->expires_at === null) {
                        throw ValidationException::withMessages(['action' => '缺少冻结时间或到期记录，请先核对，不自动补时。']);
                    }
                    $start = CarbonImmutable::instance($card->user_frozen_at);
                    if ($start->gt($at) || $card->timerRemainingSeconds($start) <= 0) {
                        throw ValidationException::withMessages(['action' => '冻结记录与剩余时间不一致，请先核对，不恢复已到期权益。']);
                    }
                    // Timer pause already credits its overlap; retain its original deadline.
                    $overlap = max(0, $card->effectiveExpiresAt($at)->getTimestamp() - $card->effectiveExpiresAt($start)->getTimestamp());
                    $credited = max(0, $at->getTimestamp() - $start->getTimestamp() - $overlap);
                    $expiry = $card->expires_at->addSeconds($credited);
                    if ($expiry->year > 9999) {
                        throw ValidationException::withMessages(['action' => '解冻后的到期时间超出允许范围。']);
                    }
                    $card->forceFill(['expires_at' => $expiry, 'user_status' => 'active', 'user_frozen_at' => null]);
                    if ($card->status === 'expired' && $card->effectiveExpiresAt($at)->gt($at)) {
                        $card->forceFill(['status' => 'active']);
                    }
                }
                $card->forceFill(['card_is_frozen' => false, 'frozen_at' => null]);
            }
            $changed = $card->isDirty();
            if ($changed) {
                $card->save();
            }
            app(AuditLogger::class)->record(new AuditEvent(
                action: 'admin.user_'.$action,
                targetType: 'card', targetId: $card->public_id, applicationId: (int) $card->application_id,
                before: $before,
                after: [
                    'expires_at' => $card->expires_at?->toIso8601String(),
                    'user_frozen_at' => $card->user_frozen_at?->toIso8601String(),
                    'remaining_seconds' => $card->timerRemainingSeconds($card->user_frozen_at ?? $at),
                    'freeze_credited_seconds' => $credited, 'sessions_closed' => $sessionsClosed, 'changed' => $changed,
                ],
                reason: '管理员冻结保留剩余时长，解冻补回冻结期间时长；不改归属或余额', actorRole: 'admin',
            ), $request);

            return $action === 'freeze'
                ? '已冻结并保留剩余时长，现有登录已注销。'
                : ($changed ? '已解冻，冻结期间的时长已补回。' : '当前未冻结，未重复补时。');
        }, 3);
    }
}
