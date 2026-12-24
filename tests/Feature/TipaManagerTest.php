<?php

namespace Tests\Feature;

use App\Auth\AgentSupportSession;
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

    private function package(string $entry = 'Payload/Demo.app/Info.plist', string $plist = '<plist/>'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tipa');
        try {
            $zip = new \ZipArchive;
            $zip->open($path, \ZipArchive::OVERWRITE);
            $zip->addFromString($entry, $plist);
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

    public function test_guest_retry_window_crosses_initial_expiry_and_ends_at_exact_thirty_seconds(): void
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
        $this->get($url, ['Range' => 'bytes=999999999-'])->assertStatus(416);
        $this->get($url, ['Sec-Purpose' => 'prefetch'])->assertNoContent();
        $this->travel(3599)->seconds();
        $response = $this->get($url)->assertOk()->assertDownload('download.tipa');
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode('测试.tipa'), $response->headers->get('Content-Disposition'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertSame($bytes, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $started = DB::table('tipa_links')->where('token_hash', hash('sha256', basename($url)))->first();
        $this->assertSame(now()->toDateTimeString(), $started->used_at);
        $this->assertSame(now()->addSeconds(30)->toDateTimeString(), $started->expires_at);
        $this->get($url)->assertOk();
        $this->get($second)->assertOk();
        $this->travel(1)->second();
        $this->get($unused)->assertGone()->assertContent('该链接已不可用');
        $this->assertDatabaseHas('tipa_links', ['token_hash' => hash('sha256', basename($unused)), 'used_at' => null]);
        $this->get($url)->assertOk();
        $this->travel(28)->seconds();
        $this->get($url)->assertOk();
        $retry = DB::table('tipa_links')->where('token_hash', hash('sha256', basename($url)))->first();
        $this->assertSame($started->used_at, $retry->used_at);
        $this->assertSame($started->expires_at, $retry->expires_at);
        $this->travel(1)->second();
        $this->get($url)->assertGone()->assertContent('该链接已不可用');
        $this->get($second)->assertGone()->assertContent('该链接已不可用');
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
        $this->get($url)->assertOk();
        $this->software->delete();
        $this->get($url)->assertGone()->assertContent('该链接已不可用');
    }

    public function test_non_download_probes_neither_start_nor_extend_retry_window(): void
    {
        $this->freezeSecond();
        $this->login();
        $url = $this->issue($this->upload());
        $hash = hash('sha256', basename($url));
        $unused = DB::table('tipa_links')->where('token_hash', $hash)->first();
        $this->call('HEAD', $url)->assertStatus(405);
        $this->get($url, ['Range' => 'bytes=999999999-'])->assertStatus(416);
        $this->get($url, ['Purpose' => 'prefetch'])->assertNoContent();
        $this->assertDatabaseHas('tipa_links', ['token_hash' => $hash, 'used_at' => null, 'expires_at' => $unused->expires_at]);
        $this->get($url)->assertOk();
        $started = DB::table('tipa_links')->where('token_hash', $hash)->first();
        $this->travel(20)->seconds();
        $this->call('HEAD', $url)->assertStatus(405);
        $this->get($url, ['Range' => 'bytes=999999999-'])->assertStatus(416);
        $this->get($url, ['Sec-Purpose' => 'prefetch'])->assertNoContent();
        $this->assertDatabaseHas('tipa_links', ['token_hash' => $hash, 'used_at' => $started->used_at, 'expires_at' => $started->expires_at]);
        $this->travel(10)->seconds();
        $this->get($url)->assertGone();
    }

    public function test_valid_ranges_serve_exact_bytes_and_share_the_fixed_retry_deadline(): void
    {
        $this->freezeSecond();
        $this->login();
        $bytes = $this->package();
        $url = $this->issue($this->upload($bytes));
        $hash = hash('sha256', basename($url));
        foreach (['bytes=0-9' => substr($bytes, 0, 10), 'bytes=10-' => substr($bytes, 10), 'bytes=-10' => substr($bytes, -10)] as $range => $expected) {
            $response = $this->get($url, ['Range' => $range])->assertStatus(206)
                ->assertHeader('Accept-Ranges', 'bytes')->assertHeader('Content-Length', (string) strlen($expected));
            ob_start();
            $response->baseResponse->sendContent();
            $this->assertSame($expected, ob_get_clean());
        }
        $this->get($url, ['Range' => 'bytes=999999999-', 'If-Range' => '"old-download"'])->assertOk();
        $started = DB::table('tipa_links')->where('token_hash', $hash)->first();
        $this->assertNotNull($started->used_at);
        $this->assertSame(now()->addSeconds(30)->toDateTimeString(), $started->expires_at);
        $this->travel(29)->seconds();
        $this->get($url, ['Range' => 'bytes=10-19'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 10-19/'.strlen($bytes));
        $this->assertDatabaseHas('tipa_links', ['token_hash' => $hash, 'used_at' => $started->used_at, 'expires_at' => $started->expires_at]);
        $this->travel(1)->second();
        $this->get($url, ['Range' => 'bytes=0-'])->assertGone();
        $this->get($url)->assertGone();
    }

    public function test_retries_do_not_slide_the_deadline_and_zero_second_retries_are_allowed(): void
    {
        $this->freezeSecond();
        $this->login();
        $url = $this->issue($this->upload());
        $hash = hash('sha256', basename($url));
        $this->get($url)->assertOk();
        $first = DB::table('tipa_links')->where('token_hash', $hash)->first();
        $this->get($url)->assertOk();
        $this->travel(10)->seconds();
        $this->get($url)->assertOk();
        $this->travel(19)->seconds();
        $this->get($url)->assertOk();
        $this->assertDatabaseHas('tipa_links', ['token_hash' => $hash, 'used_at' => $first->used_at, 'expires_at' => $first->expires_at]);
        $this->travel(1)->second();
        $this->get($url)->assertGone();
        $this->travel(1)->second();
        $this->get($url)->assertGone();
    }

    public function test_another_first_get_winning_the_atomic_claim_does_not_reset_its_window(): void
    {
        $this->freezeSecond();
        $this->login();
        $url = $this->issue($this->upload());
        $hash = hash('sha256', basename($url));
        $firstAt = now()->toDateTimeString();
        $deadline = now()->addSeconds(30)->toDateTimeString();
        $interleaved = false;
        DB::listen(function ($query) use (&$interleaved, $hash, $firstAt, $deadline): void {
            if (! $interleaved && str_contains(strtolower($query->sql), 'select')
                && str_contains($query->sql, 'tipa_links') && str_contains(strtolower($query->sql), 'join')) {
                $interleaved = true;
                // Deterministic interleaving: another request claims after our
                // initial SELECT but before our conditional first-claim UPDATE.
                DB::table('tipa_links')->where('token_hash', $hash)->update(['used_at' => $firstAt, 'expires_at' => $deadline]);
                $this->travel(20)->seconds();
            }
        });
        $this->get($url)->assertOk();
        $this->assertTrue($interleaved);
        $this->assertDatabaseHas('tipa_links', ['token_hash' => $hash, 'used_at' => $firstAt, 'expires_at' => $deadline]);
        $this->travel(10)->seconds();
        $this->get($url)->assertGone();
    }

    public function test_issuing_another_link_keeps_an_active_window_past_its_original_deadline(): void
    {
        $this->freezeSecond();
        $this->login();
        $id = $this->upload();
        $url = $this->issue($id);
        $this->travel(3599)->seconds();
        $this->get($url)->assertOk();
        $first = DB::table('tipa_links')->where('token_hash', hash('sha256', basename($url)))->first();
        $this->travel(1)->second();
        $another = $this->issue($id); // issuer cleanup must not delete the active window
        $this->get($url)->assertOk();
        $this->assertDatabaseHas('tipa_links', ['token_hash' => hash('sha256', basename($url)), 'used_at' => $first->used_at, 'expires_at' => $first->expires_at]);
        $this->travel(29)->seconds();
        $this->get($url)->assertGone();
        $this->get($another)->assertOk();
    }

    public function test_old_used_link_is_not_reopened_by_its_future_original_expiry(): void
    {
        $this->freezeSecond();
        $this->login();
        $url = $this->issue($this->upload());
        DB::table('tipa_links')->where('token_hash', hash('sha256', basename($url)))
            ->update(['used_at' => now()->subSeconds(30)]);
        $this->get($url)->assertGone();
    }

    public function test_missing_file_does_not_start_a_window_and_deleted_file_revokes_it(): void
    {
        $this->freezeSecond();
        $this->login();
        $id = $this->upload();
        $url = $this->issue($id);
        $file = DB::table('tipa_files')->where('public_id', $id)->first();
        $bytes = Storage::disk('local')->get($file->path);
        Storage::disk('local')->delete($file->path);
        $this->get($url)->assertGone();
        $this->assertDatabaseHas('tipa_links', ['token_hash' => hash('sha256', basename($url)), 'used_at' => null]);
        Storage::disk('local')->put($file->path, $bytes);
        $this->get($url)->assertOk();
        $this->deleteJson($this->endpoint().'/'.$id)->assertOk();
        $this->get($url)->assertGone();
    }

    private function distributor(bool $all = false): Administrator
    {
        $agent = Administrator::query()->create([
            'username' => 'agent-'.Str::random(6), 'password' => 'fixture', 'role' => 'agent',
            'status' => 'active', 'agent_all_applications' => $all,
        ]);
        $agent->roles()->attach(Role::query()->where('code', 'agent')->sole());
        $agent->agentApplications()->sync([$this->software->id]);

        return $agent;
    }

    public function test_agent_can_share_each_authorized_version_but_not_manage_files(): void
    {
        $this->get('/agent/tipa')->assertRedirect('/agent/login');
        $this->login();
        $older = $this->upload();
        $newer = $this->upload();
        $agent = $this->distributor();
        $this->actingAs($agent, 'agent');
        $page = $this->get('/agent/tipa')->assertOk()->assertSee('TIPA 下载')->viewData('tipa');
        $this->assertSame([$newer, $older], collect($page['rows'])->pluck('id')->all());
        $this->assertCount(1, $page['apps']);
        $this->assertArrayNotHasKey('path', $page['rows'][0]);
        $url = $this->postJson($page['rows'][1]['issue'])->assertCreated()->json('url');
        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $agent->id, 'actor_role_snapshot' => 'agent',
            'action' => 'agent.tipa_link_created', 'target_id' => $older,
        ]);
        $this->assertDatabaseHas('tipa_links', [
            'token_hash' => hash('sha256', basename($url)),
            'tipa_file_id' => DB::table('tipa_files')->where('public_id', $older)->value('id'),
        ]);
        $another = $this->postJson($page['rows'][0]['issue'])->assertCreated()->json('url');
        auth('admin')->logout();
        $this->post($this->endpoint())->assertRedirect('/admin');
        $this->delete($this->endpoint().'/'.$older)->assertRedirect('/admin');
        auth('agent')->logout();
        $this->get($url)->assertOk();
        $this->get($url)->assertOk();
        $this->travel(30)->seconds();
        $this->get($url)->assertGone()->assertContent('该链接已不可用');
        $this->travel(1)->hour();
        $this->get($another)->assertGone()->assertContent('该链接已不可用');
    }

    public function test_agent_rechecks_scope_on_every_request_and_versions_are_paginated(): void
    {
        $this->login();
        $id = $this->upload();
        $other = $this->software('1003');
        $otherId = $this->postJson($this->endpoint($other), [
            'file' => UploadedFile::fake()->createWithContent('private.tipa', $this->package()),
        ])->assertCreated()->json('public_id');
        $agent = $this->distributor();
        $this->actingAs($agent, 'agent');
        $issue = '/agent/tipa/'.$this->software->public_id.'/'.$id.'/links';
        $otherUrl = '/agent/tipa/'.$other->public_id.'/'.$otherId.'/links';
        $this->get('/agent/tipa')->assertOk()->assertDontSee('private.tipa')->assertDontSee($other->public_id);
        $this->get('/agent/tipa?software='.$other->public_id)->assertNotFound();
        $this->postJson($otherUrl)->assertNotFound();
        $this->postJson('/agent/tipa/'.$this->software->public_id.'/'.$otherId.'/links')->assertNotFound();
        $agent->agentApplications()->detach();
        $this->postJson($issue)->assertNotFound();
        $this->assertCount(0, $this->get('/agent/tipa')->viewData('tipa')['apps']);
        $agent->forceFill(['agent_all_applications' => true])->save();
        $this->get('/agent/tipa?software='.$other->public_id)->assertOk()->assertSee('private.tipa');
        $other->forceFill(['status' => 'disabled'])->save();
        $this->postJson($otherUrl)->assertNotFound();
        $this->assertDatabaseCount('tipa_links', 0);
        for ($n = 0; $n < 20; $n++) {
            DB::table('tipa_files')->insert([
                'application_id' => $this->software->id, 'public_id' => (string) Str::ulid(),
                'original_name' => 'v'.$n.'.tipa', 'path' => 'demo'.$n, 'size' => 1, 'created_at' => now(),
            ]);
        }
        $second = $this->get('/agent/tipa?software='.$this->software->public_id.'&page=2')->assertOk()->viewData('tipa');
        $this->assertSame(21, $second['total']);
        $this->assertSame($id, $second['rows'][0]['id']);
    }

    public function test_read_only_admin_support_cannot_issue_agent_links(): void
    {
        $this->login();
        $id = $this->upload();
        $agent = $this->distributor();
        $this->withSession([AgentSupportSession::KEY => [
            'actor_id' => auth('admin')->id(), 'agent_id' => $agent->id, 'expires' => now()->addMinutes(5)->timestamp,
        ]]);
        $page = $this->get('/agent/tipa')->assertOk()->viewData('tipa');
        $this->assertTrue($page['readOnly']);
        $this->assertNull($page['rows'][0]['issue']);
        $this->postJson('/agent/tipa/'.$this->software->public_id.'/'.$id.'/links')->assertForbidden();
        $this->assertDatabaseCount('tipa_links', 0);
    }

    public function test_existing_files_report_embedded_release_in_both_lists_without_exposing_storage(): void
    {
        $this->login();
        $id = $this->upload($this->package(plist: '<plist><dict><key>CFBundleShortVersionString</key><string>1.0.8</string>'
            .'<key>CFBundleVersion</key><string>9</string></dict></plist>'));
        DB::table('tipa_files')->where('public_id', $id)->update(['original_name' => 'other-v7.1-b44.tipa']);
        $this->upload();
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('rows.0.release', null)
            ->assertJsonPath('rows.1.release.version', '1.0.8')->assertJsonPath('rows.1.release.build', '9')
            ->assertJsonMissingPath('rows.1.path');
        $this->actingAs($this->distributor(), 'agent');
        $rows = $this->get('/agent/tipa')->assertOk()->viewData('tipa')['rows'];
        $this->assertSame(['version' => '1.0.8', 'build' => '9'], $rows[1]['release']);
        $this->assertNull($rows[0]['release']);
        $this->assertArrayNotHasKey('path', $rows[1]);
        $this->assertDatabaseCount('tipa_links', 0);
    }
}
