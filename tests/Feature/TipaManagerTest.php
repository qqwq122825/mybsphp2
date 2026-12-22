<?php

namespace Tests\Feature;

use App\Auth\SystemAccessSynchronizer;
use App\Install\InstallationManager;
use App\Models\Administrator;
use App\Models\Application;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class TipaManagerTest extends TestCase
{
    use RefreshDatabase;

    private Application $software;

    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('f', 32)), 'peer_presence.store' => 'array']);
        Storage::fake('local');
        $this->lockPath = storage_path('framework/testing/tipa.lock');
        config(['mybsphp.install_lock' => $this->lockPath]);
        app(InstallationManager::class)->writeLock(['admin_path' => 'admin', 'secondary_password_enabled' => false]);
        app(SystemAccessSynchronizer::class)->sync();
        $this->software = $this->software('1002');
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
        return '/admin/applications/'.($software ?? $this->software)->public_id.'/tipa';
    }

    private function package(string $entry = 'Payload/Demo.app/Info.plist'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tipa');
        try {
            $zip = new \ZipArchive;
            $zip->open($path, \ZipArchive::OVERWRITE);
            $zip->addFromString($entry, '<plist/>');
            $zip->close();

            return file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    private function upload(?string $bytes = null): string
    {
        $file = UploadedFile::fake()->createWithContent('测试.tipa', $bytes ?? $this->package());

        return $this->postJson($this->endpoint(), ['file' => $file])->assertCreated()->json('public_id');
    }

    private function issue(string $id): string
    {
        $result = $this->postJson($this->endpoint().'/'.$id.'/links')->assertCreated()->assertJsonStructure(['url', 'expires_at']);
        $this->assertTrue($result->headers->hasCacheControlDirective('no-store'));

        return $result->json('url');
    }

    public function test_tab_is_rendered_after_files_and_scoped_to_edited_software(): void
    {
        $this->login();
        $this->get('/admin/applications/'.$this->software->public_id.'/edit?config_tab=tipa')
            ->assertOk()->assertSeeInOrder(['data-config-tab="files"', 'data-config-tab="tipa"', 'TIPA 管理', 'data-tipa-config'], false)
            ->assertSee('data-default-config-tab="tipa"', false);
        $this->get('/admin/applications/create')->assertOk()->assertDontSee('data-config-tab="tipa"', false);
    }

    public function test_management_requires_file_permission_and_is_scoped(): void
    {
        $this->get($this->endpoint())->assertRedirect('/admin');
        $this->login();
        $id = $this->upload();
        $this->getJson($this->endpoint())->assertJsonPath('rows.0.original_name', '测试.tipa')
            ->assertJsonPath('rows.0.public_id', $id)->assertJsonMissingPath('rows.0.path');
        $other = $this->endpoint($this->software('1003'));
        $this->getJson($other)->assertJsonCount(0, 'rows');
        $this->postJson($other.'/'.$id.'/links')->assertNotFound();
        $this->deleteJson($other.'/'.$id)->assertNotFound();
        $this->login(false);
        $this->getJson($this->endpoint())->assertForbidden();
        $this->postJson($this->endpoint())->assertForbidden();
        $this->postJson($this->endpoint().'/'.$id.'/links')->assertForbidden();
        $this->deleteJson($this->endpoint().'/'.$id)->assertForbidden();
        $this->assertDatabaseCount('application_files', 0);
    }

    public function test_upload_rejects_wrong_extension_wrong_layout_corrupt_and_oversize_files(): void
    {
        $this->login();
        foreach ([
            UploadedFile::fake()->createWithContent('demo.zip', $this->package()),
            UploadedFile::fake()->createWithContent('demo.tipa', $this->package('notes.txt')),
            UploadedFile::fake()->createWithContent('demo.tipa', 'not a zip'),
            UploadedFile::fake()->create('demo.tipa', 102401),
        ] as $file) {
            $this->postJson($this->endpoint(), ['file' => $file])->assertUnprocessable()->assertJsonValidationErrors('file');
        }
        $this->assertDatabaseCount('tipa_files', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_guest_first_get_only_and_exact_expiry(): void
    {
        $this->freezeSecond();
        $this->login();
        $bytes = $this->package();
        $id = $this->upload($bytes);
        $url = $this->issue($id);
        $second = $this->issue($id);
        $unused = $this->issue($id);
        $this->assertNotSame($url, $second);
        $this->assertDatabaseHas('tipa_links', ['token_hash' => hash('sha256', basename($url))]);
        $this->assertDatabaseMissing('tipa_links', ['token_hash' => basename($url)]);
        auth('admin')->logout();
        $this->assertGuest('admin');
        $this->call('HEAD', $url)->assertStatus(405);
        $this->get($url, ['Range' => 'bytes=0-9'])->assertStatus(416);
        $this->get($url, ['Sec-Purpose' => 'prefetch'])->assertNoContent();
        $this->travel(3599)->seconds();
        $response = $this->get($url)->assertOk()->assertDownload('download.tipa');
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode('测试.tipa'), $response->headers->get('Content-Disposition'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertSame($bytes, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $this->get($url)->assertGone()->assertContent('该链接已不可用');
        $this->get($second)->assertOk();
        $this->travel(1)->second();
        $this->get($unused)->assertGone()->assertContent('该链接已不可用');
        $this->assertDatabaseHas('tipa_links', ['token_hash' => hash('sha256', basename($unused)), 'used_at' => null]);
    }

    public function test_deleting_file_revokes_every_link_and_removes_bytes(): void
    {
        $this->login();
        $id = $this->upload();
        $url = $this->issue($id);
        $another = $this->issue($id);
        $path = DB::table('tipa_files')->value('path');
        Storage::disk('local')->assertExists($path);
        $this->deleteJson($this->endpoint().'/'.$id)->assertOk();
        $this->assertDatabaseCount('tipa_links', 0);
        $this->assertDatabaseCount('tipa_files', 0);
        Storage::disk('local')->assertMissing($path);
        $this->get($url)->assertGone()->assertContent('该链接已不可用');
        $this->get($another)->assertGone()->assertContent('该链接已不可用');
    }

    public function test_deleted_application_cannot_serve_a_live_link(): void
    {
        $this->login();
        $url = $this->issue($this->upload());
        $this->software->delete();
        $this->get($url)->assertGone()->assertContent('该链接已不可用');
    }
}
