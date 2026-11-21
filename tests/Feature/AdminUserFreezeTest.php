<?php

namespace Tests\Feature;

use App\Applications\ApplicationCredentialService;
use App\Auth\SystemAccessSynchronizer;
use App\Cards\CardGenerationService;
use App\Install\InstallationManager;
use App\Models\Administrator;
use App\Models\AgentTransaction;
use App\Models\Application;
use App\Models\ApplicationClientSession;
use App\Models\Card;
use App\Models\CardType;
use App\Models\Role;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AdminUserFreezeTest extends TestCase
{
    use RefreshDatabase;

    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();
        app(SystemAccessSynchronizer::class)->sync();
        $this->lockPath = storage_path('framework/testing/admin-detail-freeze.lock');
        @unlink($this->lockPath);
        config(['mybsphp.install_lock' => $this->lockPath]);
        app(InstallationManager::class)->writeLock([
            'admin_path' => 'private-console',
            'app_name' => 'Agent Activated Freeze Tests',
            'secondary_password_enabled' => false,
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00', 'Asia/Shanghai'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        @unlink($this->lockPath);
        parent::tearDown();
    }

    private function administrator(): Administrator
    {
        $admin = Administrator::query()->create(['username' => 'freeze-admin', 'password' => 'test-secret', 'role' => 'super_admin', 'status' => 'active']);
        $admin->roles()->attach(Role::query()->where('code', 'super_admin')->sole());
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function action(Card $card, string $action): TestResponse
    {
        return $this->from('/private-console/applications/'.$card->application->public_id.'/users')->post(
            '/private-console/applications/'.$card->application->public_id.'/card-users/'.$card->id.'/freeze',
            ['action' => $action, 'expires_at' => '2099-01-01 00:00:00', 'bound_device' => 'SHOULD-NOT-SAVE'],
        );
    }

    public function test_details_freeze_retains_remaining_time_and_logs_out_only_target_then_thaws_once(): void
    {
        $owner = $this->agent();
        $card = $this->activeCard($owner);
        $other = $this->activeCard($owner, $card->cardType);
        $admin = $this->administrator();
        $session = $this->createSession($card, 'a');
        $otherSession = $this->createSession($other, 'b');
        $expiry = $card->expires_at;
        $at = CarbonImmutable::now();
        $balance = $owner->agent_balance_cents;
        $this->get('/private-console/applications/'.$card->application->public_id.'/users')->assertOk()->assertSee('data-freeze-action=', false)->assertSee('data-freeze-enabled="1"', false);
        $this->action($card, 'freeze')->assertSessionHasNoErrors();
        $card->refresh();
        $this->assertTrue($card->card_is_frozen);
        $this->assertSame('frozen', $card->user_status);
        $this->assertTrue($card->expires_at->eq($expiry));
        $this->assertTrue($card->user_frozen_at->eq($at));
        $this->assertNull($card->bound_device_ciphertext);
        $this->assertSame('logged_out', $session->fresh()->status);
        $this->assertSame('active', $otherSession->fresh()->status);
        $this->travelTo($at->addDays(2));
        $this->action($card, 'freeze')->assertSessionHasNoErrors();
        $this->assertTrue($card->fresh()->user_frozen_at->eq($at));
        $this->get('/private-console/applications/'.$card->application->public_id.'/users')->assertOk()->assertSee('冻结保时')->assertSee('data-freeze-remaining="43200"', false);
        $this->action($card, 'unfreeze')->assertSessionHasNoErrors();
        $card->refresh();
        $this->assertFalse($card->card_is_frozen);
        $this->assertNull($card->user_frozen_at);
        $this->assertSame(43200, $card->timerRemainingSeconds());
        $this->assertTrue($card->expires_at->eq($expiry->addDays(2)));
        $result = $card->expires_at;
        $this->action($card, 'unfreeze')->assertSessionHasNoErrors();
        $this->assertTrue($card->fresh()->expires_at->eq($result));
        $this->assertSame($balance, $owner->fresh()->agent_balance_cents);
        $this->assertSame($owner->id, $card->owner_agent_id);
        $this->assertSame(0, AgentTransaction::query()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.user_freeze', 'actor_user_id' => $admin->id, 'target_id' => $card->public_id]);
    }

    public function test_admin_pause_overlap_is_counted_once_and_original_finite_pause_deadline_is_kept(): void
    {
        $owner = $this->agent();
        $card = $this->activeCard($owner);
        $this->administrator();
        $at = CarbonImmutable::now();
        $card->forceFill(['is_timer' => true, 'timer_paused_at' => $at->subHours(2), 'timer_pause_max_seconds' => 10800, 'timer_pause_limit' => 5, 'timer_pause_count' => 2, 'expires_at' => $at->addHours(4)])->save();
        $deadline = $card->timerPauseDeadline();
        $this->action($card, 'freeze')->assertSessionHasNoErrors();
        $this->travelTo($at->addHours(3));
        $this->action($card, 'unfreeze')->assertSessionHasNoErrors();
        $card->refresh();
        $this->assertSame(21600, $card->timerRemainingSeconds());
        $this->assertTrue($deadline->eq($card->timerPauseDeadline()));
        $this->assertTrue($card->timer_paused_at->eq($at->subHours(2)));
        $this->assertSame(2, $card->timer_pause_count);
    }

    public function test_invalid_scope_role_expired_revoked_and_unactivated_cards_cannot_freeze(): void
    {
        $owner = $this->agent();
        $card = $this->activeCard($owner);
        $this->actingAs($owner, 'agent');
        $this->action($card, 'freeze')->assertRedirect('/private-console');
        $this->administrator();
        $app = $card->application;
        $otherApp = $app->replicate();
        $otherApp->forceFill(['public_id' => (string) Str::ulid(), 'code' => '4902', 'gateway_token' => bin2hex(random_bytes(16))])->save();
        $this->post('/private-console/applications/'.$otherApp->public_id.'/card-users/'.$card->id.'/freeze', ['action' => 'freeze'])->assertNotFound();
        foreach ([['expires_at' => now()->subSecond()], ['revoked_at' => now()], ['status' => 'consumed'], ['user_status' => 'revoked']] as $change) {
            $card->refresh()->forceFill(array_merge(['status' => 'active', 'user_status' => 'active', 'expires_at' => now()->addHour(), 'revoked_at' => null], $change))->save();
            $this->action($card, 'freeze')->assertSessionHasErrors();
            $this->assertFalse($card->fresh()->card_is_frozen);
        }
        $card->refresh()->forceFill(['activated_at' => null])->save();
        $this->action($card, 'freeze')->assertNotFound();
    }

    public function test_existing_bulk_and_maintenance_routes_also_preserve_time(): void
    {
        $owner = $this->agent();
        $card = $this->activeCard($owner);
        $this->administrator();
        $at = CarbonImmutable::now();
        $start = $card->expires_at;
        $url = '/private-console/applications/'.$card->application->public_id.'/users/bulk-action';
        $this->post($url, ['user_ids' => [$card->id], 'action' => 'freeze'])->assertSessionHasNoErrors();
        $this->travelTo($at->addHour());
        $this->post($url, ['user_ids' => [$card->id], 'action' => 'unfreeze'])->assertSessionHasNoErrors();
        $this->assertTrue($card->fresh()->expires_at->eq($start->addHour()));
        $payload = ['selection_mode' => 'ids', 'id_list' => (string) $card->id, 'application_id' => $card->application_id, 'scope' => 'all', 'confirmed' => 1, 'action' => 'freeze'];
        $this->post('/private-console/application-users/maintenance', $payload)->assertSessionHasNoErrors();
        $this->travelTo($at->addHours(3));
        $payload['action'] = 'unfreeze';
        $this->post('/private-console/application-users/maintenance', $payload)->assertSessionHasNoErrors();
        $this->assertTrue($card->fresh()->expires_at->eq($start->addHours(3)));
    }

    public function test_legacy_frozen_card_retains_original_anchor_and_refunded_card_cannot_be_revived(): void
    {
        $owner = $this->agent();
        $card = $this->activeCard($owner);
        $this->administrator();
        $at = CarbonImmutable::now();
        $card->forceFill(['user_status' => 'frozen', 'user_frozen_at' => $at->subHours(3), 'card_is_frozen' => false])->save();
        $this->action($card, 'freeze')->assertSessionHasNoErrors();
        $this->assertTrue($card->fresh()->user_frozen_at->eq($at->subHours(3)));
        $this->action($card, 'unfreeze')->assertSessionHasNoErrors();
        $this->assertSame(15 * 3600, $card->fresh()->timerRemainingSeconds());
        $card->refresh()->forceFill(['status' => 'expired', 'expires_at' => $at, 'user_status' => 'active', 'card_is_frozen' => false])->save();
        $this->action($card, 'freeze')->assertSessionHasErrors();
        $this->action($card, 'unfreeze')->assertSessionHasNoErrors();
        $this->assertTrue($card->fresh()->expires_at->eq($at));
        $this->assertSame('expired', $card->fresh()->status);
    }

    public function test_logged_in_administrator_without_permission_cannot_use_freeze_endpoint(): void
    {
        $owner = $this->agent();
        $card = $this->activeCard($owner);
        $restricted = Administrator::query()->create(['username' => 'no-freeze-permission', 'password' => 'test', 'role' => 'admin', 'status' => 'active']);
        $this->actingAs($restricted, 'admin');
        $this->action($card, 'freeze')->assertForbidden();
        $this->assertFalse($card->fresh()->card_is_frozen);
    }

    private function agent(string $username = 'freeze-owner'): Administrator
    {
        $agent = Administrator::query()->create([
            'username' => $username, 'password' => 'test-agent-password', 'role' => 'agent',
            'status' => 'active', 'agent_balance_cents' => 123456, 'agent_level' => 1,
        ]);
        $agent->roles()->attach(Role::query()->where('code', 'agent')->sole());

        return $agent;
    }

    private function activeCard(Administrator $owner, ?CardType $type = null): Card
    {
        if ($type === null) {
            $credentials = app(ApplicationCredentialService::class)->generate();
            $application = Application::query()->create([
                'public_id' => (string) Str::ulid(), 'code' => '4901', 'name' => '冻结验收软件',
                'mode' => 'card_login', 'entitlement_kind' => 'duration', 'status' => 'active',
                'payload_mode' => 'constant', 'payload_value_ciphertext' => 'freeze-test',
                'client_secret_hash' => hash('sha256', $credentials['communication_key_ciphertext']),
                'bind_device_enabled' => true, 'max_bound_devices' => 1, 'max_concurrent_sessions' => 1,
                ...$credentials,
            ]);
            $type = CardType::query()->create([
                'public_id' => (string) Str::ulid(), 'application_id' => $application->id,
                'name' => '周卡', 'code' => 'freeze7', 'purpose' => 'login_credential',
                'benefit_kind' => 'duration', 'duration_seconds' => 7 * 86400,
                'duration_value' => 7, 'duration_unit' => 'day',
                'face_price_cents' => 60000, 'default_agent_price_cents' => 60000,
                'renewal_price_cents' => 42000, 'code_prefix' => 'FT', 'code_length' => 20,
                'secret_length' => 0, 'status' => 'active', 'max_activations' => 1,
            ]);
        }
        $generated = app(CardGenerationService::class)->generate($type, 1, null, '管理员移交测试', 'normal', null, $owner->id);
        $card = $generated['batch']->cards()->sole();
        $card->forceFill([
            'status' => 'active', 'user_status' => 'active', 'issued_at' => now()->subDays(3),
            'activated_at' => now()->subDays(2), 'expires_at' => now()->addHours(12),
        ])->save();

        return $card->fresh();
    }

    private function createSession(Card $card, string $character): ApplicationClientSession
    {
        return ApplicationClientSession::query()->create([
            'public_id' => (string) Str::ulid(), 'application_id' => $card->application_id,
            'card_id' => $card->id, 'auth_mode' => 'card', 'token_hash' => hash('sha256', str_repeat($character, 64)),
            'status' => 'active', 'last_heartbeat_at' => now(),
        ]);
    }
}
