<?php

namespace Tests\Feature;

use App\Applications\ApplicationCredentialService;
use App\Applications\HybridPacketCipher;
use App\Auth\SystemAccessSynchronizer;
use App\Install\InstallationManager;
use App\Models\Administrator;
use App\Models\Application;
use App\Models\ApplicationAccount;
use App\Models\ApplicationClientSession;
use App\Models\ApplicationFile;
use App\Models\Role;
use App\Sessions\ClientSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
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

    /**
     * @param  array<string, mixed>  $changes
     * @return TestResponse<Response>
     */
    private function upload(string $content = 'release-one', array $changes = [], ?Application $software = null): TestResponse
    {
        return $this->postJson($this->endpoint($software), array_replace([
            'file_key' => 'update', 'version' => '1.0.0', 'enabled' => true,
            'file' => UploadedFile::fake()->createWithContent('更新.zip', $content),
        ], $changes));
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return TestResponse<Response>
     */
    private function metadata(array $changes = [], string $code = '1002', string $key = 'update'): TestResponse
    {
        return $this->postJson('/api/v2/software/'.$code.'/files/'.$key, array_replace([
            'BSphpSeSsL' => $this->handle, 'device_id' => 'test-device',
        ], $changes));
    }

    public function test_tab_and_upload_are_independent_from_basic_settings(): void
    {
        $this->login();
        $this->get('/admin/applications/'.$this->software->public_id.'/edit?config_tab=files')->assertOk()
            ->assertSee('data-config-tab="files"', false)->assertSee('data-default-config-tab="files"', false)
            ->assertSee('data-application-files-config', false)->assertSee('文件管理')->assertSee('multipart/form-data', false);
        $result = $this->upload()->assertOk()->assertJsonPath('rows.0.file_key', 'update')
            ->assertJsonPath('rows.0.sha256', hash('sha256', 'release-one'))->assertJsonMissingPath('rows.0.path');
        $file = ApplicationFile::query()->sole();
        Storage::disk('local')->assertExists($file->path);
        $this->assertStringStartsWith('application-files/', $file->path);
        $this->assertStringEndsWith('.bin', $file->path);
        $this->assertSame('文件测试', $this->software->fresh()->name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'application.file_uploaded']);
    }

    public function test_native_upload_redirects_back_to_files_tab(): void
    {
        $this->login();
        $this->post($this->endpoint(), ['file_key' => 'update', 'enabled' => '1', 'file' => UploadedFile::fake()->createWithContent('update.zip', 'native')])
            ->assertSessionHasNoErrors()->assertRedirect('/admin/applications/'.$this->software->public_id.'/edit?config_tab=files');
    }

    public function test_upload_validation_rejects_missing_oversize_and_invalid_key(): void
    {
        $this->login();
        $this->upload(changes: ['file_key' => '../../escape'])->assertUnprocessable()->assertJsonValidationErrors('file_key');
        $this->upload(changes: ['file' => null])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload(changes: ['file' => UploadedFile::fake()->create('large.zip', 102401)])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('application_files', 0);
    }

    public function test_valid_session_can_download_and_credentials_are_not_plaintext_in_url(): void
    {
        $this->login();
        $this->upload()->assertOk();
        $metadata = $this->metadata()->assertOk()->assertJsonPath('data.version', '1.0.0');
        $url = $metadata->json('data.download_url');
        $this->assertStringNotContainsString($this->handle, $url);
        $download = $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertDownload();
        $this->assertStringContainsString(rawurlencode('更新.zip'), $download->headers->get('Content-Disposition'));
    }

    public function test_issued_but_unbound_handle_and_wrong_device_cannot_request_file(): void
    {
        $this->metadata(['BSphpSeSsL' => app(ClientSessionService::class)->issueHandle()])->assertUnauthorized();
        $this->metadata(['device_id' => 'another-device'])->assertUnauthorized();
        $this->metadata(['device_id' => ''])->assertUnprocessable();
        $this->metadata(['BSphpSeSsL' => []])->assertUnprocessable();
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

    public function test_download_checks_revocation_again_after_url_is_issued(): void
    {
        $this->login();
        $this->upload()->assertOk();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        ApplicationClientSession::query()->update(['status' => 'logged_out']);
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_signed_url_expires_and_cannot_be_tampered_with(): void
    {
        $this->login();
        $this->upload()->assertOk();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->getJson($url.'&tamper=1')->assertForbidden();
        $this->travel(6)->minutes();
        $this->getJson($url)->assertForbidden();
    }

    public function test_same_key_replaces_file_and_invalidates_old_download(): void
    {
        $this->login();
        $this->upload()->assertOk();
        $old = ApplicationFile::query()->sole()->path;
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->upload('release-two', ['version' => '2.0.0'])->assertOk();
        $this->assertDatabaseCount('application_files', 1);
        Storage::disk('local')->assertMissing($old);
        $this->getJson($url)->assertNotFound();
        $this->metadata()->assertOk()->assertJsonPath('data.sha256', hash('sha256', 'release-two'));
    }

    public function test_disable_and_delete_block_existing_links(): void
    {
        $this->login();
        $this->upload()->assertOk();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $file = ApplicationFile::query()->sole();
        $action = $this->endpoint().'/'.$file->public_id;
        $this->patchJson($action, ['enabled' => false])->assertOk();
        $this->metadata()->assertNotFound();
        $this->getJson($url)->assertNotFound();
        $this->patchJson($action, ['enabled' => true])->assertOk();
        $this->metadata()->assertOk();
        $this->deleteJson($action)->assertOk()->assertJsonCount(0, 'rows');
        Storage::disk('local')->assertMissing($file->path);
        $this->metadata()->assertNotFound();
        $this->getJson($url)->assertNotFound();
    }

    public function test_cross_software_sessions_and_admin_file_mutations_are_denied(): void
    {
        $this->login();
        $this->upload()->assertOk();
        $other = $this->software('1003');
        $this->upload('other', software: $other)->assertOk();
        $file = ApplicationFile::query()->where('application_id', $other->id)->sole();
        $this->metadata(code: '1003')->assertUnauthorized();
        $this->deleteJson($this->endpoint().'/'.$file->public_id)->assertNotFound();
        $this->patchJson($this->endpoint().'/'.$file->public_id, ['enabled' => false])->assertNotFound();
        $this->get($this->endpoint().'/'.$file->public_id.'/download')->assertNotFound();
        $this->getJson($this->endpoint())->assertOk()->assertJsonCount(1, 'rows');
    }

    public function test_guest_and_unprivileged_administrator_cannot_manage_files(): void
    {
        $this->get($this->endpoint())->assertRedirect('/admin');
        $this->login(false);
        $this->getJson($this->endpoint())->assertForbidden();
        $this->upload()->assertForbidden();
    }

    public function test_disabled_software_and_missing_disk_file_are_not_downloadable(): void
    {
        $this->login();
        $this->upload()->assertOk();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->software->update(['status' => 'suspended']);
        $this->metadata()->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $this->software->update(['status' => 'active']);
        Storage::disk('local')->delete(ApplicationFile::query()->sole()->path);
        $this->metadata()->assertNotFound();
        $this->getJson($url)->assertNotFound();
    }

    public function test_legacy_gateway_uses_encrypted_file_get_with_bound_session(): void
    {
        $this->login();
        $this->upload()->assertOk();
        $software = app(ApplicationCredentialService::class)->ensure($this->software);
        $cipher = app(HybridPacketCipher::class);
        $packet = $cipher->sealRequestWithContext($software, http_build_query([
            'api' => 'file.get', 'file_key' => 'update', 'BSphpSeSsL' => $this->handle, 'key' => 'test-device',
        ]));
        $response = $this->postJson('/AppEn.php?appid=1002&md5='.$software->gateway_token, $packet['envelope'])->assertOk()->json();
        $plain = $cipher->openResponse($response, $packet['session_key'], $packet['request_nonce']);
        $this->assertStringStartsWith('01|', $plain);
        $metadata = json_decode(substr($plain, 3), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('update', $metadata['file_key']);
        $this->get($metadata['download_url'])->assertOk();
    }
}
