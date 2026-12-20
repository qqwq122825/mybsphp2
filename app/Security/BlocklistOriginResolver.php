<?php

namespace App\Security;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\ClientSecuritySubjectState;
use App\Models\GlobalSecurityBlock;
use App\Support\SensitiveDataRedactor;
use Illuminate\Support\Collection;

/** Admin-only diagnostic provenance; never participates in an authentication decision. */
final class BlocklistOriginResolver
{
    /** Capture the actual block record now, so future unblocks cannot erase this explanation. */
    public function capture(?Application $application, string $device, string $ip, string $internalCode): array
    {
        try {
            $log = new AuditLog([
                'application_id' => $application?->getKey(), 'ip' => $ip,
                'before_data' => ['device' => trim($device)],
                'after_data' => ['internal_code' => $internalCode],
            ]);
            $log->forceFill(['id' => 0, 'created_at' => now()]);
            $origin = $this->forLogs(collect([$log]))->get(0);
            $origin['provenance'] = 'request_snapshot';

            return $origin;
        } catch (\Throwable) {
            // Diagnostics must not change the login response, or prevent the ordinary failure audit.
            return $this->unknown('request_snapshot');
        }
    }

    /** Resolve legacy logs in two batched queries; never rewrite immutable audit rows. */
    public function forLogs(Collection $logs): Collection
    {
        $origins = collect();
        $legacy = $logs->filter(function (AuditLog $log) use ($origins): bool {
            $snapshot = data_get($log->after_data, 'blocklist_origin');
            if (is_array($snapshot) && ($snapshot['version'] ?? null) === 1) {
                $origins->put($log->id, $snapshot);

                return false;
            }

            return true;
        });
        if ($legacy->isEmpty()) {
            return $origins;
        }
        $deviceHashes = $legacy->map(fn (AuditLog $log) => trim((string) data_get($log->before_data, 'device', '')))
            ->filter()->map(fn (string $device) => GlobalSecurityBlock::hashValue($device))->unique()->values();
        $ipHashes = $legacy->pluck('ip')->filter()->map(fn (string $ip) => GlobalSecurityBlock::hashValue($ip))->unique()->values();
        $blocks = GlobalSecurityBlock::query()->where(function ($query) use ($deviceHashes, $ipHashes): void {
            $query->where(fn ($q) => $q->where('subject_type', 'device')->whereIn('subject_hash', $deviceHashes))
                ->orWhere(fn ($q) => $q->where('subject_type', 'ip')->whereIn('subject_hash', $ipHashes));
        })->get()->keyBy(fn (GlobalSecurityBlock $block) => $block->subject_type.':'.$block->subject_hash);
        $states = ClientSecuritySubjectState::query()->whereIn('application_id', $legacy->pluck('application_id')->filter()->unique())
            ->whereIn('device_hash', $deviceHashes)->where('status', 'blocked')->get()
            ->keyBy(fn (ClientSecuritySubjectState $state) => $state->application_id.':'.$state->device_hash);

        foreach ($legacy as $log) {
            $origin = $this->unknown();
            $device = trim((string) data_get($log->before_data, 'device', ''));
            $deviceHash = $device !== '' ? GlobalSecurityBlock::hashValue($device) : '';
            $code = (string) data_get($log->after_data, 'internal_code', '');
            // Do not explain a device hit with an unrelated IP block (or vice versa).
            $block = $code === 'IP_BLOCKED'
                ? $blocks->get('ip:'.GlobalSecurityBlock::hashValue((string) $log->ip))
                : $blocks->get('device:'.$deviceHash);
            if ($block && $this->existedUnchangedAt($block, $log)) {
                $origin = $this->describe((string) $block->reason, $block->note,
                    'global_'.$block->subject_type, '全局'.($block->subject_type === 'device' ? '设备' : 'IP').'黑名单',
                    $block->id, $block->updated_at?->format('Y-m-d H:i:s'));
            } elseif ($code !== 'IP_BLOCKED') {
                $state = $states->get($log->application_id.':'.$deviceHash);
                if ($state && $this->existedUnchangedAt($state, $log)
                    && ($state->blocked_until === null || $state->blocked_until->gt($log->created_at))) {
                    $origin = $this->describe((string) $state->reason_code, null,
                        'application_device', '当前软件设备封控', $state->id, $state->updated_at?->format('Y-m-d H:i:s'));
                }
            }
            $origins->put($log->id, $origin);
        }

        return $origins;
    }

    private function existedUnchangedAt(GlobalSecurityBlock|ClientSecuritySubjectState $record, AuditLog $log): bool
    {
        // A later/recreated/edited block is not evidence for an earlier request.
        return $log->created_at !== null && $record->created_at !== null && $record->updated_at !== null
            && $record->created_at->lte($log->created_at) && $record->updated_at->lte($log->created_at);
    }

    private function describe(string $code, ?string $note, string $source, string $sourceLabel, int $recordId, ?string $recordedAt): array
    {
        $label = match ($code) {
            'C0' => '套卡探测达到阈值', 'IH' => '登录完整性检查异常', 'CRC' => '客户端 CRC 校验异常',
            'S0' => '日签校验失败', 'T1' => '异常退出次数达到阈值', 'R0' => '非法能力组合',
            'D0' => '客户端蜜罐事件 D0', 'D1' => '客户端完整性事件 D1',
            'QUICK_BLOCK' => '后台快速拉黑', 'ADMIN_BLOCK', 'GLOBAL_BLOCK' => '后台手动拉黑',
            default => '封禁记录：'.($code !== '' ? $code : '原因码未记录'),
        };

        return ['version' => 1, 'found' => true, 'reason_code' => $code, 'label' => $label,
            'note' => app(SensitiveDataRedactor::class)->redactMessage(trim((string) $note)),
            'source' => $source, 'source_label' => $sourceLabel, 'record_id' => $recordId,
            'recorded_at' => $recordedAt, 'provenance' => 'legacy_lookup'];
    }

    private function unknown(string $provenance = 'legacy_lookup'): array
    {
        return ['version' => 1, 'found' => false, 'label' => '原始封禁原因未留存',
            'reason_code' => '', 'note' => '未找到可核实的当时封禁记录，不推测原因。',
            'source' => 'unknown', 'source_label' => '', 'recorded_at' => null, 'provenance' => $provenance];
    }
}
