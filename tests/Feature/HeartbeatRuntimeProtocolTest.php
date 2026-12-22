<?php

namespace Tests\Feature;

use App\Applications\ApplicationCredentialService;
use App\Applications\DailyVerificationCodec;
use App\Applications\HybridPacketCipher;
use App\Cards\CardGenerationService;
use App\Models\Administrator;
use App\Models\Application;
use App\Models\ApplicationAccount;
use App\Models\CardType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HeartbeatRuntimeProtocolTest extends TestCase
{
    use RefreshDatabase;

    public function test_observed_heartbeat_runtime(): void
    {
        $observed = [];
        foreach (['card_login', 'account_recharge'] as $index => $mode) {
            $credentials = app(ApplicationCredentialService::class)->generate();
            $app = Application::query()->create([
                'public_id' => (string) Str::ulid(), 'code' => (string) (9001 + $index),
                'name' => 'Isolated heartbeat fixture', 'mode' => $mode, 'entitlement_kind' => 'duration',
                'status' => 'active', 'payload_mode' => 'constant',
                'payload_value_ciphertext' => '0x100000,0x200000,0x300000',
                'bind_device_enabled' => true, 'max_bound_devices' => 1, 'max_concurrent_sessions' => 1,
                'client_secret_hash' => hash('sha256', $credentials['communication_key_ciphertext']),
                ...$credentials,
            ]);
            $app->riskPolicy()->create(['enabled' => false]);
            $handle = str_repeat($index === 0 ? 'a' : 'b', 64);
            $base = ['key' => 'LOCAL-DEVICE', 'appsafecode' => 'LOCAL-SAFE', 'BSphpSeSsL' => $handle];
            if ($mode === 'card_login') {
                $admin = Administrator::query()->create([
                    'username' => 'local-admin', 'password' => 'local-only-password',
                    'role' => 'super_admin', 'status' => 'active',
                ]);
                $type = CardType::query()->create([
                    'public_id' => (string) Str::ulid(), 'application_id' => $app->id,
                    'name' => 'Local card', 'code' => 'local', 'purpose' => 'login_credential',
                    'benefit_kind' => 'duration', 'duration_seconds' => 86400,
                    'face_price_cents' => 0, 'code_prefix' => 'T', 'code_length' => 20,
                    'secret_length' => 0, 'status' => 'active', 'max_activations' => 1,
                ]);
                $card = app(CardGenerationService::class)->generate($type, 1, $admin)['credentials'][0];
                $login = $this->exchange($app, $base + ['api' => 'login.ic', 'icid' => $card['code']]);
                $heartbeatApi = 'timeout.ic';
            } else {
                ApplicationAccount::query()->create([
                    'public_id' => (string) Str::ulid(), 'application_id' => $app->id,
                    'username' => 'local-user', 'password_hash' => password_hash('local-password', PASSWORD_BCRYPT),
                    'status' => 'active', 'expires_at' => now()->addDay(),
                ]);
                $login = $this->exchange($app, $base + ['api' => 'login.lg', 'user' => 'local-user', 'pwd' => 'local-password']);
                $heartbeatApi = 'timeout.lg';
            }
            $this->assertSame('01', $login[0]);
            $this->assertSame('', $login[$mode === 'card_login' ? 2 : 3]);
            $request = $base + ['api' => $heartbeatApi, 'ih' => '{"cf":0}'];
            foreach (['omitted-first' => [], 'omitted-second' => [], 'legacy-zero' => ['runtime_request' => '0'], 'legacy-one' => ['runtime_request' => '1']] as $label => $extra) {
                $fields = $this->exchange($app, $request + $extra);
                $this->assertSame(['5031', $handle, 'LOCAL-SAFE'], array_slice($fields, 0, 3));
                $this->assertCount(10, $fields);
                $this->assertSame(app(DailyVerificationCodec::class)->dailySignature(), $fields[5]);
                $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $fields[4]);
                $values = array_map(fn ($s) => app(DailyVerificationCodec::class)->decryptUInt32($s), array_slice($fields, 6, 3));
                $hasRuntime = $fields[9] === 'runtime-v1';
                if ($hasRuntime) {
                    $this->assertSame([0x100000, 0x200000, 0x300000], $values);
                } else {
                    $this->assertSame(['', '', '', ''], array_slice($fields, 6));
                }
                $observed[] = $hasRuntime;
            }
            foreach (['missing' => '', 'malformed' => 'invalid', 'unknown' => '{"cf":null}', 'string-zero' => '{"cf":"0"}', 'crc' => '{"cf":1}', 'mixed' => '{"cf":0,"cm":1}', 'tamper' => '{"cf":0,"tm":1}', 'decoy' => '{"cf":0,"dc":1}', 'canary' => '{"cf":0,"c":1}'] as $label => $hint) {
                $fields = $this->exchange($app, array_replace($request, ['ih' => $hint]));
                $this->assertSame(['', '', '', ''], array_slice($fields, 6));
            }
            foreach (['0x0', '0x100000,0x0,0x300000', '0x100000,0x200000', '0x100000000', 'invalid'] as $payload) {
                $app->forceFill(['payload_value_ciphertext' => $payload])->save();
                $fields = $this->exchange($app, $request);
                $this->assertSame(['', '', '', ''], array_slice($fields, 6));
            }
            $app->forceFill(['payload_value_ciphertext' => '0x100000'])->save();
            $single = $this->exchange($app, $request);
            if ($single[9] === 'runtime-v1') {
                $this->assertSame(0x100000, app(DailyVerificationCodec::class)->decryptUInt32($single[6]));
                $this->assertSame(['', ''], array_slice($single, 7, 2));
            }
            $fields = $this->exchange($app, array_replace($request, ['key' => 'WRONG-DEVICE']));
            $this->assertSame('5026', $fields[0]);
            $this->assertSame(['', '', ''], array_slice($fields, 6, 3));
            $this->assertContains($fields[9], ['', '卡密不存在']);
            $fields = $this->exchange($app, array_replace($request, ['BSphpSeSsL' => str_repeat('z', 64)]));
            $this->assertSame('5026', $fields[0]);
            $this->assertSame(['', '', ''], array_slice($fields, 6, 3));
            $this->assertContains($fields[9], ['', '卡密不存在']);
            if ($mode === 'card_login') {
                $app->cards()->sole()->forceFill(['expires_at' => now()->subSecond()])->save();
            } else {
                $app->accounts()->sole()->forceFill(['expires_at' => now()->subSecond()])->save();
            }
            $fields = $this->exchange($app, $request);
            $this->assertSame('5030', $fields[0]);
            $this->assertSame(['', '', '', ''], array_slice($fields, 6));
        }
        $this->assertSame(array_fill(0, 8, true), $observed);
    }

    private function exchange(Application $app, array $parameters): array
    {
        $cipher = app(HybridPacketCipher::class);
        $sealed = $cipher->sealRequestWithContext($app, http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
        $reply = $this->postJson('/AppEn.php?appid='.$app->code.'&md5='.$app->gateway_token, $sealed['envelope'])->assertOk()->json();
        $this->assertArrayNotHasKey('error', $reply, json_encode($reply));
        return explode('|', $cipher->openResponse($reply, $sealed['session_key'], $sealed['request_nonce']));
    }
}
