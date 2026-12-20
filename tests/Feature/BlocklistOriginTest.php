<?php

namespace Tests\Feature;

use App\Auth\SystemAccessSynchronizer;
use App\Install\InstallationManager;
use App\Models\Administrator;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\ClientSecuritySubjectState;
use App\Models\GlobalSecurityBlock;
use App\Models\Role;
use App\Security\BlocklistOriginResolver;
use App\Security\ClientAuthFailureMasker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BlocklistOriginTest extends TestCase
{
    use RefreshDatabase;

    private string $lockPath;

    private Application $software;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(1, 30));
        app(SystemAccessSynchronizer::class)->sync();
        $this->lockPath = storage_path('framework/testing/blocklist-origin.lock');
        @unlink($this->lockPath);
        config(['mybsphp.installed' => false, 'mybsphp.install_lock' => $this->lockPath]);
        app(InstallationManager::class)->writeLock(['admin_path' => 'private-console', 'app_name' => 'Test', 'secondary_password_enabled' => false]);
        $admin = Administrator::create(['username' => 'reason-admin', 'password' => 'test-secret', 'role' => 'super_admin', 'status' => 'active']);
        $admin->roles()->attach(Role::where('code', 'super_admin')->sole());
        $this->actingAs($admin, 'admin');
        $this->software = Application::create(['public_id' => (string) Str::ulid(), 'code' => '1002', 'name' => '测试软件', 'mode' => 'card_login', 'entitlement_kind' => 'duration', 'client_secret_hash' => 'test-only', 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        @unlink($this->lockPath);
        parent::tearDown();
    }

    private function block(string $device = 'DEVICE-A', string $code = 'C0', string $note = '套卡探测 CARD_EXPIRED 达到 3 次 / 120 秒'): GlobalSecurityBlock
    {
        return GlobalSecurityBlock::create(['subject_type' => 'device', 'subject_hash' => GlobalSecurityBlock::hashValue($device), 'subject_value' => $device, 'reason' => $code, 'note' => $note, 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    }

    private function hit(string $device = 'DEVICE-A', string $code = 'DEVICE_BLOCKED', array $extra = []): AuditLog
    {
        return AuditLog::create(['public_id' => (string) Str::ulid(), 'action' => 'client.blocklist_hit', 'target_type' => 'application', 'target_id' => $this->software->public_id, 'application_id' => $this->software->id, 'request_id' => (string) Str::ulid(), 'ip' => '203.0.113.8', 'before_data' => ['application' => ['name' => '测试软件'], 'device' => $device], 'after_data' => array_merge(['internal_code' => $code, 'internal_message' => '设备已进入安全封控。', 'public_message' => '卡密不存在', 'http_status' => 200], $extra), 'reason' => $code, 'result' => 'failed']);
    }

    public function test_legacy_log_displays_actual_block_reason_and_preserves_public_message_without_writing(): void
    {
        $this->block();
        $hit = $this->hit();
        $before = $hit->fresh()->getAttributes();
        $this->get('/private-console/system-logs/blocklist-requests')->assertOk()->assertSee('进入黑名单：套卡探测达到阈值')->assertSee('套卡探测 CARD_EXPIRED 达到 3 次 / 120 秒')->assertSee('原因码：C0')->assertSee('历史记录回查')->assertSee('本次拦截：设备已进入安全封控。')->assertSee('卡密不存在');
        $this->assertSame($before, $hit->fresh()->getAttributes());
    }

    public function test_new_hit_snapshots_reason_and_keeps_it_after_unblock_and_reblock(): void
    {
        $block = $this->block();
        $request = Request::create('/test', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.8']);
        $response = app(ClientAuthFailureMasker::class)->maskedCardFailure('DEVICE_BLOCKED', '设备已进入安全封控。', $request, $this->software, '', 'DEVICE-A');
        $this->assertSame(['code' => 'INVALID_CARD', 'message' => '卡密不存在', 'status' => 200, 'details' => null, 'masked' => true], $response);
        $log = AuditLog::where('action', 'client.blocklist_hit')->sole();
        $snapshot = data_get($log->after_data, 'blocklist_origin');
        $this->assertSame('C0', $snapshot['reason_code']);
        $this->assertSame('request_snapshot', $snapshot['provenance']);
        $block->delete();
        $this->block('DEVICE-A', 'QUICK_BLOCK', '后续人工操作');
        $this->get('/private-console/system-logs/blocklist-requests')->assertOk()->assertSee('进入黑名单：套卡探测达到阈值')->assertDontSee('进入黑名单：后台快速拉黑');
        $this->assertSame($snapshot, data_get($log->fresh()->after_data, 'blocklist_origin'));
    }

    public function test_missing_later_or_changed_block_is_not_presented_as_historical_fact(): void
    {
        $hit = $this->hit();
        $this->travel(1)->minutes();
        $this->block('DEVICE-A', 'CRC', '后来的封禁')->forceFill(['created_at' => now(), 'updated_at' => now()])->save();
        $this->get('/private-console/system-logs/blocklist-requests')->assertOk()->assertSee('原始封禁原因未留存')->assertDontSee('后来的封禁');
        $this->travelBack();
    }

    public function test_application_state_is_scoped_and_expired_states_are_not_reused(): void
    {
        $other = Application::create(['public_id' => (string) Str::ulid(), 'code' => '1003', 'name' => '其他软件', 'mode' => 'card_login', 'entitlement_kind' => 'duration', 'client_secret_hash' => 'test-only']);
        ClientSecuritySubjectState::create(['application_id' => $other->id, 'device_hash' => GlobalSecurityBlock::hashValue('DEVICE-A'), 'status' => 'blocked', 'reason_code' => 'IH', 'updated_at' => now()->subHour()]);
        $hit = $this->hit();
        $this->assertFalse(app(BlocklistOriginResolver::class)->forLogs(collect([$hit]))->get($hit->id)['found']);
        $state = ClientSecuritySubjectState::create(['application_id' => $this->software->id, 'device_hash' => GlobalSecurityBlock::hashValue('DEVICE-A'), 'status' => 'blocked', 'reason_code' => 'S0', 'blocked_until' => now()->addHour(), 'updated_at' => now()->subHour()]);
        $origin = app(BlocklistOriginResolver::class)->forLogs(collect([$hit]))->get($hit->id);
        $this->assertSame('S0', $origin['reason_code']);
        $state->forceFill(['blocked_until' => now()->subMinute()])->save();
        $this->assertFalse(app(BlocklistOriginResolver::class)->forLogs(collect([$hit]))->get($hit->id)['found']);
    }

    public function test_manual_notes_are_escaped_and_ip_hits_do_not_use_unrelated_device_reason(): void
    {
        $this->block('DEVICE-A', 'ADMIN_BLOCK', '人工备注 <script>alert(1)</script>');
        $hit = $this->hit();
        $this->get('/private-console/system-logs/blocklist-requests')->assertOk()->assertSee('后台手动拉黑')->assertSee('人工备注 &lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $ip = $this->hit('DEVICE-A', 'IP_BLOCKED');
        $this->assertFalse(app(BlocklistOriginResolver::class)->forLogs(collect([$ip]))->get($ip->id)['found']);
        GlobalSecurityBlock::create(['subject_type' => 'ip', 'subject_hash' => GlobalSecurityBlock::hashValue('203.0.113.8'), 'subject_value' => '203.0.113.8', 'reason' => 'QUICK_BLOCK', 'note' => '历史IP封禁备注', 'updated_at' => now()->subHour()]);
        $origin = app(BlocklistOriginResolver::class)->forLogs(collect([$ip]))->get($ip->id);
        $this->assertSame('global_ip', $origin['source']);
        $this->assertSame('QUICK_BLOCK', $origin['reason_code']);
    }

    public function test_unknown_snapshot_is_not_replaced_later_and_ordinary_failures_are_unchanged(): void
    {
        $request = Request::create('/test', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.8']);
        app(ClientAuthFailureMasker::class)->maskedCardFailure('DEVICE_BLOCKED', '设备已进入安全封控。', $request, $this->software, '', 'DEVICE-A');
        $log = AuditLog::where('action', 'client.blocklist_hit')->sole();
        $this->assertFalse(data_get($log->after_data, 'blocklist_origin.found'));
        $this->block();
        $origin = app(BlocklistOriginResolver::class)->forLogs(collect([$log]))->get($log->id);
        $this->assertFalse($origin['found']);
        $response = app(ClientAuthFailureMasker::class)->maskedCardFailure('CARD_EXPIRED', '卡已到期', $request, $this->software, '', 'DEVICE-A');
        $this->assertSame('卡密已到期', $response['message']);
        $failure = AuditLog::where('action', 'client.auth_failure_masked')->sole();
        $this->assertArrayNotHasKey('blocklist_origin', $failure->after_data);
    }

    public function test_page_resolution_is_batched_not_one_query_per_row(): void
    {
        $this->block();
        $logs = collect();
        foreach (range(1, 30) as $i) {
            $logs->push($this->hit());
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $origins = app(BlocklistOriginResolver::class)->forLogs($logs);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(30,$origins);
        $this->assertLessThanOrEqual(2,count($queries));
    }
}
