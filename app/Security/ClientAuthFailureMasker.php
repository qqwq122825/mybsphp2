<?php

namespace App\Security;

use App\Audit\AuditEvent;
use App\Audit\AuditLogger;
use App\Cards\CardActivationException;
use App\Cards\CardCredentialHasher;
use App\Cards\CardTimerService;
use App\Models\Application;
use App\Models\Card;
use App\Models\GlobalSecurityBlock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class ClientAuthFailureMasker
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CardCredentialHasher $cardHasher,
    ) {}

    /** @var list<string> */
    private const BLOCKLIST_CODES = ['DEVICE_BLOCKED', 'IP_BLOCKED', 'RISK_BLOCKED'];

    /** @var list<string> */
    private const CARD_INPUT_ERRORS = [
        'EMPTY_CARD',
        'INVALID_PARAMETERS',
        'DEVICE_REQUIRED',
        'UNKNOWN_API',
        'APP_DISABLED',
    ];

    /**
     * @return array{code: string, message: string, status: int, details: array<string, mixed>|null, masked: bool}
     */
    public function cardException(
        CardActivationException $exception,
        Request $request,
        ?Application $application = null,
        string $credential = '',
        string $device = '',
    ): array {
        if (
            in_array($exception->errorCode, self::CARD_INPUT_ERRORS, true)
            || in_array($exception->errorCode, CardTimerService::VISIBLE_ERRORS, true)
        ) {
            $this->recordFailure(
                $exception->errorCode,
                $exception->getMessage(),
                $request,
                $application,
                $credential,
                $device,
                $exception->errorCode,
                $exception->getMessage(),
                $exception->status,
            );

            return [
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'status' => $exception->status,
                'details' => null,
                'masked' => false,
            ];
        }

        return $this->maskedCardFailure(
            $exception->errorCode,
            $exception->getMessage(),
            $request,
            $application,
            $credential,
            $device,
        );
    }

    /**
     * @return array{code: string, message: string, status: int, details: null, masked: true}
     */
    public function maskedCardFailure(
        string $internalCode,
        string $internalMessage,
        Request $request,
        ?Application $application = null,
        string $credential = '',
        string $device = '',
    ): array {
        // 只区分已通过卡密校验的两种常见状态，封控和其他失败仍使用通用提示。
        $publicMessage = match ($internalCode) {
            'CARD_EXPIRED' => '卡密已到期',
            'DEVICE_MISMATCH' => '卡密已绑定其他设备',
            default => '卡密不存在',
        };

        Log::notice('client.card_auth_failure_masked', [
            'internal_code' => $internalCode,
            'internal_message' => $internalMessage,
            'application_public_id' => $application?->public_id,
            'request_path' => $request->path(),
            'ip_hash' => hash('sha256', (string) ($request->ip() ?: '0.0.0.0')),
        ]);

        $this->recordFailure(
            $internalCode,
            $internalMessage,
            $request,
            $application,
            $credential,
            $device,
            'INVALID_CARD',
            $publicMessage,
            200,
        );

        return [
            'code' => 'INVALID_CARD',
            'message' => $publicMessage,
            'status' => 200,
            'details' => null,
            'masked' => true,
        ];
    }

    public function recordIpBlockHit(
        Request $request,
        Application $application,
        string $credential,
        string $device,
    ): void {
        $deviceBlocked = GlobalSecurityBlock::deviceBlocked($device);
        $this->recordFailure(
            $deviceBlocked ? 'DEVICE_BLOCKED' : 'IP_BLOCKED',
            $deviceBlocked ? '设备已拉黑，登录 IP 也在黑名单。' : 'IP 已在黑名单。',
            $request,
            $application,
            $credential,
            $device,
            'INVALID_CARD',
            '卡密不存在',
            200,
        );
    }

    private function recordFailure(
        string $internalCode,
        string $internalMessage,
        Request $request,
        ?Application $application,
        string $credential,
        string $device,
        string $publicCode,
        string $publicMessage,
        int $httpStatus,
    ): void {
        $action = in_array($internalCode, self::BLOCKLIST_CODES, true)
            ? 'client.blocklist_hit'
            : 'client.auth_failure_masked';
        try {
            $this->audit->record(new AuditEvent(
                action: $action,
                targetType: 'application',
                targetId: $application?->public_id,
                applicationId: $application?->getKey(),
                before: [
                    'application' => [
                        'public_id' => $application?->public_id,
                        'name' => $application?->name,
                    ],
                    ...$this->credentialContext($application, $credential),
                    'device' => trim($device),
                ],
                after: [
                    ...($action === 'client.blocklist_hit' ? [
                        'blocklist_origin' => app(BlocklistOriginResolver::class)->capture(
                            $application, $device, (string) $request->ip(), $internalCode,
                        ),
                    ] : []),
                    'diagnostic_code' => $internalCode,
                    'internal_code' => $internalCode,
                    'internal_message' => $internalMessage,
                    'public_code' => $publicCode,
                    'public_message' => $publicMessage,
                    'http_status' => $httpStatus,
                ],
                reason: $internalCode,
                result: 'failed',
                actorRole: 'client',
            ), $request);
        } catch (\Throwable) {
            // 审计存储旁路认证响应；认证结果仍按统一文案返回。
        }
    }

    /** @return array<string, string> */
    private function credentialContext(?Application $application, string $credential): array
    {
        $credential = trim($credential);
        if ($credential === '') {
            return [];
        }
        $card = $application instanceof Application
            ? $application->cards()
                ->where('code_lookup_hash', $this->cardHasher->lookupHash($credential))
                ->first(['public_id'])
            : null;
        $length = mb_strlen($credential);

        return [
            'card_public_id' => $card instanceof Card ? $card->public_id : '',
            'credential' => $credential,
            'credential_masked' => $length <= 4
                ? str_repeat('•', $length)
                : str_repeat('•', min(12, $length - 4)).mb_substr($credential, -4),
            'credential_fingerprint' => substr(hash('sha256', $credential), 0, 16),
        ];
    }
}
