<?php

namespace Tests\Feature;

use App\Applications\ApplicationCredentialService;
use App\Applications\DailyVerificationCodec;
use App\Applications\HybridPacketCipher;
use App\Cards\CardCredentialHasher;
use App\Cards\CardGenerationService;
use App\Cards\ManualIssueService;
use App\Http\Controllers\AdminRiskControlController;
use App\Models\Administrator;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Card;
use App\Models\CardType;
use App\Models\ClientSecurityEvent;
use App\Models\ClientSecuritySubjectState;
use App\Models\SystemSetting;
use App\Risk\IpRiskControlService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CardIssueAndActivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_universal_card_logs_into_any_card_application_with_permanent_expiry_and_heartbeat(): void
    {
        $testUniversalCard = 'TEST-UNIVERSAL-CARD-001';
        [$application] = $this->applicationAndType();
        $application->riskPolicy()->create(['enabled' => false]);
        SystemSetting::query()->create([
            'key' => 'card_login_trace_enabled', 'value' => 'all', 'type' => 'string', 'group' => 'diagnostics',
        ]);
        SystemSetting::query()->create([
            'key' => 'universal_card_enabled', 'value' => '1', 'type' => 'boolean', 'group' => 'security',
        ]);
        SystemSetting::query()->create([
            'key' => 'universal_card_code_hash', 'value' => hash('sha256', $testUniversalCard),
            'type' => 'string', 'group' => 'security',
        ]);
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('m', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;
        $sealed = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $testUniversalCard, 'key' => 'MASTER-DEVICE-01',
            'appsafecode' => 'MASTER-SAFE', 'BSphpSeSsL' => $handle,
        ], '', '&', PHP_QUERY_RFC3986));

        $response = $this->postJson($gateway, $sealed['envelope'])->assertOk()->json();
        $plain = $cipher->openResponse($response, $sealed['session_key'], $sealed['request_nonce']);
        $fields = explode('|', $plain);
        $this->assertSame('01', $fields[0]);
        $this->assertSame('MASTER-SAFE', $fields[3]);
        $this->assertSame('2099-12-31T23:59:59+08:00', $fields[6]);
        $this->assertSame('MASTER-DEVICE-01', $fields[8]);
        $this->assertSame($handle, $fields[9]);
        $this->assertSame('', $fields[2]);

        $this->assertDatabaseHas('application_client_sessions', [
            'application_id' => $application->getKey(),
            'token_hash' => hash('sha256', $handle),
            'auth_mode' => 'universal',
            'status' => 'active',
        ]);
        $loginLog = AuditLog::query()->where('action', 'client.universal_card_login')->sole();
        $this->assertSame('success', $loginLog->result);
        $this->assertSame('UNIVERSAL_CARD_ACCEPTED', data_get($loginLog->after_data, 'internal_code'));
        $this->assertSame('MASTER-DEVICE-01', data_get($loginLog->before_data, 'device'));
        $this->assertStringNotContainsString($testUniversalCard, json_encode([
            $loginLog->before_data, $loginLog->after_data,
        ], JSON_THROW_ON_ERROR));
        $this->assertSame(1, AuditLog::query()->where('action', 'client.card_login_trace')->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'client.card_login_success']);

        $heartbeat = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'timeout.ic', 'BSphpSeSsL' => $handle, 'key' => 'MASTER-DEVICE-01',
            'appsafecode' => 'MASTER-HEART-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $heartbeatResponse = $this->postJson($gateway, $heartbeat['envelope'])->assertOk()->json();
        $heartbeatFields = explode('|', $cipher->openResponse(
            $heartbeatResponse,
            $heartbeat['session_key'],
            $heartbeat['request_nonce'],
        ));
        $this->assertSame(['5031', $handle, 'MASTER-HEART-SAFE'], array_slice($heartbeatFields, 0, 3));
    }

    public function test_universal_card_heartbeat_fails_after_the_runtime_switch_is_turned_off(): void
    {
        $testUniversalCard = 'TEST-UNIVERSAL-CARD-OFF-HB';
        [$application] = $this->applicationAndType();
        $application->riskPolicy()->create(['enabled' => false]);
        SystemSetting::query()->create([
            'key' => 'universal_card_enabled', 'value' => '1', 'type' => 'boolean', 'group' => 'security',
        ]);
        SystemSetting::query()->create([
            'key' => 'universal_card_code_hash', 'value' => hash('sha256', $testUniversalCard),
            'type' => 'string', 'group' => 'security',
        ]);
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('u', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;
        $sealed = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $testUniversalCard, 'key' => 'MASTER-OFF-HB-DEVICE',
            'appsafecode' => 'MASTER-OFF-HB-SAFE', 'BSphpSeSsL' => $handle,
        ], '', '&', PHP_QUERY_RFC3986));
        $this->postJson($gateway, $sealed['envelope'])->assertOk();

        SystemSetting::query()->whereKey('universal_card_enabled')->update(['value' => '0']);

        $heartbeat = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'timeout.ic', 'BSphpSeSsL' => $handle, 'key' => 'MASTER-OFF-HB-DEVICE',
            'appsafecode' => 'MASTER-OFF-HB-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $heartbeatResponse = $this->postJson($gateway, $heartbeat['envelope'])->assertOk()->json();
        $heartbeatFields = explode('|', $cipher->openResponse(
            $heartbeatResponse,
            $heartbeat['session_key'],
            $heartbeat['request_nonce'],
        ));
        $this->assertSame('5026', $heartbeatFields[0]);
        $this->assertSame($handle, $heartbeatFields[1]);
        $this->assertDatabaseHas('application_client_sessions', [
            'application_id' => $application->getKey(),
            'token_hash' => hash('sha256', $handle),
            'auth_mode' => 'universal',
            'status' => 'logged_out',
        ]);
    }

    public function test_universal_card_is_hidden_while_the_runtime_switch_is_off(): void
    {
        $testUniversalCard = 'TEST-UNIVERSAL-CARD-OFF';
        config(['universal_card.code_hash' => hash('sha256', $testUniversalCard)]);
        [$application] = $this->applicationAndType();
        $application->riskPolicy()->create(['enabled' => false]);
        $cipher = app(HybridPacketCipher::class);
        $sealed = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $testUniversalCard, 'key' => 'MASTER-OFF-DEVICE',
            'appsafecode' => 'MASTER-OFF-SAFE', 'BSphpSeSsL' => str_repeat('n', 64),
        ], '', '&', PHP_QUERY_RFC3986));

        $this->assertMaskedCardFailure($this->postJson(
            '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token,
            $sealed['envelope'],
        ));
        $this->assertDatabaseMissing('application_client_sessions', ['auth_mode' => 'universal']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'client.universal_card_login']);
    }

    public function test_encrypted_card_login_reports_empty_card_explicitly(): void
    {
        [$application] = $this->applicationAndType();
        $application->riskPolicy()->create(['enabled' => false]);
        $cipher = app(HybridPacketCipher::class);
        $request = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => '', 'key' => 'EMPTY-CARD-DEVICE',
            'appsafecode' => 'EMPTY-CARD-SAFE', 'BSphpSeSsL' => str_repeat('q', 64),
        ], '', '&', PHP_QUERY_RFC3986));

        $this->postJson('/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token, $request['envelope'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'EMPTY_CARD')
            ->assertJsonPath('error.message', '卡密为空。');
    }

    public function test_card_from_another_application_is_rejected_by_the_requested_gateway(): void
    {
        [$requestedApplication] = $this->applicationAndType();
        [$cardApplication, $cardType] = $this->applicationAndType('202', '三角洲测试应用');
        $requestedApplication->riskPolicy()->create(['enabled' => false]);
        $cardApplication->riskPolicy()->create(['enabled' => false]);
        SystemSetting::query()->create([
            'key' => 'card_login_trace_enabled', 'value' => 'all', 'type' => 'string', 'group' => 'diagnostics',
        ]);
        $credential = app(CardGenerationService::class)
            ->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $request = $cipher->sealRequestWithContext($requestedApplication, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'key' => 'CROSS-APP-DEVICE',
            'appsafecode' => 'CROSS-APP-SAFE',
            'BSphpSeSsL' => str_repeat('x', 64),
        ], '', '&', PHP_QUERY_RFC3986));

        $this->assertMaskedCardFailure($this->postJson(
            '/AppEn.php?appid='.$requestedApplication->code.'&md5='.$requestedApplication->gateway_token,
            $request['envelope'],
        ));

        $card = Card::query()->where('code_lookup_hash', app(CardCredentialHasher::class)->lookupHash($credential['code']))->sole();
        $this->assertSame($cardApplication->getKey(), $card->application_id);
        $this->assertSame('inventory', $card->status);
        $this->assertNull($card->activated_at);
        $this->assertNull($card->expires_at);
        $trace = AuditLog::query()->where('action', 'client.card_login_trace')->sole();
        $this->assertSame($requestedApplication->code, data_get($trace->before_data, 'application.code'));
        $this->assertSame('INVALID_CARD', data_get($trace->after_data, 'business_code'));
        $this->assertSame([], data_get($trace->after_data, 'card_state'));
    }

    public function test_card_login_diagnostic_switch_records_sanitized_request_response_and_device_mismatch(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->create(['enabled' => false]);
        SystemSetting::query()->create([
            'key' => 'card_login_trace_enabled', 'value' => 'all', 'type' => 'string', 'group' => 'diagnostics',
        ]);
        $administrator = $this->administrator();
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $administrator)['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;
        $firstSession = str_repeat('t', 64);

        $first = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'icpwd' => $credential['secret'],
            'key' => 'TRACE-DEVICE-A', 'appsafecode' => 'TRACE-SAFE-A', 'BSphpSeSsL' => $firstSession,
        ], '', '&', PHP_QUERY_RFC3986));
        $this->postJson($gateway, $first['envelope'])->assertOk();

        $successLog = AuditLog::query()->where('action', 'client.card_login_trace')->sole();
        $successSummary = AuditLog::query()->where('action', 'client.card_login_success')->sole();
        $this->assertSame($successLog->request_id, $successSummary->request_id);
        $this->assertSame('LOGIN_OK', data_get($successSummary->after_data, 'internal_code'));
        $this->assertSame('卡密登录成功', data_get($successSummary->after_data, 'internal_message'));
        $this->assertSame('TRACE-DEVICE-A', data_get($successSummary->before_data, 'device'));
        $this->assertSame('TRACE-DEVICE-A', data_get($successLog->before_data, 'device'));
        $this->assertSame('v2-object', data_get($successLog->before_data, 'wire_format'));
        $this->assertSame('TRACE-SAFE-A', data_get($successLog->before_data, 'parameters.appsafecode'));
        $this->assertSame($firstSession, data_get($successLog->before_data, 'parameters.BSphpSeSsL'));
        $this->assertSame($credential['code'], data_get($successLog->before_data, 'credential'));
        $this->assertSame($credential['code'], data_get($successLog->before_data, 'parameters.icid'));
        $this->assertStringContainsString('icid='.rawurlencode($credential['code']), (string) data_get($successLog->before_data, 'request_query'));
        $this->assertSame('TRACE-DEVICE-A', data_get($successLog->after_data, 'returned_device'));
        $this->assertTrue(data_get($successLog->after_data, 'request_device_matches_binding'));
        // The wire login deliberately uses xx instead of echoing the card.
        $this->assertStringStartsWith('01|xx|', (string) data_get($successLog->after_data, 'legacy_response'));
        $successJson = json_encode([$successLog->before_data, $successLog->after_data], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($credential['code'], $successJson);
        $this->assertStringContainsString('TRACE-SAFE-A', $successJson);
        $this->assertStringContainsString($firstSession, $successJson);

        $second = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'icpwd' => $credential['secret'],
            'key' => 'TRACE-DEVICE-B', 'appsafecode' => 'TRACE-SAFE-B', 'BSphpSeSsL' => str_repeat('u', 64),
        ], '', '&', PHP_QUERY_RFC3986));
        $this->assertMaskedCardFailure($this->postJson($gateway, $second['envelope']), '卡密已绑定其他设备');
        $failureLog = AuditLog::query()->where('action', 'client.auth_failure_masked')->latest('id')->firstOrFail();
        $this->assertSame('DEVICE_MISMATCH', data_get($failureLog->after_data, 'internal_code'));
        $this->assertSame('卡密已绑定其他设备', data_get($failureLog->after_data, 'public_message'));

        $mismatchLog = AuditLog::query()->where('action', 'client.card_login_trace')->latest('id')->firstOrFail();
        $this->assertSame('failed', $mismatchLog->result);
        $this->assertSame('DEVICE_MISMATCH', data_get($mismatchLog->after_data, 'business_code'));
        $this->assertSame('TRACE-DEVICE-B', data_get($mismatchLog->before_data, 'device'));
        $this->assertSame('TRACE-DEVICE-A', data_get($mismatchLog->after_data, 'bound_device'));
        $this->assertFalse(data_get($mismatchLog->after_data, 'request_device_matches_binding'));

        $blockedCredential = app(CardGenerationService::class)->generate($cardType, 1, $administrator)['credentials'][0];
        ClientSecuritySubjectState::query()->create([
            'application_id' => $application->getKey(),
            'device_hash' => hash('sha256', 'TRACE-BLOCKED-DEVICE'),
            'risk_score' => 100,
            'status' => 'blocked',
            'last_event_at' => now(),
            'reason_code' => 'S0',
        ]);
        $blocked = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $blockedCredential['code'], 'icpwd' => $blockedCredential['secret'],
            'key' => 'TRACE-BLOCKED-DEVICE', 'appsafecode' => 'TRACE-SAFE-BLOCKED',
            'BSphpSeSsL' => str_repeat('v', 64),
        ], '', '&', PHP_QUERY_RFC3986));
        $this->assertMaskedCardFailure($this->postJson($gateway, $blocked['envelope']));
        $blockedLog = AuditLog::query()->where('action', 'client.card_login_trace')->latest('id')->firstOrFail();
        $this->assertSame('DEVICE_BLOCKED', data_get($blockedLog->after_data, 'business_code'));
        $this->assertSame('DEVICE_BLOCKLIST_HONEYPOT', data_get($blockedLog->after_data, 'diagnostic_code'));
        $this->assertTrue(data_get($blockedLog->after_data, 'device_security_state.actively_blocked'));
        $this->assertSame('S0', data_get($blockedLog->after_data, 'device_security_state.reason_code'));
        $blockedCard = Card::query()->where('code_lookup_hash', app(CardCredentialHasher::class)->lookupHash($blockedCredential['code']))->sole();
        $this->assertSame('inventory', $blockedCard->status);
        $this->assertNull($blockedCard->bound_device_ciphertext);

        SystemSetting::query()->whereKey('card_login_trace_enabled')->update(['value' => 'errors']);
        $third = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'key' => 'TRACE-DEVICE-A',
            'appsafecode' => 'TRACE-SAFE-C', 'BSphpSeSsL' => $firstSession,
        ], '', '&', PHP_QUERY_RFC3986));
        $this->postJson($gateway, $third['envelope'])->assertOk();
        $this->assertSame(3, AuditLog::query()->where('action', 'client.card_login_trace')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'client.card_login_success')->count());

        $diagnosticFailure = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => 'UNKNOWN-CARD-CODE-123', 'key' => 'TRACE-ERROR-DEVICE',
            'appsafecode' => 'TRACE-SAFE-D', 'BSphpSeSsL' => str_repeat('w', 64),
        ], '', '&', PHP_QUERY_RFC3986));
        $this->assertMaskedCardFailure($this->postJson($gateway, $diagnosticFailure['envelope']));
        $this->assertSame(4, AuditLog::query()->where('action', 'client.card_login_trace')->count());
        $this->assertSame(
            'INVALID_CARD',
            data_get(AuditLog::query()->where('action', 'client.card_login_trace')->latest('id')->firstOrFail()->after_data, 'business_code'),
        );

        SystemSetting::query()->whereKey('card_login_trace_enabled')->update(['value' => 'simple']);
        $simpleFailure = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => 'ANOTHER-UNKNOWN-CARD', 'key' => 'TRACE-SIMPLE-DEVICE',
            'appsafecode' => 'TRACE-SAFE-E', 'BSphpSeSsL' => str_repeat('z', 64),
        ], '', '&', PHP_QUERY_RFC3986));
        $this->assertMaskedCardFailure($this->postJson($gateway, $simpleFailure['envelope']));
        $this->assertSame(4, AuditLog::query()->where('action', 'client.card_login_trace')->count());
        $this->assertSame(
            'INVALID_CARD',
            data_get(AuditLog::query()->where('action', 'client.auth_failure_masked')->latest('id')->firstOrFail()->after_data, 'internal_code'),
        );

        $testUniversalCard = 'TEST-DIAG-UNIVERSAL-001';
        SystemSetting::query()->create([
            'key' => 'universal_card_enabled', 'value' => '1', 'type' => 'boolean', 'group' => 'security',
        ]);
        SystemSetting::query()->create([
            'key' => 'universal_card_code_hash', 'value' => hash('sha256', $testUniversalCard),
            'type' => 'string', 'group' => 'security',
        ]);

        SystemSetting::query()->whereKey('card_login_trace_enabled')->update(['value' => 'errors']);
        $diagnosticUniversal = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $testUniversalCard, 'key' => 'TRACE-UNIVERSAL-DEVICE',
            'appsafecode' => 'TRACE-SAFE-U', 'BSphpSeSsL' => str_repeat('p', 64),
        ], '', '&', PHP_QUERY_RFC3986));
        $this->postJson($gateway, $diagnosticUniversal['envelope'])->assertOk();
        $this->assertSame(5, AuditLog::query()->where('action', 'client.card_login_trace')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'client.universal_card_login')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'client.card_login_success')->count());

        SystemSetting::query()->whereKey('card_login_trace_enabled')->update(['value' => 'simple']);
        $simpleUniversal = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $testUniversalCard, 'key' => 'TRACE-UNIVERSAL-DEVICE-2',
            'appsafecode' => 'TRACE-SAFE-V', 'BSphpSeSsL' => str_repeat('o', 64),
        ], '', '&', PHP_QUERY_RFC3986));
        $this->postJson($gateway, $simpleUniversal['envelope'])->assertOk();
        $this->assertSame(5, AuditLog::query()->where('action', 'client.card_login_trace')->count());
        $this->assertSame(2, AuditLog::query()->where('action', 'client.universal_card_login')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'client.card_login_success')->count());
    }

    public function test_generated_card_can_be_manually_issued_and_activated_once(): void
    {
        $administrator = $this->administrator();
        [$application, $cardType] = $this->applicationAndType();
        // 本用例验证制卡、协议与冻结语义；分档封控由 IpRiskControlTest 独立覆盖。
        $application->riskPolicy()->create(['enabled' => false]);

        $generated = app(CardGenerationService::class)->generate($cardType, 2, $administrator, '测试批次');
        $credential = $generated['credentials'][0];

        $this->assertCount(2, $generated['credentials']);
        $this->assertDatabaseCount('cards', 2);
        $this->assertDatabaseHas('card_batches', [
            'id' => $generated['batch']->getKey(),
            'status' => 'ready',
            'actual_quantity' => 2,
        ]);

        $issue = app(ManualIssueService::class)->issueOffline(
            $cardType,
            1,
            '线下客户 A',
            (string) Str::uuid(),
            '测试发卡',
            $administrator,
        );

        $this->assertSame(1, $issue->quantity);
        $this->assertDatabaseHas('cards', [
            'code_lookup_hash' => app(CardCredentialHasher::class)->lookupHash($credential['code']),
            'status' => 'issued',
        ]);
        $this->assertDatabaseCount('manual_issue_items', 1);

        $response = $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => $credential['secret'],
            'device_id' => 'IOS-DEVICE-001',
            'appsafecode' => 'SAFE-123',
        ]);

        $this->assertSame(200, $response->status(), (string) json_encode($response->json()));
        $response
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.application.code', $application->code)
            ->assertJsonPath('data.card.status', 'active')
            ->assertJsonPath('data.appsafecode', 'SAFE-123')
            ->assertJsonPath('data.payload', '');

        $legacy = $response->json('data.legacy_response');
        $this->assertIsString($legacy);
        $fields = explode('|', $legacy);
        $this->assertStringEndsWith('+08:00', $response->json('data.card.expires_at'));
        $this->assertSame($response->json('data.card.expires_at'), $fields[6]);
        $this->assertSame('01', $fields[0]);
        $this->assertSame('xx', $fields[1]);
        $this->assertSame('', $fields[2]);
        $this->assertSame('', $fields[2]);
        $this->assertSame('SAFE-123', $fields[3]);
        $this->assertSame(8, strlen($fields[4]));
        $this->assertSame(app(DailyVerificationCodec::class)->dailySignature(), $fields[4]);
        $this->assertSame('IOS-DEVICE-001', $fields[8]);

        $cipher = app(HybridPacketCipher::class);
        $sealed = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'icpwd' => $credential['secret'],
            'key' => 'IOS-DEVICE-001',
            'appsafecode' => 'IOS-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));

        $gatewayUrl = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;
        $gatewayResponse = $this->postJson($gatewayUrl, $sealed['envelope']);
        $gatewayResponse->assertOk();

        $gatewayPlaintext = $cipher->openResponse(
            $gatewayResponse->json(),
            $sealed['session_key'],
            $sealed['request_nonce'],
        );
        $gatewayFields = explode('|', $gatewayPlaintext);
        $this->assertSame('01', $gatewayFields[0]);
        $this->assertSame('', $gatewayFields[2]);
        $this->assertSame('IOS-SAFE', $gatewayFields[3]);
        $this->assertSame('IOS-DEVICE-001', $gatewayFields[8]);

        // iOS Demo 使用 wire v3 紧凑数组，数据包中不暴露 iv/data/mac 等字段名称。
        $compactSealed = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'icpwd' => $credential['secret'],
            'key' => 'IOS-DEVICE-001',
            'appsafecode' => 'IOS-COMPACT-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $requestEnvelope = $compactSealed['envelope'];
        $compactRequest = [
            3, $requestEnvelope['ts'], $requestEnvelope['nonce'], $requestEnvelope['ek'],
            $requestEnvelope['iv'], $requestEnvelope['data'], $requestEnvelope['mac'], $requestEnvelope['auth'],
        ];
        $compactResponse = $this->postJson($gatewayUrl, $compactRequest)->assertOk()->json();
        $this->assertTrue(array_is_list($compactResponse));
        $this->assertCount(7, $compactResponse);
        $this->assertSame(3, $compactResponse[0]);
        $expandedCompactResponse = [
            'v' => 2,
            'alg' => HybridPacketCipher::ALGORITHM,
            'direction' => 'response',
            'ts' => $compactResponse[1],
            'nonce' => $compactResponse[2],
            'request_nonce' => $compactResponse[3],
            'iv' => $compactResponse[4],
            'data' => $compactResponse[5],
            'mac' => $compactResponse[6],
        ];
        $compactPlaintext = $cipher->openResponse(
            $expandedCompactResponse,
            $compactSealed['session_key'],
            $compactSealed['request_nonce'],
        );
        $this->assertSame('IOS-COMPACT-SAFE', explode('|', $compactPlaintext)[3]);

        $this->postJson($gatewayUrl, $sealed['envelope'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'PACKET_REPLAYED');

        $application->forceFill(['status' => 'suspended'])->save();
        $disabledRequest = $cipher->sealRequest($application, 'api=login.ic');
        $this->postJson($gatewayUrl, $disabledRequest)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'APP_DISABLED');
        $application->forceFill(['status' => 'active'])->save();

        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => $credential['secret'],
            'device_id' => 'IOS-DEVICE-001',
        ])->assertOk();

        $card = Card::query()
            ->where('code_lookup_hash', app(CardCredentialHasher::class)->lookupHash($credential['code']))
            ->sole();
        $this->assertSame(1, $card->activation_count);
        $this->assertNotNull($card->expires_at);

        // BSPHP semantics: freezing a used card does not freeze its software user.
        $card->forceFill(['card_is_frozen' => true, 'frozen_at' => now()])->save();
        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => $credential['secret'],
            'device_id' => 'IOS-DEVICE-001',
        ])->assertOk();

        // Freezing the software user blocks subsequent logins without changing expiry.
        $expiresAt = $card->fresh()->expires_at;
        $card->forceFill(['user_status' => 'frozen', 'user_frozen_at' => now()])->save();
        $this->assertMaskedCardFailure($this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => $credential['secret'],
            'device_id' => 'IOS-DEVICE-001',
        ]));
        $maskedLog = AuditLog::query()->where('action', 'client.auth_failure_masked')->latest('id')->firstOrFail();
        $this->assertSame('USER_FROZEN', data_get($maskedLog->after_data, 'internal_code'));
        $this->assertSame('INVALID_CARD', data_get($maskedLog->after_data, 'public_code'));
        $this->assertSame(200, data_get($maskedLog->after_data, 'http_status'));
        $this->assertSame($card->public_id, data_get($maskedLog->before_data, 'card_public_id'));
        $this->assertSame($credential['code'], data_get($maskedLog->before_data, 'credential'));
        $this->assertSame('IOS-DEVICE-001', data_get($maskedLog->before_data, 'device'));
        $this->assertTrue($expiresAt->equalTo($card->fresh()->expires_at));
        $card->forceFill(['user_status' => 'active', 'user_frozen_at' => null])->save();

        $this->assertMaskedCardFailure($this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => $credential['secret'],
            'device_id' => 'OTHER-DEVICE',
        ]), '卡密已绑定其他设备');

        $this->postJson('/api/v2/demo/activate', [])->assertNotFound();
        $this->get('/demo/activate')->assertNotFound();
    }

    public function test_generated_inventory_card_can_be_activated_directly(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $credential = app(CardGenerationService::class)
            ->generate($cardType, 1, $this->administrator())['credentials'][0];

        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => $credential['secret'],
            'device_id' => 'IOS-DEVICE-001',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.card.status', 'active');
    }

    public function test_cleared_card_binding_is_claimed_by_next_device_and_rejects_other_devices(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $credential = app(CardGenerationService::class)
            ->generate($cardType, 1, $this->administrator())['credentials'][0];

        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'device_id' => 'FIRST-DEVICE',
        ])->assertOk();

        $card = $application->cards()->sole();
        $card->forceFill([
            'bound_device_ciphertext' => null,
            'bound_device_mask' => null,
        ])->save();

        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'device_id' => 'REBOUND-DEVICE',
        ])->assertOk();

        $this->assertSame('REBOUND-DEVICE', $card->fresh()->bound_device_ciphertext);

        $this->assertMaskedCardFailure($this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'device_id' => 'OTHER-DEVICE',
        ]), '卡密已绑定其他设备');
    }

    public function test_frozen_unused_card_cannot_be_activated(): void
    {
        [, $cardType] = $this->applicationAndType();
        $credential = app(CardGenerationService::class)
            ->generate($cardType, 1, $this->administrator())['credentials'][0];
        Card::query()->where('code_lookup_hash', app(CardCredentialHasher::class)->lookupHash($credential['code']))
            ->update(['card_is_frozen' => true, 'frozen_at' => now()]);

        $this->assertMaskedCardFailure($this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => $credential['secret'],
            'device_id' => 'IOS-DEVICE-001',
        ]));
    }

    public function test_card_password_is_ignored_because_all_cards_are_code_only(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $credential = app(CardGenerationService::class)
            ->generate($cardType, 1, $this->administrator())['credentials'][0];

        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => 'WRONG-SECRET',
            'device_id' => 'IOS-DEVICE-001',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_password_card_requires_the_generated_secret(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $cardType->forceFill(['secret_length' => 8])->save();
        $credential = app(CardGenerationService::class)
            ->generate($cardType, 1, $this->administrator())['credentials'][0];

        $this->assertSame(8, strlen($credential['secret']));

        $this->assertMaskedCardFailure($this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => 'WRONG-SECRET',
            'device_id' => 'IOS-DEVICE-001',
        ]));
        $this->assertDatabaseHas('audit_logs', ['action' => 'client.auth_failure_masked']);

        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'secret' => $credential['secret'],
            'device_id' => 'IOS-DEVICE-001',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_zero_password_card_activates_through_encrypted_appen_gateway(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $cardType->forceFill(['secret_length' => 0])->save();
        $credential = app(CardGenerationService::class)
            ->generate($cardType, 1, $this->administrator())['credentials'][0];

        $this->assertSame('', $credential['secret']);
        $cipher = app(HybridPacketCipher::class);
        $sealed = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'icpwd' => '',
            'key' => 'IOS-SHOUQUAN-DEMO',
            'appsafecode' => 'shouquan-demo',
        ], '', '&', PHP_QUERY_RFC3986));

        $response = $this->postJson(
            '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token,
            $sealed['envelope'],
        )->assertOk();

        $plaintext = $cipher->openResponse(
            $response->json(),
            $sealed['session_key'],
            $sealed['request_nonce'],
        );
        $fields = explode('|', $plaintext);
        $this->assertSame('01', $fields[0]);
        $this->assertSame('shouquan-demo', $fields[3]);
        $this->assertNotSame('', $fields[6]);
        $this->assertSame('IOS-SHOUQUAN-DEMO', $fields[8]);
    }

    public function test_crc_login_block_invalidates_existing_heartbeat_without_runtime_payload(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], ['enabled' => false, 'security_report_mode' => 'enforce']);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('c', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;
        $parameters = ['api' => 'login.ic', 'icid' => $credential['code'], 'key' => 'CRC-LOGIN-DEVICE', 'BSphpSeSsL' => $handle, 'appsafecode' => 'CRC-SAFE', 'ih' => '{"cm":0,"role":"launcher"}'];
        $packet = $cipher->sealRequestWithContext($application, http_build_query($parameters));
        $wire = $this->postJson($gateway, $packet['envelope'])->assertOk()->json();
        $this->assertSame('', explode('|', $cipher->openResponse($wire, $packet['session_key'], $packet['request_nonce']))[2]);
        $parameters['ih'] = '{"cm":1,"role":"launcher"}';
        $packet = $cipher->sealRequestWithContext($application, http_build_query($parameters));
        $this->postJson($gateway, $packet['envelope'])->assertJsonPath('ok', false)->assertJsonPath('error.code', 'INVALID_CARD')->assertJsonPath('error.message', '卡密不存在');
        $packet = $cipher->sealRequestWithContext($application, http_build_query(['api' => 'timeout.ic', 'key' => 'CRC-LOGIN-DEVICE', 'BSphpSeSsL' => $handle, 'appsafecode' => 'CRC-SAFE', 'runtime_request' => '1', 'ih' => '{"cm":0,"role":"helper"}']));
        $wire = $this->postJson($gateway, $packet['envelope'])->assertOk()->json();
        $fields = explode('|', $cipher->openResponse($wire, $packet['session_key'], $packet['request_nonce']));
        $this->assertSame('5026', $fields[0]);
        $this->assertSame(['', '', '', '卡密不存在'], array_slice($fields, 6));
        $this->assertDatabaseHas('application_client_sessions', ['token_hash' => hash('sha256', $handle), 'status' => 'security_blocked']);
    }

    public function test_bsphp_session_handle_and_encrypted_card_heartbeat(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('b', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;

        $login = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'icpwd' => '', 'key' => 'HEARTBEAT-DEVICE',
            'BSphpSeSsL' => $handle, 'appsafecode' => 'LOGIN-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $loginResponse = $this->postJson($gateway, $login['envelope'])->assertOk()->json();
        $loginFields = explode('|', $cipher->openResponse($loginResponse, $login['session_key'], $login['request_nonce']));
        $this->assertSame($handle, $loginFields[9]);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $loginFields[10]);

        $heartbeat = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'timeout.ic', 'BSphpSeSsL' => $handle, 'key' => 'HEARTBEAT-DEVICE', 'appsafecode' => 'HEART-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $heartbeatResponse = $this->postJson($gateway, $heartbeat['envelope'])->assertOk()->json();
        $fields = explode('|', $cipher->openResponse($heartbeatResponse, $heartbeat['session_key'], $heartbeat['request_nonce']));
        $this->assertSame(['5031', $handle, 'HEART-SAFE'], array_slice($fields, 0, 3));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $fields[4] ?? '');
        $this->assertSame(app(DailyVerificationCodec::class)->dailySignature(), $fields[5] ?? '');
        $this->assertCount(10, $fields);
        $this->assertSame(['', '', '', ''], array_slice($fields, 6));
        $this->assertNotSame($loginFields[10], $fields[4]);

        $card = $application->cards()->sole();
        $card->forceFill(['user_status' => 'frozen'])->save();
        $this->postJson('/api/v2/apps/'.$application->public_id.'/sessions/heartbeat', [
            'BSphpSeSsL' => $handle, 'device_id' => 'HEARTBEAT-DEVICE',
        ])->assertOk()
            ->assertJsonPath('data.code', '5026')
            ->assertJsonPath('data.message', '网络连接异常');

        $card->forceFill(['user_status' => 'active', 'expires_at' => now()->subSecond()])->save();
        $this->postJson('/api/v2/apps/'.$application->public_id.'/sessions/heartbeat', [
            'BSphpSeSsL' => $handle, 'device_id' => 'HEARTBEAT-DEVICE',
        ])->assertOk()->assertJsonPath('data.code', '5030');

        // 首次和后续登录都提示已到期，保留兼容的错误码。
        foreach ([str_repeat('e', 64), str_repeat('f', 64)] as $expiredHandle) {
            $expiredLogin = $cipher->sealRequestWithContext($application, http_build_query([
                'api' => 'login.ic', 'icid' => $credential['code'], 'icpwd' => '', 'key' => 'HEARTBEAT-DEVICE',
                'BSphpSeSsL' => $expiredHandle, 'appsafecode' => 'EXPIRED-SAFE',
            ], '', '&', PHP_QUERY_RFC3986));
            $this->assertMaskedCardFailure($this->postJson($gateway, $expiredLogin['envelope']), '卡密已到期');
            $failureLog = AuditLog::query()->where('action', 'client.auth_failure_masked')->latest('id')->firstOrFail();
            $this->assertSame('CARD_EXPIRED', data_get($failureLog->after_data, 'internal_code'));
            $this->assertSame('卡密已到期', data_get($failureLog->after_data, 'public_message'));
        }
    }

    public function test_encrypted_security_report_is_idempotent_and_freezes_high_confidence_subject(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'enforce',
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('s', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;

        $login = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'key' => 'SECURITY-DEVICE',
            'BSphpSeSsL' => $handle, 'appsafecode' => 'LOGIN-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $response = $this->postJson($gateway, $login['envelope'])->assertOk()->json();
        $fields = explode('|', $cipher->openResponse($response, $login['session_key'], $login['request_nonce']));
        $reportToken = $fields[10];

        $sendReport = function () use ($cipher, $application, $gateway, $handle, $reportToken): void {
            $report = $cipher->sealRequestWithContext($application, http_build_query([
                'api' => 'security.report', 'BSphpSeSsL' => $handle, 'key' => 'SECURITY-DEVICE',
                'appsafecode' => 'REPORT-SAFE', 'event_id' => '01SECURITYEVENT000000000001',
                'event_code' => 'D0', 'report_token' => $reportToken,
                'evidence' => json_encode(['selector_hash' => str_repeat('a', 16)]),
            ], '', '&', PHP_QUERY_RFC3986));
            $response = $this->postJson($gateway, $report['envelope'])->assertOk()->json();
            $plain = $cipher->openResponse($response, $report['session_key'], $report['request_nonce']);
            $this->assertSame(['01', 'accepted', 'REPORT-SAFE'], array_slice(explode('|', $plain), 0, 3));
        };

        $sendReport();
        $sendReport();
        $this->assertDatabaseCount('client_security_events', 1);
        $this->assertDatabaseHas('application_client_sessions', ['token_hash' => hash('sha256', $handle), 'status' => 'security_blocked']);
        $this->assertDatabaseHas('cards', ['application_id' => $application->getKey(), 'user_status' => 'frozen']);
        $this->assertDatabaseHas('client_security_subject_states', [
            'application_id' => $application->getKey(), 'device_hash' => hash('sha256', 'SECURITY-DEVICE'),
            'status' => 'blocked', 'reason_code' => 'D0',
        ]);
        $this->assertDatabaseHas('ip_risk_states', [
            'application_id' => $application->getKey(),
            'ip_hash' => hash('sha256', '127.0.0.1'),
            'level' => 'normal', 'permanently_blocked' => false,
            'last_device_hash' => hash('sha256', 'SECURITY-DEVICE'),
            'last_endpoint' => 'security.report',
        ]);
        $this->postJson('/api/v2/apps/'.$application->public_id.'/sessions/heartbeat', [
            'BSphpSeSsL' => $handle, 'device_id' => 'SECURITY-DEVICE',
        ])->assertOk()->assertJsonPath('data.code', '5026');
        $blockedHandle = str_repeat('z', 64);
        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'], 'device_id' => 'SECURITY-DEVICE', 'BSphpSeSsL' => $blockedHandle,
        ])->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error.code', 'INVALID_CARD')
            ->assertJsonPath('error.message', '卡密不存在');
        $this->assertDatabaseMissing('application_client_sessions', ['token_hash' => hash('sha256', $blockedHandle)]);
    }

    public function test_daily_signature_mismatch_signal_freezes_subject_in_enforce_mode(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'enforce',
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('m', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;

        $login = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'key' => 'DAILY-MISMATCH-DEVICE',
            'BSphpSeSsL' => $handle, 'appsafecode' => 'LOGIN-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $response = $this->postJson($gateway, $login['envelope'])->assertOk()->json();
        $fields = explode('|', $cipher->openResponse($response, $login['session_key'], $login['request_nonce']));

        $report = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'security.report', 'BSphpSeSsL' => $handle, 'key' => 'DAILY-MISMATCH-DEVICE',
            'appsafecode' => 'DAILY-REPORT-SAFE', 'event_id' => '01DAILYMISMATCH000000000001',
            'event_code' => 'S0', 'report_token' => $fields[10],
            'evidence' => json_encode(['source' => 'daily-v2', 'clock_delta' => 0]),
        ], '', '&', PHP_QUERY_RFC3986));
        $reportResponse = $this->postJson($gateway, $report['envelope'])->assertOk()->json();
        $plain = $cipher->openResponse($reportResponse, $report['session_key'], $report['request_nonce']);

        $this->assertSame(['01', 'accepted', 'DAILY-REPORT-SAFE'], array_slice(explode('|', $plain), 0, 3));
        $this->assertDatabaseHas('client_security_events', [
            'application_id' => $application->getKey(), 'event_code' => 'S0',
            'severity' => 'high', 'action' => 'freeze',
        ]);
        $securityEvent = ClientSecurityEvent::query()->where('event_code', 'S0')->firstOrFail();
        $this->assertLessThanOrEqual(5, abs($securityEvent->created_at->diffInSeconds(now(), false)));
        $this->assertDatabaseHas('client_security_subject_states', [
            'application_id' => $application->getKey(),
            'device_hash' => hash('sha256', 'DAILY-MISMATCH-DEVICE'),
            'status' => 'blocked', 'reason_code' => 'S0',
        ]);
        $this->assertDatabaseHas('application_client_sessions', [
            'token_hash' => hash('sha256', $handle), 'status' => 'security_blocked',
        ]);
    }

    public function test_successful_login_records_idempotent_abnormal_exit_telemetry_as_observation(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'observe',
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('l', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;
        $telemetry = json_encode([
            'v' => 3,
            'i' => str_repeat('a', 32),
            'q' => 5,
            'c' => 5,
            'n' => 5,
            'm' => 5,
            's' => 95,
            'r' => 4,
            'u' => 5,
            'w' => 3600,
        ], JSON_THROW_ON_ERROR);

        $login = function (string $payload) use ($cipher, $application, $gateway, $credential, $handle): void {
            $request = $cipher->sealRequestWithContext($application, http_build_query([
                'api' => 'login.ic',
                'icid' => $credential['code'],
                'key' => 'LAUNCH-TELEMETRY-DEVICE',
                'BSphpSeSsL' => $handle,
                'appsafecode' => 'LOGIN-SAFE',
                'render_profile' => $payload,
            ], '', '&', PHP_QUERY_RFC3986));
            $this->postJson($gateway, $request['envelope'])->assertOk();
        };

        $login($telemetry);
        $login($telemetry);

        $this->assertDatabaseCount('client_security_events', 1);
        $this->assertDatabaseHas('client_security_events', [
            'application_id' => $application->getKey(),
            'event_id' => str_repeat('a', 32),
            'event_code' => 'T1',
            'severity' => 'medium',
            'action' => 'observe',
        ]);
        $this->assertDatabaseHas('client_security_subject_states', [
            'application_id' => $application->getKey(),
            'device_hash' => hash('sha256', 'LAUNCH-TELEMETRY-DEVICE'),
            'risk_score' => 23,
            'status' => 'observe',
            'reason_code' => 'T1',
        ]);
        $event = ClientSecurityEvent::query()->where('event_id', str_repeat('a', 32))->firstOrFail();
        $this->assertSame(3, data_get($event->evidence, 'version'));
        $this->assertSame(5, data_get($event->evidence, 'revision'));
        $this->assertSame(5, data_get($event->evidence, 'count'));
        $this->assertArrayNotHasKey('times', $event->evidence);
        $this->assertArrayNotHasKey('intervals', $event->evidence);
        $this->assertArrayNotHasKey('uptimes', $event->evidence);

        // 永久账本使用相同 i 更新更高修订，不新增重复事件。
        $login(json_encode([
            'v' => 3, 'i' => str_repeat('a', 32), 'q' => 6, 'c' => 6,
            'n' => 1, 'm' => 1, 'u' => 6, 'r' => 0, 's' => 3600, 'w' => 3600,
        ], JSON_THROW_ON_ERROR));
        $this->assertDatabaseCount('client_security_events', 1);
        $event->refresh();
        $this->assertSame(6, data_get($event->evidence, 'revision'));
        $this->assertSame(6, data_get($event->evidence, 'count'));

        // 可选参数损坏时保留正常登录结果，也不产生第二条事件。
        $login('{broken');
        $this->assertDatabaseCount('client_security_events', 1);
    }

    public function test_login_ignores_abnormal_exit_telemetry_below_three_events(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'observe',
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $request = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'key' => 'LOW-COUNT-LAUNCH-DEVICE',
            'BSphpSeSsL' => str_repeat('r', 64),
            'appsafecode' => 'LOGIN-SAFE',
            'render_profile' => json_encode([
                'v' => 3,
                'i' => str_repeat('c', 32),
                'q' => 2,
                'c' => 2,
                'n' => 2,
                'm' => 2,
                's' => 20,
                'r' => 1,
                'u' => 2,
                'w' => 3600,
            ], JSON_THROW_ON_ERROR),
        ], '', '&', PHP_QUERY_RFC3986));

        $this->postJson('/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token, $request['envelope'])
            ->assertOk();
        $this->assertDatabaseCount('client_security_events', 0);
        $this->assertDatabaseCount('client_security_subject_states', 0);
    }

    public function test_eight_abnormal_exits_within_one_hour_freeze_subject_in_enforce_mode(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'enforce',
            'abnormal_exit_window_minutes' => 60,
            'abnormal_exit_high_threshold' => 8,
        ]);
        $administrator = $this->administrator();
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $administrator)['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('q', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;
        $request = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'key' => 'SEVERE-LAUNCH-DEVICE',
            'BSphpSeSsL' => $handle,
            'appsafecode' => 'LOGIN-SAFE',
            'render_profile' => json_encode([
                'v' => 3,
                'i' => str_repeat('b', 32),
                'q' => 8,
                'c' => 8,
                'n' => 8,
                'm' => 8,
                's' => 3360,
                'r' => 0,
                'u' => 8,
                'w' => 3600,
            ], JSON_THROW_ON_ERROR),
        ], '', '&', PHP_QUERY_RFC3986));

        $this->assertMaskedCardFailure($this->postJson($gateway, $request['envelope']));

        $this->assertDatabaseHas('client_security_events', [
            'application_id' => $application->getKey(),
            'event_id' => str_repeat('b', 32),
            'event_code' => 'T1',
            'severity' => 'high',
            'action' => 'freeze',
        ]);
        $this->assertDatabaseHas('application_client_sessions', [
            'token_hash' => hash('sha256', $handle),
            'status' => 'security_blocked',
        ]);
        $this->assertDatabaseHas('cards', [
            'application_id' => $application->getKey(),
            'user_status' => 'frozen',
        ]);
        $this->assertDatabaseHas('client_security_subject_states', [
            'application_id' => $application->getKey(),
            'device_hash' => hash('sha256', 'SEVERE-LAUNCH-DEVICE'),
            'risk_score' => 100,
            'status' => 'blocked',
            'reason_code' => 'T1',
        ]);
        $this->assertDatabaseHas('ip_risk_states', [
            'application_id' => $application->getKey(),
            'ip_hash' => hash('sha256', '127.0.0.1'),
            'level' => 'normal', 'permanently_blocked' => false,
            'last_device_hash' => hash('sha256', 'SEVERE-LAUNCH-DEVICE'),
            'last_endpoint' => 'client.launch.telemetry',
        ]);

        // 测试设备解除封控后保留历史总账，但从当前修订建立新的处置基线。
        $deviceState = ClientSecuritySubjectState::query()
            ->where('application_id', $application->getKey())
            ->where('device_hash', hash('sha256', 'SEVERE-LAUNCH-DEVICE'))
            ->firstOrFail();
        $this->actingAs($administrator, 'admin');
        app(AdminRiskControlController::class)->unblockDevice(
            Request::create('/private-console/risk-control/device-states/'.$deviceState->getKey().'/unblock', 'POST'),
            'private-console',
            $deviceState,
        );

        $this->assertDatabaseHas('client_security_subject_states', [
            'id' => $deviceState->getKey(), 'status' => 'observe', 'risk_score' => 0,
            'reason_code' => 'ADMIN_RESET',
        ]);
        $this->assertDatabaseHas('cards', [
            'application_id' => $application->getKey(), 'user_status' => 'active',
        ]);
        $event = ClientSecurityEvent::query()->where('event_id', str_repeat('b', 32))->firstOrFail();
        $this->assertSame(8, data_get($event->evidence, 'pardon_revision'));
        $this->assertSame(8, data_get($event->evidence, 'pardon_count'));

        $resumedHandle = str_repeat('z', 64);
        $resumedRequest = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'key' => 'SEVERE-LAUNCH-DEVICE',
            'BSphpSeSsL' => $resumedHandle, 'appsafecode' => 'LOGIN-SAFE',
            'render_profile' => json_encode([
                'v' => 3, 'i' => str_repeat('b', 32), 'q' => 9, 'c' => 9,
                'n' => 1, 'm' => 1, 's' => 30, 'r' => 0, 'u' => 9, 'w' => 3600,
            ], JSON_THROW_ON_ERROR),
        ], '', '&', PHP_QUERY_RFC3986));
        $this->postJson($gateway, $resumedRequest['envelope'])->assertOk();
        $event->refresh();
        $this->assertSame(1, data_get($event->evidence, 'effective_count'));
        $this->assertSame('observe', $event->action);

        // 基线之后再累积到高级阈值，会重新进入封控。
        $reblockRequest = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'key' => 'SEVERE-LAUNCH-DEVICE',
            'BSphpSeSsL' => $resumedHandle, 'appsafecode' => 'LOGIN-SAFE',
            'render_profile' => json_encode([
                'v' => 3, 'i' => str_repeat('b', 32), 'q' => 16, 'c' => 16,
                'n' => 8, 'm' => 8, 's' => 330, 'r' => 7, 'u' => 16, 'w' => 3600,
            ], JSON_THROW_ON_ERROR),
        ], '', '&', PHP_QUERY_RFC3986));
        $this->assertMaskedCardFailure($this->postJson($gateway, $reblockRequest['envelope']));
        $event->refresh();
        $this->assertSame(8, data_get($event->evidence, 'effective_count'));
        $this->assertSame('freeze', $event->action);
        $this->assertDatabaseHas('client_security_subject_states', [
            'id' => $deviceState->getKey(), 'status' => 'blocked', 'reason_code' => 'T1',
        ]);
    }

    public function test_month_old_permanent_exit_ledger_still_freezes_when_short_run_ratio_is_high(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'enforce',
            'abnormal_exit_window_minutes' => 60,
            'abnormal_exit_high_threshold' => 8,
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $request = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'key' => 'MONTH-OLD-LAUNCH-DEVICE',
            'BSphpSeSsL' => str_repeat('m', 64),
            'appsafecode' => 'LOGIN-SAFE',
            'render_profile' => json_encode([
                'v' => 3, 'i' => str_repeat('d', 32), 'q' => 30, 'c' => 30,
                'n' => 0, 'm' => 3, 'u' => 27, 'r' => 0,
                's' => 30 * 86400, 'w' => 3600,
            ], JSON_THROW_ON_ERROR),
        ], '', '&', PHP_QUERY_RFC3986));

        $this->assertMaskedCardFailure($this->postJson(
            '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token,
            $request['envelope'],
        ));

        $event = ClientSecurityEvent::query()->where('event_id', str_repeat('d', 32))->firstOrFail();
        $this->assertSame('high', $event->severity);
        $this->assertSame('freeze', $event->action);
        $this->assertTrue((bool) data_get($event->evidence, 'persistent_severe'));
        $this->assertSame(30, data_get($event->evidence, 'effective_count'));
    }

    public function test_unlimited_application_and_card_limits_allow_multiple_sessions(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->forceFill([
            'max_bound_devices' => 1,
            'max_concurrent_sessions' => 1,
        ])->save();
        $cardType->forceFill([
            'account_concurrency_limit' => -1,
            'machine_concurrency_limit' => -1,
        ])->save();

        $credential = app(CardGenerationService::class)
            ->generate($cardType, 1, $this->administrator())['credentials'][0];

        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'device_id' => 'UNLIMITED-DEVICE-1',
            'BSphpSeSsL' => str_repeat('a', 64),
        ])->assertOk();

        $this->postJson('/__testing/card-activate', [
            'code' => $credential['code'],
            'device_id' => 'UNLIMITED-DEVICE-2',
            'BSphpSeSsL' => str_repeat('b', 64),
        ])->assertOk();

        $this->assertDatabaseCount('application_client_sessions', 2);
    }

    public function test_login_ih_decoy_confirm_blocks_device_in_enforce_mode_with_clear_reason(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'enforce',
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $hint = json_encode([
            'v' => 1, 'o' => 2, 'c' => 1, 'dc' => 1, 's' => [1, 5], 'ls' => 5, 'lk' => 'imp', 'lo' => 0,
        ], JSON_THROW_ON_ERROR);
        $request = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'key' => 'IH-DECOY-DEVICE',
            'BSphpSeSsL' => str_repeat('h', 64),
            'appsafecode' => 'LOGIN-SAFE',
            'ih' => $hint,
        ], '', '&', PHP_QUERY_RFC3986));

        $this->assertMaskedCardFailure($this->postJson(
            '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token,
            $request['envelope'],
        ));
        $this->assertDatabaseMissing('application_client_sessions', [
            'token_hash' => hash('sha256', str_repeat('h', 64)),
        ]);
        $this->assertDatabaseHas('client_security_events', [
            'application_id' => $application->getKey(),
            'event_code' => 'D0',
            'action' => 'freeze',
        ]);
        $this->assertDatabaseHas('client_security_subject_states', [
            'application_id' => $application->getKey(),
            'device_hash' => hash('sha256', 'IH-DECOY-DEVICE'),
            'status' => 'blocked',
            'reason_code' => 'D0',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'client.security_auto_block',
            'result' => 'failed',
        ]);
        $blockLog = AuditLog::query()->where('action', 'client.security_auto_block')->latest('id')->firstOrFail();
        $this->assertStringContainsString('登录 ih：诱饵槽确认', (string) $blockLog->reason);
        $this->assertStringContainsString('槽 1,5', (string) data_get($blockLog->after_data, 'internal_message'));
        $this->assertSame('卡密不存在', data_get($blockLog->after_data, 'public_message'));
        $this->assertSame('INVALID_CARD', data_get($blockLog->after_data, 'public_code'));

        $retry = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'key' => 'IH-DECOY-DEVICE',
            'BSphpSeSsL' => str_repeat('i', 64),
            'appsafecode' => 'LOGIN-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $this->assertMaskedCardFailure($this->postJson(
            '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token,
            $retry['envelope'],
        ));
    }

    public function test_login_ih_real_slot_is_observed_and_does_not_block(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'enforce',
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $request = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'key' => 'IH-REAL-DEVICE',
            'BSphpSeSsL' => str_repeat('j', 64),
            'appsafecode' => 'LOGIN-SAFE',
            'ih' => json_encode([
                'v' => 1, 'o' => 2, 'c' => 1, 'dc' => 0, 's' => [9], 'ls' => 9, 'lk' => 'code', 'lo' => 1,
            ], JSON_THROW_ON_ERROR),
        ], '', '&', PHP_QUERY_RFC3986));

        $this->postJson('/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token, $request['envelope'])
            ->assertOk();
        $this->assertDatabaseHas('application_client_sessions', [
            'token_hash' => hash('sha256', str_repeat('j', 64)),
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('client_security_events', [
            'application_id' => $application->getKey(),
            'event_code' => 'I0',
            'action' => 'observe',
        ]);
        $this->assertDatabaseHas('client_security_subject_states', [
            'application_id' => $application->getKey(),
            'device_hash' => hash('sha256', 'IH-REAL-DEVICE'),
            'status' => 'observe',
            'reason_code' => 'I0',
        ]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'client.security_auto_block']);
    }

    public function test_login_ih_is_ignored_when_security_report_mode_is_disabled(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'disabled',
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $request = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic',
            'icid' => $credential['code'],
            'key' => 'IH-DISABLED-DEVICE',
            'BSphpSeSsL' => str_repeat('k', 64),
            'appsafecode' => 'LOGIN-SAFE',
            'ih' => json_encode([
                'v' => 1, 'o' => 2, 'c' => 1, 'dc' => 1, 's' => [1], 'ls' => 1, 'lk' => 'imp', 'lo' => 0,
            ], JSON_THROW_ON_ERROR),
        ], '', '&', PHP_QUERY_RFC3986));

        $this->postJson('/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token, $request['envelope'])
            ->assertOk();
        $this->assertDatabaseCount('client_security_events', 0);
        $this->assertDatabaseMissing('client_security_subject_states', [
            'device_hash' => hash('sha256', 'IH-DISABLED-DEVICE'),
        ]);
    }

    public function test_security_report_real_slot_d0_is_observed_even_in_enforce_mode(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'enforce',
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('t', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;
        $login = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'key' => 'REAL-SLOT-DEVICE',
            'BSphpSeSsL' => $handle, 'appsafecode' => 'LOGIN-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $response = $this->postJson($gateway, $login['envelope'])->assertOk()->json();
        $fields = explode('|', $cipher->openResponse($response, $login['session_key'], $login['request_nonce']));
        $reportToken = $fields[10];

        $report = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'security.report', 'BSphpSeSsL' => $handle, 'key' => 'REAL-SLOT-DEVICE',
            'appsafecode' => 'REPORT-SAFE', 'event_id' => '01REALSLOTD000000000000001',
            'event_code' => 'D0', 'report_token' => $reportToken,
            'evidence' => json_encode(['slot' => 9, 'kind' => 'code', 'decoy' => false, 'persona' => 'launcher']),
        ], '', '&', PHP_QUERY_RFC3986));
        $plain = $cipher->openResponse(
            $this->postJson($gateway, $report['envelope'])->assertOk()->json(),
            $report['session_key'],
            $report['request_nonce'],
        );
        $this->assertSame(['01', 'accepted', 'REPORT-SAFE'], array_slice(explode('|', $plain), 0, 3));
        $this->assertDatabaseHas('client_security_events', [
            'application_id' => $application->getKey(),
            'event_code' => 'D0',
            'action' => 'observe',
        ]);
        $this->assertDatabaseHas('application_client_sessions', [
            'token_hash' => hash('sha256', $handle),
            'status' => 'active',
        ]);
        $this->assertDatabaseMissing('client_security_subject_states', [
            'device_hash' => hash('sha256', 'REAL-SLOT-DEVICE'),
            'status' => 'blocked',
        ]);
    }

    public function test_security_report_decoy_d0_writes_detailed_block_reason(): void
    {
        [$application, $cardType] = $this->applicationAndType();
        $application->riskPolicy()->updateOrCreate([], [
            ...app(IpRiskControlService::class)->defaults(),
            'security_report_mode' => 'enforce',
        ]);
        $credential = app(CardGenerationService::class)->generate($cardType, 1, $this->administrator())['credentials'][0];
        $cipher = app(HybridPacketCipher::class);
        $handle = str_repeat('u', 64);
        $gateway = '/AppEn.php?appid='.$application->code.'&md5='.$application->gateway_token;
        $login = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'login.ic', 'icid' => $credential['code'], 'key' => 'DECOY-SLOT-DEVICE',
            'BSphpSeSsL' => $handle, 'appsafecode' => 'LOGIN-SAFE',
        ], '', '&', PHP_QUERY_RFC3986));
        $response = $this->postJson($gateway, $login['envelope'])->assertOk()->json();
        $fields = explode('|', $cipher->openResponse($response, $login['session_key'], $login['request_nonce']));
        $reportToken = $fields[10];

        $report = $cipher->sealRequestWithContext($application, http_build_query([
            'api' => 'security.report', 'BSphpSeSsL' => $handle, 'key' => 'DECOY-SLOT-DEVICE',
            'appsafecode' => 'REPORT-SAFE', 'event_id' => '01DECOYSLOTD0000000000001',
            'event_code' => 'D0', 'report_token' => $reportToken,
            'evidence' => json_encode(['slot' => 2, 'invoked' => true, 'decoy' => true]),
        ], '', '&', PHP_QUERY_RFC3986));
        $this->postJson($gateway, $report['envelope'])->assertOk();

        $this->assertDatabaseHas('application_client_sessions', [
            'token_hash' => hash('sha256', $handle),
            'status' => 'security_blocked',
        ]);
        $blockLog = AuditLog::query()->where('action', 'client.security_auto_block')->latest('id')->firstOrFail();
        $this->assertStringContainsString('诱饵命中', (string) $blockLog->reason);
        $this->assertStringContainsString('slot 2', (string) $blockLog->reason);
        $this->assertStringContainsString('诱饵方法被调用', (string) $blockLog->reason);
        $this->assertSame('卡密不存在', data_get($blockLog->after_data, 'public_message'));
    }

    /**
     * @return array{Application, CardType}
     */
    private function applicationAndType(string $code = '201', string $name = '激活演示应用'): array
    {
        $credentials = app(ApplicationCredentialService::class)->generate();
        $application = Application::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => $code,
            'name' => $name,
            'mode' => 'card_login',
            'entitlement_kind' => 'duration',
            'status' => 'active',
            'payload_mode' => 'constant',
            'payload_value_ciphertext' => '0x100000',
            'client_secret_hash' => hash('sha256', $credentials['communication_key_ciphertext']),
            'bind_device_enabled' => true,
            'max_bound_devices' => 1,
            'max_concurrent_sessions' => 1,
            ...$credentials,
        ]);

        $cardType = CardType::query()->create([
            'public_id' => (string) Str::ulid(),
            'application_id' => $application->getKey(),
            'name' => '30 天卡',
            'code' => 'month30',
            'purpose' => 'login_credential',
            'benefit_kind' => 'duration',
            'duration_seconds' => 30 * 86400,
            'face_price_cents' => 3000,
            'code_prefix' => 'DM',
            'code_length' => 20,
            'secret_length' => 0,
            'status' => 'active',
            'max_activations' => 1,
        ]);

        return [$application, $cardType];
    }

    private function administrator(): Administrator
    {
        return Administrator::query()->create([
            'username' => 'card-admin-'.Str::lower(Str::random(6)),
            'password' => 'primary-secret',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }

    private function assertMaskedCardFailure(TestResponse $response, string $message = '卡密不存在'): void
    {
        $response->assertOk()->assertJsonPath('error.code', 'INVALID_CARD');
        $response->assertJsonPath('error.message', $message);
    }
}
