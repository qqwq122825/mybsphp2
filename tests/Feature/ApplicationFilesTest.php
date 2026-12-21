<?php

namespace Tests\Feature;

use App\Applications\ApplicationCredentialService;
use App\Applications\DailyVerificationCodec;
use App\Applications\HybridPacketCipher;
use App\Auth\SystemAccessSynchronizer;
use App\Files\MachOReleaseMetadata;
use App\Install\InstallationManager;
use App\Models\Administrator;
use App\Models\Application;
use App\Models\ApplicationAccount;
use App\Models\ApplicationClientSession;
use App\Models\ApplicationFile;
use App\Models\ClientSecurityEvent;
use App\Models\ClientSecuritySubjectState;
use App\Models\GlobalSecurityBlock;
use App\Models\Role;
use App\Security\ClientSecurityReportService;
use App\Security\DeviceSecurityStateService;
use App\Sessions\ClientSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class ApplicationFilesTest extends TestCase
{
    use RefreshDatabase;

    private Application $software;

    private ApplicationAccount $account;

    private string $lockPath;

    private string $handle;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('f', 32)), 'peer_presence.store' => 'array']);
        Storage::fake('local');
        $this->lockPath = storage_path('framework/testing/files.lock');
        config(['mybsphp.install_lock' => $this->lockPath]);
        app(InstallationManager::class)->writeLock(['admin_path' => 'admin', 'secondary_password_enabled' => false]);
        app(SystemAccessSynchronizer::class)->sync();
        $this->software = $this->software('1002');
        $this->account = ApplicationAccount::query()->create([
            'public_id' => (string) Str::ulid(), 'application_id' => $this->software->id,
            'username' => 'files-user', 'password_hash' => 'fixture', 'status' => 'active', 'expires_at' => now()->addHour(),
        ]);
        $this->handle = str_repeat('a', 64);
        app(ClientSessionService::class)->bindAccount($this->software, $this->account, $this->handle, 'test-device');
    }

    protected function tearDown(): void
    {
        @unlink($this->lockPath);
        parent::tearDown();
    }

    private function software(string $code): Application
    {
        return Application::query()->create([
            'public_id' => (string) Str::ulid(), 'code' => $code, 'name' => '文件测试',
            'mode' => 'account_recharge', 'entitlement_kind' => 'duration', 'status' => 'active',
            'client_secret_hash' => 'fixture', 'max_concurrent_sessions' => 1, 'max_bound_devices' => 1,
            'connection_timeout_seconds' => 300,
        ]);
    }

    private function login(bool $allowed = true): void
    {
        $admin = Administrator::query()->create([
            'username' => 'files-'.Str::random(8), 'password' => 'fixture',
            'role' => $allowed ? 'super_admin' : 'agent', 'status' => 'active',
        ]);
        $role = Role::query()->where('code', $allowed ? 'super_admin' : 'agent')->sole();
        if (! $allowed) {
            $role->permissions()->detach();
        }
        $admin->roles()->attach($role);
        $this->actingAs($admin, 'admin');
    }

    private function endpoint(?Application $software = null): string
    {
        return '/admin/applications/'.($software ?? $this->software)->public_id.'/files';
    }

    /** @return TestResponse<Response> */
    private function upload(string $bytes = 'release-one', ?Application $software = null): TestResponse
    {
        return $this->postJson($this->endpoint($software), ['file' => UploadedFile::fake()->createWithContent('MyApp', $bytes)]);
    }

    /** @param array<string, mixed> $changes
     * @return TestResponse<Response>
     */
    private function metadata(array $changes = [], string $code = '1002'): TestResponse
    {
        $software = app(ApplicationCredentialService::class)->ensure(Application::query()->where('code', $code)->sole());
        $cipher = app(HybridPacketCipher::class);
        $packet = $cipher->sealRequestWithContext($software, http_build_query(array_replace([
            'api' => 'file.get', 'BSphpSeSsL' => $this->handle, 'key' => 'test-device',
        ], $changes)));
        $wire = $this->postJson('/AppEn.php?appid='.$software->code.'&md5='.$software->gateway_token, $packet['envelope']);
        if ($wire->getStatusCode() !== 200 || $wire->json('ok') === false) {
            return $wire;
        }
        // Normalize ONLY the decrypted successful body for shared metadata assertions below.
        $plain = $cipher->openResponse($wire->json(), $packet['session_key'], $packet['request_nonce']);
        $this->assertStringStartsWith('01|', $plain);

        return TestResponse::fromBaseResponse(new Response(json_encode([
            'data' => json_decode(substr($plain, 3), true, 512, JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR), 200, ['Content-Type' => 'application/json']));
    }

    public function test_fixed_api_and_upload_form_have_no_user_file_key_or_version(): void
    {
        $this->login();
        $html = $this->get('/admin/applications/'.$this->software->public_id.'/edit?config_tab=files')->assertOk()
            ->assertSee('data-config-tab="files"', false)->assertSee('data-default-config-tab="files"', false)->getContent();
        $this->assertStringNotContainsString('name="file_key"', $html);
        $this->assertStringNotContainsString('name="version"', $html);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('api_url', app(ApplicationCredentialService::class)->serverAddress($this->software->refresh()))
            ->assertJsonPath('api_name', 'file.get');
        $this->metadata()->assertOk()->assertJsonPath('ok', false)->assertJsonPath('error.code', 'FILE_NOT_FOUND');
    }

    public function test_first_file_auto_activates_and_extensionless_binary_is_unchanged(): void
    {
        $this->login();
        $bytes = "\xcf\xfa\xed\xfe\x00\x80\xffbinary\n";
        $this->upload($bytes)->assertOk()->assertJsonPath('rows.0.original_name', 'MyApp')
            ->assertJsonPath('rows.0.enabled', true)->assertJsonMissingPath('rows.0.file_key')->assertJsonMissingPath('rows.0.version');
        $metadata = $this->metadata()->assertOk()->assertJsonPath('data.name', 'MyApp')
            ->assertJsonPath('data.sha256', hash('sha256', $bytes))->assertJsonMissingPath('data.version');
        $url = $metadata->json('data.download_url');
        $this->assertStringNotContainsString($this->handle, $url);
        $download = $this->get($url)->assertOk()->assertDownload('MyApp')->assertHeader('X-Content-Type-Options', 'nosniff');
        if (! $download->baseResponse instanceof BinaryFileResponse) {
            $this->fail('Expected a binary download response');
        }
        $this->assertSame($bytes, $download->baseResponse->getFile()->getContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'application.file_uploaded']);
    }

    public function test_second_upload_is_retained_but_not_published_until_selected(): void
    {
        $this->login();
        $this->upload('A')->assertOk();
        $first = ApplicationFile::query()->sole();
        $oldUrl = $this->metadata()->assertOk()->json('data.download_url');
        $this->upload('B')->assertOk()->assertJsonPath('rows.0.enabled', false);
        $second = ApplicationFile::query()->latest('id')->firstOrFail();
        $this->assertDatabaseCount('application_files', 2);
        $this->metadata()->assertOk()->assertJsonPath('data.sha256', hash('sha256', 'A'));
        $this->patchJson($this->endpoint().'/'.$second->public_id, ['enabled' => true])->assertOk();
        $this->assertFalse($first->fresh()->enabled);
        $this->assertTrue($second->fresh()->enabled);
        $this->assertSame(1, ApplicationFile::query()->where('enabled', true)->count());
        $this->metadata()->assertOk()->assertJsonPath('data.sha256', hash('sha256', 'B'));
        $this->getJson($oldUrl)->assertNotFound();
        Storage::disk('local')->assertExists($first->path);
        $this->patchJson($this->endpoint().'/'.$first->public_id, ['enabled' => true])->assertOk();
        $this->metadata()->assertOk()->assertJsonPath('data.sha256', hash('sha256', 'A'));
        $this->assertFalse($second->fresh()->enabled);
    }

    public function test_disable_or_delete_active_file_never_publishes_another_file_implicitly(): void
    {
        $this->login();
        $this->upload('A');
        $this->upload('B');
        $first = ApplicationFile::query()->oldest('id')->firstOrFail();
        $action = $this->endpoint().'/'.$first->public_id;
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->patchJson($action, ['enabled' => false])->assertOk();
        $this->metadata()->assertOk()->assertJsonPath('ok', false)->assertJsonPath('error.code', 'FILE_NOT_FOUND');
        $this->getJson($url)->assertNotFound();
        $this->upload('C')->assertOk()->assertJsonPath('rows.0.enabled', false);
        $this->metadata()->assertOk()->assertJsonPath('ok', false)->assertJsonPath('error.code', 'FILE_NOT_FOUND');
        $this->patchJson($action, ['enabled' => true])->assertOk();
        $this->deleteJson($action)->assertOk();
        $this->metadata()->assertOk()->assertJsonPath('ok', false)->assertJsonPath('error.code', 'FILE_NOT_FOUND');
        Storage::disk('local')->assertMissing($first->path);
        $this->assertDatabaseCount('application_files', 2);
    }

    public function test_activation_in_one_app_does_not_change_other_apps_selection(): void
    {
        $this->login();
        $other = $this->software('1003');
        $this->upload('A');
        $this->upload('X', $other);
        $this->upload('B');
        $latest = ApplicationFile::query()->where('application_id', $this->software->id)->latest('id')->firstOrFail();
        $this->patchJson($this->endpoint().'/'.$latest->public_id, ['enabled' => true])->assertOk();
        $this->assertSame(1, ApplicationFile::query()->where('application_id', $other->id)->where('enabled', true)->count());
        $otherFile = ApplicationFile::query()->where('application_id', $other->id)->sole();
        $this->patchJson($this->endpoint().'/'.$otherFile->public_id, ['enabled' => true])->assertNotFound();
        $this->deleteJson($this->endpoint().'/'.$otherFile->public_id)->assertNotFound();
        $this->get($this->endpoint().'/'.$otherFile->public_id.'/download')->assertNotFound();
        $this->metadata(code: '1003')->assertUnauthorized();
    }

    public function test_upload_validation_and_native_form_redirect(): void
    {
        $this->login();
        $this->postJson($this->endpoint(), [])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($this->endpoint(), ['file' => UploadedFile::fake()->create('MyApp', 102401)])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('application_files', 0);
        $this->post($this->endpoint(), ['file' => UploadedFile::fake()->createWithContent('MyApp', 'native')])
            ->assertSessionHasNoErrors()->assertRedirect('/admin/applications/'.$this->software->public_id.'/edit?config_tab=files');
    }

    public function test_guest_and_unprivileged_admin_cannot_manage_files(): void
    {
        $this->get($this->endpoint())->assertRedirect('/admin');
        $this->login(false);
        $this->getJson($this->endpoint())->assertForbidden();
        $this->upload()->assertForbidden();
    }

    public function test_unbound_session_wrong_device_and_malformed_requests_are_rejected(): void
    {
        $this->metadata(['BSphpSeSsL' => app(ClientSessionService::class)->issueHandle()])->assertUnauthorized();
        $this->metadata(['key' => 'wrong'])->assertUnauthorized();
        $this->metadata(['key' => ''])->assertUnauthorized();
        $this->metadata(['BSphpSeSsL' => []])->assertUnauthorized();
    }

    public function test_frozen_expired_and_timed_out_sessions_are_rejected(): void
    {
        $this->account->update(['status' => 'frozen']);
        $this->metadata()->assertUnauthorized();
        $this->account->update(['status' => 'active', 'expires_at' => now()->subSecond()]);
        $this->metadata()->assertUnauthorized();
        $this->account->update(['expires_at' => now()->addHour()]);
        ApplicationClientSession::query()->update(['last_heartbeat_at' => now()->subMinutes(6)]);
        $this->metadata()->assertUnauthorized();
    }

    public function test_download_revalidates_session_and_software_state(): void
    {
        $this->login();
        $this->upload();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        ApplicationClientSession::query()->update(['status' => 'logged_out']);
        $this->getJson($url)->assertUnauthorized();
        ApplicationClientSession::query()->update(['status' => 'active']);
        $this->software->update(['status' => 'suspended']);
        $this->metadata()->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $this->software->update(['status' => 'active']);
        Storage::disk('local')->delete(ApplicationFile::query()->sole()->path);
        $this->metadata()->assertOk()->assertJsonPath('ok', false)->assertJsonPath('error.code', 'FILE_NOT_FOUND');
        $this->getJson($url)->assertNotFound();
    }

    public function test_signed_download_url_expires_and_rejects_tampering(): void
    {
        $this->login();
        $this->upload();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->getJson($url.'&tamper=1')->assertForbidden();
        $this->travel(6)->seconds();
        $this->getJson($url)->assertForbidden();
    }

    public function test_legacy_file_get_requires_no_file_key_and_returns_active_selection(): void
    {
        $this->login();
        $this->upload();
        $software = app(ApplicationCredentialService::class)->ensure($this->software);
        $cipher = app(HybridPacketCipher::class);
        $packet = $cipher->sealRequestWithContext($software, http_build_query([
            'api' => 'file.get', 'BSphpSeSsL' => $this->handle, 'key' => 'test-device',
        ]));
        $response = $this->postJson('/AppEn.php?appid='.$software->code.'&md5='.$software->gateway_token, $packet['envelope'])->assertOk();
        $plain = $cipher->openResponse($response->json(), $packet['session_key'], $packet['request_nonce']);
        $this->assertStringStartsWith('01|', $plain);
        $data = json_decode(substr($plain, 3), true);
        $this->assertSame('MyApp', $data['name']);
        $this->get($data['download_url'])->assertOk();
    }

    public function test_upgrade_preserves_latest_enabled_per_app_and_keeps_all_files(): void
    {
        $this->login();
        $other = $this->software('1003');
        $this->upload('A');
        $this->upload('B');
        $this->upload('X', $other);
        ApplicationFile::query()->update(['enabled' => true]);
        $migration = require database_path('migrations/2026_12_01_000042_select_single_active_application_file.php');
        $migration->up();
        $this->assertDatabaseCount('application_files', 3);
        $this->assertSame(1, ApplicationFile::query()->where('application_id', $this->software->id)->where('enabled', true)->count());
        $this->assertSame(1, ApplicationFile::query()->where('application_id', $other->id)->where('enabled', true)->count());
        $this->metadata()->assertOk()->assertJsonPath('data.sha256', hash('sha256', 'B'));
    }

    public function test_separate_json_post_file_routes_are_removed(): void
    {
        $this->login();
        $this->upload()->assertOk();
        foreach (['/api/v2/software/1002/file', '/api/v2/software/1002/files/update'] as $path) {
            $this->postJson($path, ['BSphpSeSsL' => $this->handle, 'device_id' => 'test-device'])->assertNotFound();
            $this->getJson($path)->assertNotFound();
        }
        $this->metadata()->assertOk();
    }

    public function test_download_is_single_use_and_reissue_creates_an_independent_ticket(): void
    {
        $this->login();
        $this->upload('one-use');
        $first = $this->metadata()->assertOk()->json('data.download_url');
        $second = $this->metadata()->assertOk()->json('data.download_url');
        $this->assertNotSame($first, $second);
        $this->get($first)->assertOk()->assertDownload('MyApp');
        Cache::flush();
        $this->getJson($first)->assertStatus(410)->assertJsonPath('error.code', 'FILE_DOWNLOAD_USED');
        $this->get($second)->assertOk();
        $this->getJson($second)->assertStatus(410);
        $this->assertSame(2, DB::table('application_file_downloads')->whereNotNull('consumed_at')->count());
    }

    public function test_same_ip_required_and_wrong_ip_does_not_consume_ticket(): void
    {
        $this->login();
        $this->upload();
        $url = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->metadata()->assertOk()->json('data.download_url');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])->getJson($url)
            ->assertForbidden()->assertJsonPath('error.code', 'FILE_DOWNLOAD_IP_MISMATCH');
        $this->assertSame(0, DB::table('application_file_downloads')->whereNotNull('consumed_at')->count());
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->get($url)->assertOk();
    }

    public function test_five_second_start_window_and_exact_expiry_boundary(): void
    {
        $this->freezeSecond();
        $this->login();
        $this->upload();
        $meta = $this->metadata()->assertOk()->json('data');
        $this->assertSame(now()->addSeconds(5)->utc()->toISOString(), $meta['expires_at']);
        $this->travel(4)->seconds();
        $this->get($meta['download_url'])->assertOk();
        $fresh = $this->metadata()->assertOk()->json('data.download_url');
        $this->travel(5)->seconds();
        $this->getJson($fresh)->assertStatus(410);
        $this->travel(1)->seconds();
        $this->getJson($fresh)->assertForbidden();
    }

    public function test_head_range_and_tamper_do_not_consume_ticket(): void
    {
        $this->login();
        $this->upload();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->head($url)->assertStatus(405);
        $this->getJson($url, ['Range' => 'bytes=0-3'])->assertStatus(416);
        $this->getJson($url.'&tamper=1')->assertForbidden();
        $this->get($url)->assertOk();
    }

    public function test_forwarded_ip_uses_existing_login_resolver_without_new_proxy_configuration(): void
    {
        $this->login();
        $this->upload();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->withHeader('X-Forwarded-For', '192.0.2.10');
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])->get($url)->assertOk();
    }

    public function test_existing_login_ip_resolver_still_rejects_changed_forwarded_ip(): void
    {
        $this->login();
        $this->upload();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->withHeader('X-Forwarded-For', '192.0.2.10');
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->withHeader('X-Forwarded-For', '198.51.100.10')->getJson($url)
            ->assertForbidden()->assertJsonPath('error.code', 'FILE_DOWNLOAD_IP_MISMATCH');
        $this->withHeader('X-Forwarded-For', '192.0.2.10')->get($url)->assertOk();
    }

    public function test_equivalent_ipv6_spelling_has_the_same_identity(): void
    {
        $this->login();
        $this->upload();
        $url = $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::1'])->metadata()->assertOk()->json('data.download_url');
        $this->withServerVariables(['REMOTE_ADDR' => '2001:0db8:0000:0000:0000:0000:0000:0001'])->get($url)->assertOk();
    }

    /** @return list<array{string}> */
    public static function blockTypes(): array
    {
        return [['global'], ['application'], ['service']];
    }

    #[DataProvider('blockTypes')]
    public function test_blacklist_is_rechecked_by_download_before_any_other_request(string $type): void
    {
        $this->login();
        $this->upload();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        if ($type === 'global') {
            GlobalSecurityBlock::rememberDevice('test-device', 'ADMIN_BLOCK', 'local fixture');
        } elseif ($type === 'application') {
            ClientSecuritySubjectState::query()->create([
                'application_id' => $this->software->id, 'device_hash' => hash('sha256', 'test-device'),
                'status' => 'blocked', 'risk_score' => 100, 'reason_code' => 'ADMIN_BLOCK', 'blocked_until' => null,
            ]);
        } else {
            app(DeviceSecurityStateService::class)->block($this->software, 'test-device', 'ADMIN_BLOCK', 'local fixture');
        }
        $this->getJson($url)->assertUnauthorized()->assertJsonPath('error.code', 'FILE_SESSION_INVALID');
        $this->assertSame('security_blocked', ApplicationClientSession::query()->sole()->status);
        $this->metadata()->assertUnauthorized()->assertJsonMissingPath('data.download_url');
        $this->assertSame(0, DB::table('application_file_downloads')->whereNotNull('consumed_at')->count());
    }

    public function test_appapi_metadata_alone_checks_blacklist(): void
    {
        $this->login();
        $this->upload();
        GlobalSecurityBlock::rememberDevice('test-device', 'ADMIN_BLOCK', 'local fixture');
        $this->metadata()->assertUnauthorized()->assertJsonPath('error.code', 'FILE_SESSION_INVALID');
        $this->assertSame('security_blocked', ApplicationClientSession::query()->sole()->status);
        $this->assertSame(0, DB::table('application_file_downloads')->count());
    }

    public function test_compact_v3_builtin_appapi_still_returns_a_decryptable_file_response(): void
    {
        $this->login();
        $this->upload();
        $software = app(ApplicationCredentialService::class)->ensure($this->software);
        $cipher = app(HybridPacketCipher::class);
        $packet = $cipher->sealRequestWithContext($software, http_build_query([
            'api' => 'file.get', 'BSphpSeSsL' => $this->handle, 'key' => 'test-device',
        ]));
        $e = $packet['envelope'];
        $wire = $this->postJson('/AppEn.php?appid='.$software->code.'&md5='.$software->gateway_token,
            [3, $e['ts'], $e['nonce'], $e['ek'], $e['iv'], $e['data'], $e['mac'], $e['auth']])->assertOk()->json();
        $this->assertSame(3, $wire[0]);
        $plain = $cipher->openResponse([
            'v' => 2, 'alg' => HybridPacketCipher::ALGORITHM, 'direction' => 'response',
            'ts' => $wire[1], 'nonce' => $wire[2], 'request_nonce' => $wire[3],
            'iv' => $wire[4], 'data' => $wire[5], 'mac' => $wire[6],
        ], $packet['session_key'], $packet['request_nonce']);
        $this->assertStringStartsWith('01|', $plain);
        $data = json_decode(substr($plain, 3), true, 512, JSON_THROW_ON_ERROR);
        $this->get($data['download_url'])->assertOk();
        $this->getJson($data['download_url'])->assertStatus(410);
    }

    /** @param array<string, mixed> $parameters */
    private function securityExchange(array $parameters): string
    {
        $software = app(ApplicationCredentialService::class)->ensure($this->software);
        $cipher = app(HybridPacketCipher::class);
        $packet = $cipher->sealRequestWithContext($software, http_build_query([
            'BSphpSeSsL' => $this->handle, 'key' => 'test-device', ...$parameters,
        ]));
        $wire = $this->postJson('/AppEn.php?appid='.$software->code.'&md5='.$software->gateway_token, $packet['envelope'])->assertOk();

        return $cipher->openResponse($wire->json(), $packet['session_key'], $packet['request_nonce']);
    }

    public function test_crc_heartbeat_blocks_new_metadata_and_previously_issued_url(): void
    {
        $this->software->riskPolicy()->create(['enabled' => false, 'security_report_mode' => 'enforce']);
        $this->login();
        $this->upload();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $heartbeat = $this->securityExchange(['api' => 'timeout.lg', 'ih' => '{"cm":1}']);
        $this->assertStringStartsWith('5026|', $heartbeat);
        $this->assertSame('security_blocked', ApplicationClientSession::query()->sole()->status);
        $this->assertSame('CRC', ClientSecurityEvent::query()->sole()->event_code);
        $this->assertSame('heartbeat.ih', ClientSecurityEvent::query()->sole()->evidence['source']);
        $this->metadata()->assertUnauthorized()->assertJsonMissingPath('data.download_url');
        $this->getJson($url)->assertUnauthorized()->assertJsonPath('error.code', 'FILE_SESSION_INVALID');
        $this->assertSame(0, DB::table('application_file_downloads')->whereNotNull('consumed_at')->count());
    }

    public function test_crc_security_report_blocks_metadata_and_issued_url(): void
    {
        $this->software->riskPolicy()->create(['enabled' => false, 'security_report_mode' => 'enforce']);
        $this->login();
        $this->upload();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $token = app(ClientSecurityReportService::class)->rotateToken($this->software, $this->handle);
        $ack = $this->securityExchange([
            'api' => 'security.report', 'report_token' => $token,
            'event_id' => 'files-crc-report-0001', 'event_code' => 'CRC', 'evidence' => '{"kind":"text","cm":1}',
        ]);
        $this->assertStringStartsWith('01|accepted|', $ack);
        $this->assertStringEndsWith('|freeze', $ack);
        $this->assertSame('security_blocked', ApplicationClientSession::query()->sole()->status);
        $this->metadata()->assertUnauthorized()->assertJsonMissingPath('data.download_url');
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_clean_crc_heartbeat_keeps_file_access_working(): void
    {
        $this->software->riskPolicy()->create(['enabled' => false, 'security_report_mode' => 'enforce']);
        $this->login();
        $this->upload();
        $this->assertStringStartsWith('5031|', $this->securityExchange(['api' => 'timeout.lg', 'ih' => '{"cm":0}']));
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->get($url)->assertOk();
        $this->assertSame('active', ApplicationClientSession::query()->sole()->status);
    }

    public function test_crc_observe_policy_is_not_silently_changed_to_enforce(): void
    {
        $this->software->riskPolicy()->create(['enabled' => false, 'security_report_mode' => 'observe']);
        $this->login();
        $this->upload();
        $this->assertStringStartsWith('5031|', $this->securityExchange(['api' => 'timeout.lg', 'ih' => '{"cm":1}']));
        $this->assertSame('observe', ClientSecurityEvent::query()->sole()->action);
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->get($url)->assertOk();
        $this->assertSame('active', ApplicationClientSession::query()->sole()->status);
    }

    public function test_cf_alias_clean_runtime_heartbeat_releases_values(): void
    {
        $this->software->forceFill(['payload_value_ciphertext' => '0x1,0x2,0x3'])->save();
        $this->software->riskPolicy()->create(['enabled' => false, 'security_report_mode' => 'observe']);
        foreach (['{"cm":0}', '{"cf":0}', '{"cf":false}', '{"cf":0,"cm":0}'] as $hint) {
            $fields = explode('|', $this->securityExchange(['api' => 'timeout.lg', 'runtime_request' => '1', 'ih' => $hint]));
            $this->assertSame('5031', $fields[0]);
            $this->assertSame('runtime-v1', $fields[9]);
            foreach ([1, 2, 3] as $index => $value) {
                $this->assertSame($value, app(DailyVerificationCodec::class)->decryptUInt32($fields[6 + $index]));
            }
        }
    }

    public function test_cf_alias_mismatch_never_releases_values_in_observe_mode(): void
    {
        $this->software->forceFill(['payload_value_ciphertext' => '0x1,0x2,0x3'])->save();
        $this->software->riskPolicy()->create(['enabled' => false, 'security_report_mode' => 'observe']);
        foreach (['{"cf":1}', '{"cm":1}', '{"cf":1,"cm":0}', '{"cf":0,"cm":1}'] as $hint) {
            $fields = explode('|', $this->securityExchange(['api' => 'timeout.lg', 'runtime_request' => '1', 'ih' => $hint]));
            $this->assertSame('5031', $fields[0]);
            $this->assertSame(['', '', '', ''], array_slice($fields, 6));
        }
        $this->assertSame('active', ApplicationClientSession::query()->sole()->status);
    }

    public function test_cf_alias_mismatch_keeps_existing_enforce_behavior(): void
    {
        $this->software->forceFill(['payload_value_ciphertext' => '0x1,0x2,0x3'])->save();
        $this->software->riskPolicy()->create(['enabled' => false, 'security_report_mode' => 'enforce']);
        $fields = explode('|', $this->securityExchange(['api' => 'timeout.lg', 'runtime_request' => '1', 'ih' => '{"cf":1}']));
        $this->assertSame('5026', $fields[0]);
        $this->assertSame(['', '', '', '卡密不存在'], array_slice($fields, 6));
        $this->assertSame('security_blocked', ApplicationClientSession::query()->sole()->status);
    }

    public function test_runtime_heartbeat_accepts_cm_without_role_and_ignores_legacy_role_labels(): void
    {
        $this->software->forceFill(['payload_value_ciphertext' => '0x16a627b0,0x21ADEC,0x610A0'])->save();
        $this->software->riskPolicy()->create(['enabled' => false, 'security_report_mode' => 'observe']);
        foreach (['{"cm":0}', '{"cm":0,"tm":0,"dc":0,"c":0}', '{"cm":false}',
            '{"cm":0,"role":"helper"}', '{"cm":0,"role":"launcher"}', '{"cm":0,"role":"legacy"}'] as $hint) {
            $fields = explode('|', $this->securityExchange(['api' => 'timeout.lg', 'runtime_request' => '1', 'ih' => $hint]));
            $this->assertSame('5031', $fields[0]);
            $this->assertSame('runtime-v1', $fields[9]);
            foreach ([0x16A627B0, 0x21ADEC, 0x610A0] as $index => $value) {
                $this->assertSame($value, app(DailyVerificationCodec::class)->decryptUInt32($fields[6 + $index]));
            }
        }
    }

    public function test_first_helper_heartbeat_releases_three_values_but_periodic_or_bad_crc_does_not(): void
    {
        $this->software->forceFill(['payload_value_ciphertext' => '0x16a627b0,0x21ADEC,0x610A0'])->save();
        $this->software->riskPolicy()->create(['enabled' => false, 'security_report_mode' => 'observe']);
        $base = ['api' => 'timeout.lg', 'runtime_request' => '1', 'ih' => '{"cm":0}'];
        $fields = explode('|', $this->securityExchange($base));
        $this->assertSame('5031', $fields[0]);
        $this->assertSame('runtime-v1', $fields[9]);
        foreach ([0x16A627B0, 0x21ADEC, 0x610A0] as $index => $value) {
            $this->assertSame($value, app(DailyVerificationCodec::class)->decryptUInt32($fields[6 + $index]));
        }
        foreach ([
            ['runtime_request' => '0'], ['ih' => ''], ['ih' => 'not-json'],
            ['ih' => '{"cm":1}'], ['ih' => '{}'],
            ['ih' => '{"cm":0,"tm":1}'], ['ih' => '{"cm":0,"dc":1}'], ['ih' => '{"cm":0,"c":1}'],
            ['ih' => '{"cm":"0"}'], ['ih' => '[]'],
        ] as $changes) {
            $fields = explode('|', $this->securityExchange(array_replace($base, $changes)));
            $this->assertSame('5031', $fields[0]);
            $this->assertSame(['', '', '', ''], array_slice($fields, 6));
        }
        $this->software->riskPolicy()->update(['security_report_mode' => 'enforce']);
        $fields = explode('|', $this->securityExchange(array_replace($base, ['ih' => '{"cm":1}'])));
        $this->assertSame('5026', $fields[0]);
        $this->assertSame(['', '', '', '卡密不存在'], array_slice($fields, 6));
        $this->assertSame('security_blocked', ApplicationClientSession::query()->sole()->status);
    }

    public function test_invalid_runtime_config_cannot_partially_release_values(): void
    {
        $base = ['api' => 'timeout.lg', 'runtime_request' => '1', 'ih' => '{"cm":0}'];
        foreach (['', '0x0', '0x100000000', '0x1,0x2', '0x1,<bad>,0x3'] as $config) {
            $this->software->forceFill(['payload_value_ciphertext' => $config])->save();
            $this->assertSame(['', '', '', ''], array_slice(explode('|', $this->securityExchange($base)), 6));
        }
        $this->software->forceFill(['payload_value_ciphertext' => '0x16a627b0'])->save();
        $fields = explode('|', $this->securityExchange($base));
        $this->assertSame(0x16A627B0, app(DailyVerificationCodec::class)->decryptUInt32($fields[6]));
        $this->assertSame(['', '', 'runtime-v1'], array_slice($fields, 7));
    }

    private function releaseFixture(string $version = '1.0', string $build = '1'): string
    {
        $json = json_encode(['schema' => 1, 'component' => 'mdh', 'version' => $version, 'build' => $build, 'protocol' => 1], JSON_THROW_ON_ERROR);
        $size = 184 + strlen($json);

        return pack('V8', 0xFEEDFACF, 0x100000C, 0, 2, 1, 152, 0, 0)
            .pack('V2a16P4V4', 0x19, 152, '__TEXT', 0, $size, 0, $size, 7, 5, 1, 0)
            .pack('a16a16P2V8', '__mtxver', '__TEXT', 0, strlen($json), 184, 0, 0, 0, 0, 0, 0, 0).$json;
    }

    /** @return array<string, string> */
    private function cacheQuery(string $version = '1.0', string $build = '1', string $checkOnly = '1'): array
    {
        return ['version_check' => '1', 'check_only' => $checkOnly, 'cached_version' => $version, 'cached_build' => $build, 'cached_protocol' => '1'];
    }

    public function test_matching_release_returns_no_url_and_allocates_no_ticket(): void
    {
        $this->login();
        $this->upload($this->releaseFixture())->assertOk();
        $this->metadata($this->cacheQuery())->assertOk()->assertJsonPath('data.version_check', 1)
            ->assertJsonPath('data.release.version', '1.0')->assertJsonPath('data.release.build', '1')
            ->assertJsonPath('data.need_download', false)->assertJsonMissingPath('data.download_url')->assertJsonMissingPath('data.expires_at');
        $this->assertSame(0, DB::table('application_file_downloads')->count());
    }

    public function test_changed_release_check_only_then_real_download_preserves_single_use(): void
    {
        $this->login();
        $this->upload($this->releaseFixture('1.1', '2'))->assertOk();
        ApplicationFile::query()->sole()->update(['force_update' => true]);
        $this->metadata($this->cacheQuery())->assertOk()->assertJsonPath('data.need_download', true)
            ->assertJsonPath('data.release.version', '1.1')->assertJsonMissingPath('data.download_url');
        $this->assertSame(0, DB::table('application_file_downloads')->count());
        $url = $this->metadata($this->cacheQuery(checkOnly: '0'))->assertOk()->assertJsonPath('data.need_download', true)->json('data.download_url');
        $this->get($url)->assertOk();
        $this->getJson($url)->assertStatus(410);
    }

    public function test_missing_release_metadata_does_not_weaken_legacy_downloads(): void
    {
        $this->login();
        $this->upload('ordinary-extensionless-bytes')->assertOk();
        $this->metadata($this->cacheQuery())->assertStatus(409)->assertJsonPath('error.code', 'FILE_RELEASE_METADATA_MISSING');
        $this->assertSame(0, DB::table('application_file_downloads')->count());
        $this->metadata()->assertOk()->assertJsonMissingPath('data.release');
    }

    public function test_cached_version_never_bypasses_session_device_or_blacklist_checks(): void
    {
        $this->login();
        $this->upload($this->releaseFixture())->assertOk();
        $this->metadata($this->cacheQuery() + ['key' => 'wrong'])->assertUnauthorized();
        $this->metadata($this->cacheQuery() + ['BSphpSeSsL' => str_repeat('b', 64)])->assertUnauthorized();
        GlobalSecurityBlock::rememberDevice('test-device', 'ADMIN_BLOCK', 'version fixture');
        $this->metadata($this->cacheQuery())->assertUnauthorized()->assertJsonMissingPath('data.download_url');
        $this->assertSame(0, DB::table('application_file_downloads')->count());
    }

    public function test_invalid_cached_version_and_invalid_metadata_are_rejected(): void
    {
        $this->login();
        $this->upload($this->releaseFixture())->assertOk();
        $this->metadata($this->cacheQuery(version: '<bad>'))->assertStatus(422)->assertJsonPath('error.code', 'FILE_CACHE_VERSION_INVALID');
        $this->assertSame(0, DB::table('application_file_downloads')->count());
        $this->assertNull(app(MachOReleaseMetadata::class)->read(storage_path('missing-version-fixture')));
    }

    public function test_nonforced_old_cache_has_no_download_url_even_when_download_requested(): void
    {
        $this->login();
        $this->upload($this->releaseFixture('1.1', '2'))->assertOk()->assertJsonPath('rows.0.force_update', false)->assertJsonPath('rows.0.release.version', '1.1')->assertJsonPath('rows.0.release.build', '2');
        foreach (['1', '0'] as $check) {
            $this->metadata($this->cacheQuery(checkOnly: $check))->assertOk()->assertJsonPath('data.force_update', false)
                ->assertJsonPath('data.need_download', false)->assertJsonMissingPath('data.download_url');
        }
        $this->assertSame(0, DB::table('application_file_downloads')->count());
    }

    public function test_missing_cache_can_download_without_force_update(): void
    {
        $this->login();
        $this->upload($this->releaseFixture())->assertOk();
        $data = $this->cacheQuery(version: '', build: '', checkOnly: '0');
        $data['cached_protocol'] = '';
        $this->metadata($data)->assertOk()->assertJsonPath('data.force_update', false)->assertJsonPath('data.need_download', true);
        $this->assertSame(1, DB::table('application_file_downloads')->count());
    }

    public function test_omitted_version_is_missing_cache_and_returns_url_for_both_force_modes(): void
    {
        $this->login();
        $this->upload($this->releaseFixture())->assertOk();
        foreach ([false, true] as $force) {
            ApplicationFile::query()->sole()->update(['force_update' => $force]);
            $check = ['version_check' => '1', 'check_only' => '1'];
            $this->metadata($check)->assertOk()->assertJsonPath('data.need_download', true)
                ->assertJsonPath('data.force_update', $force)->assertJsonMissingPath('data.download_url');
            $this->assertSame(0, DB::table('application_file_downloads')->count());
            $url = $this->metadata(['version_check' => '1', 'check_only' => '0'])->assertOk()
                ->assertJsonPath('data.need_download', true)->assertJsonPath('data.force_update', $force)->json('data.download_url');
            $this->assertIsString($url);
            $this->get($url)->assertOk();
            $this->getJson($url)->assertStatus(410);
            DB::table('application_file_downloads')->delete();
        }
    }

    public function test_admin_force_update_toggle_does_not_switch_active_file(): void
    {
        $this->login();
        $this->upload($this->releaseFixture())->assertOk();
        $file = ApplicationFile::query()->sole();
        $this->patchJson($this->endpoint().'/'.$file->public_id, ['force_update' => true])->assertOk()->assertJsonPath('rows.0.force_update', true);
        $this->assertTrue($file->fresh()->enabled);
        $this->metadata($this->cacheQuery())->assertOk()->assertJsonPath('data.force_update', true)->assertJsonPath('data.need_download', false)->assertJsonMissingPath('data.download_url');
        $this->patchJson($this->endpoint().'/'.$file->public_id, [])->assertUnprocessable();
        $this->patchJson($this->endpoint().'/'.$file->public_id, ['force_update' => false])->assertOk()->assertJsonPath('rows.0.force_update', false);
        $this->assertTrue($file->fresh()->enabled);
        $this->assertDatabaseHas('audit_logs', ['action' => 'application.file_status_updated']);
    }
}
