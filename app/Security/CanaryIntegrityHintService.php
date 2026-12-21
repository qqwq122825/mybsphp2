<?php

namespace App\Security;

use App\Models\Application;
use App\Models\ClientSecurityEvent;
use App\Risk\IpRiskControlService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CanaryIntegrityHintService
{
    public function __construct(
        private readonly DeviceSecurityStateService $deviceStates,
        private readonly IpRiskControlService $ipRisk,
    ) {}

    /**
     * @return array{should_block: bool, public_code: string, public_message: string, internal_code: string, internal_message: string}
     */
    public function inspectLogin(
        Application $application,
        string $device,
        string $rawHint,
        string $ip,
        string $source = 'login.ih',
    ): array {
        $noop = [
            'should_block' => false,
            'public_code' => '',
            'public_message' => '',
            'internal_code' => '',
            'internal_message' => '',
        ];
        $mode = $this->mode($application);
        $device = trim($device);
        if ($mode === 'disabled' || $device === '') {
            return $noop;
        }

        $hint = CanaryIntegrityHint::parse($rawHint);
        if (! $hint->present) {
            return $noop;
        }

        // cf=1（兼容旧 cm=1；TEXT CRC 失配）在处置模式下与诱饵确认一样拉黑。
        $shouldBlock = $mode === 'enforce' && ($hint->decoyConfirmed || $hint->crcMismatch || $hint->structuralMismatch);
        $action = $shouldBlock ? 'freeze' : 'observe';
        $eventCode = $hint->decoyConfirmed ? 'D0' : ($hint->crcMismatch ? 'CRC' : ($hint->structuralMismatch ? 'T0' : 'I0'));
        $message = $shouldBlock ? $hint->blockNote() : $hint->observeNote();
        if ($source === 'heartbeat.ih') {
            $message = str_replace('登录 ih', '心跳 ih', $message);
        }

        DB::transaction(function () use ($application, $device, $ip, $hint, $shouldBlock, $action, $eventCode, $message, $source): void {
            $eventId = 'ih-'.substr(hash('sha256', $application->getKey().'|'.hash('sha256', $device)), 0, 29);
            $event = ClientSecurityEvent::query()
                ->where('application_id', $application->getKey())
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();
            $values = [
                'application_id' => $application->getKey(),
                'application_client_session_id' => null,
                'card_id' => null,
                'application_account_id' => null,
                'event_id' => $eventId,
                'event_code' => $eventCode,
                'severity' => ($hint->decoyConfirmed || $hint->crcMismatch || $hint->structuralMismatch) ? 'high' : 'medium',
                'ip_hash' => hash('sha256', $ip),
                'device_hash' => hash('sha256', $device),
                'evidence' => $hint->evidence($source),
                'action' => $action,
                'created_at' => now(),
            ];
            if ($event instanceof ClientSecurityEvent) {
                if ($shouldBlock && $event->action !== 'freeze') {
                    $event->forceFill($values)->save();
                } elseif ($event->action !== 'freeze') {
                    $event->forceFill($values)->save();
                }
            } else {
                ClientSecurityEvent::query()->create([
                    'public_id' => (string) Str::ulid(),
                    ...$values,
                ]);
            }

            if ($shouldBlock) {
                $this->deviceStates->block($application, $device, $eventCode, $message);
                $this->ipRisk->blockForClientSecurityEvent(
                    $application,
                    $ip,
                    $device,
                    $source,
                    $eventCode,
                );
            } else {
                $this->deviceStates->observe($application, $device, $hint->decoyConfirmed ? 20 : 8, $eventCode);
            }
        }, 3);

        return [
            'should_block' => $shouldBlock,
            'public_code' => 'INVALID_CARD',
            'public_message' => '卡密不存在',
            'internal_code' => $hint->crcMismatch && ! $hint->decoyConfirmed ? 'CRC_BLOCKED' : 'IH_BLOCKED',
            'internal_message' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array{decoy: bool, real_slot_only: bool, slot: int, note: string}
     */
    public function classifyReport(string $eventCode, array $evidence): array
    {
        $slot = 0;
        if (is_numeric($evidence['slot'] ?? null)) {
            $slot = (int) $evidence['slot'];
        }
        $decoy = $this->truthy($evidence['decoy'] ?? null)
            || $this->truthy($evidence['invoked'] ?? null)
            || in_array($slot, CanaryIntegrityHint::DECOY_SLOTS, true);
        $realSlot = in_array($slot, CanaryIntegrityHint::REAL_SLOTS, true);
        $kind = is_string($evidence['kind'] ?? null) ? (string) $evidence['kind'] : '';
        $persona = is_string($evidence['persona'] ?? null) ? (string) $evidence['persona'] : '';
        $detail = [];
        if ($slot > 0) {
            $detail[] = 'slot '.$slot;
        }
        if ($kind !== '') {
            $detail[] = 'kind='.$kind;
        }
        if ($persona !== '') {
            $detail[] = 'persona='.$persona;
        }
        if ($this->truthy($evidence['invoked'] ?? null)) {
            $detail[] = '诱饵方法被调用';
        }
        $suffix = $detail === [] ? '' : '（'.implode(' ', $detail).'）';

        if ($eventCode === 'CRC' || ($eventCode === 'I0' && $kind === 'text' && CanaryIntegrityHint::crcMismatchIn($evidence))) {
            $note = 'security.report '.$eventCode.'：TEXT CRC 失配'.$suffix.'，已拉黑设备。后续任意软件登录显示卡密不存在。';
        } elseif ($eventCode === 'T0' && $kind === 'text' && $this->truthy($evidence['tm'] ?? null)) {
            $note = 'security.report T0：结构完整性异常'.$suffix.'，已拉黑设备。后续任意软件登录显示卡密不存在。';
        } elseif ($decoy) {
            $note = 'security.report '.$eventCode.'：诱饵命中'.$suffix.'，已拉黑设备。后续任意软件登录显示卡密不存在。';
        } elseif ($realSlot) {
            $note = 'security.report '.$eventCode.'：真槽完整性信号'.$suffix.'，先观察不自动拉黑。';
        } else {
            $note = 'security.report '.$eventCode.'：高置信蜜罐事件'.$suffix.'，已拉黑设备。后续任意软件登录显示卡密不存在。';
        }

        return [
            'decoy' => $decoy,
            'real_slot_only' => $realSlot && ! $decoy,
            'slot' => $slot,
            'note' => $note,
        ];
    }

    /** @param array<string, mixed> $evidence */
    public function shouldFreezeReport(string $eventCode, string $mappedAction, string $mode, array $evidence): bool
    {
        if ($mode !== 'enforce') {
            return false;
        }
        if (($evidence['kind'] ?? null) === 'text'
            && (($eventCode === 'I0' && CanaryIntegrityHint::crcMismatchIn($evidence))
                || ($eventCode === 'T0' && $this->truthy($evidence['tm'] ?? null)))) {
            return true;
        }
        if ($mappedAction !== 'freeze') {
            return false;
        }
        if ($eventCode !== 'D0') {
            return true;
        }

        return ! $this->classifyReport($eventCode, $evidence)['real_slot_only'];
    }

    private function mode(Application $application): string
    {
        $mode = (string) ($application->riskPolicy()->value('security_report_mode') ?? 'observe');

        return in_array($mode, ['disabled', 'observe', 'enforce'], true) ? $mode : 'observe';
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }
}
