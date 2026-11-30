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
        return $this->postJson('/api/v2/software/'.$code.'/file', array_replace([
            'BSphpSeSsL' => $this->handle, 'device_id' => 'test-device',
        ], $changes));
    }

    public function test_fixed_api_and_upload_form_have_no_user_file_key_or_version(): void
    {
        $this->login();
        $html = $this->get('/admin/applications/'.$this->software->public_id.'/edit?config_tab=files')->assertOk()
            ->assertSee('data-config-tab="files"', false)->assertSee('data-default-config-tab="files"', false)->getContent();
        $this->assertStringNotContainsString('name="file_key"', $html);
        $this->assertStringNotContainsString('name="version"', $html);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('api_url', url('/api/v2/software/1002/file'));
        $this->metadata()->assertNotFound();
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
        $this->metadata()->assertNotFound();
        $this->getJson($url)->assertNotFound();
        $this->upload('C')->assertOk()->assertJsonPath('rows.0.enabled', false);
        $this->metadata()->assertNotFound();
        $this->patchJson($action, ['enabled' => true])->assertOk();
        $this->deleteJson($action)->assertOk();
        $this->metadata()->assertNotFound();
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
        $this->metadata(['device_id' => 'wrong'])->assertUnauthorized();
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
        $this->metadata()->assertNotFound();
        $this->getJson($url)->assertNotFound();
    }

    public function test_signed_download_url_expires_and_rejects_tampering(): void
    {
        $this->login();
        $this->upload();
        $url = $this->metadata()->assertOk()->json('data.download_url');
        $this->getJson($url.'&tamper=1')->assertForbidden();
        $this->travel(6)->minutes();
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
}
