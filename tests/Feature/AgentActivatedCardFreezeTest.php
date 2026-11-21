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
use App\Models\AuditLog;
use App\Models\Card;
use App\Models\CardType;
use App\Models\Role;
use App\Sessions\ClientSessionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AgentActivatedCardFreezeTest extends TestCase
{
    use RefreshDatabase;

    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();
        app(SystemAccessSynchronizer::class)->sync();
        $this->lockPath = storage_path('framework/testing/agent-activated-freeze.lock');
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

    public function test_owner_can_freeze_transferred_active_card_and_only_its_sessions_are_logged_out(): void
    {
        $agent = $this->agent();
        $card = $this->activeCard($agent);
        $otherCard = $this->activeCard($this->agent('another-agent'), $card->cardType);
        $ownSession = $this->createSession($card, 'a');
        $otherSession = $this->createSession($otherCard, 'b');
        $expiry = $card->expires_at;
        $type = $card->card_type_id;
        $at = now()->toIso8601String();
        $beforeBalances = Administrator::query()->pluck('agent_balance_cents', 'id')->all();

        $this->actingAs($agent, 'agent')->get('/agent/cards')
            ->assertOk()->assertSee('value="freeze"', false);
        $this->action($card, 'freeze')->assertRedirect('/agent/cards')->assertSessionHasNoErrors();

        $card->refresh();
        $this->assertTrue($card->card_is_frozen);
        $this->assertSame('frozen', $card->user_status);
        $this->assertSame($at, $card->frozen_at->toIso8601String());
        $this->assertSame($at, $card->user_frozen_at->toIso8601String());
        $this->assertTrue($expiry->eq($card->expires_at));
        $this->assertSame($type, $card->card_type_id);
        $this->assertFalse($card->is_timer);
        $this->assertNull($card->batch->created_by_administrator_id);
        $this->assertSame('logged_out', $ownSession->fresh()->status);
        $this->assertSame($at, $ownSession->fresh()->logged_out_at->toIso8601String());
        $this->assertSame('active', $otherSession->fresh()->status);
        $this->assertSame('5026', app(ClientSessionService::class)->heartbeat($card->application, str_repeat('a', 64))['code']);
        $this->assertSame($beforeBalances, Administrator::query()->pluck('agent_balance_cents', 'id')->all());
        $this->assertSame(0, AgentTransaction::query()->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'card.operation', 'target_id' => $card->public_id,
            'actor_user_id' => $agent->id, 'actor_role_snapshot' => 'agent',
        ]);
        $this->get('/agent/cards')->assertOk()->assertSee('value="unfreeze"', false);
    }

    public function test_repeated_freeze_keeps_first_time_and_thaw_after_old_expiry_restores_time_only_once(): void
    {
        $agent = $this->agent();
        $card = $this->activeCard($agent);
        $expiry = $card->expires_at;
        $at = CarbonImmutable::now();
        $session = $this->createSession($card, 'c');
        $this->actingAs($agent, 'agent');
        $this->action($card, 'freeze')->assertSessionHasNoErrors();
        $this->travelTo($at->addHours(2));
        $this->action($card, 'freeze')->assertSessionHasNoErrors();
        $this->assertTrue($card->fresh()->user_frozen_at->eq($at));
        $this->assertTrue($card->fresh()->frozen_at->eq($at));

        $this->travelTo($at->addDays(2));
        $this->action($card, 'unfreeze')->assertRedirect('/agent/cards')->assertSessionHasNoErrors();
        $card->refresh();
        $this->assertTrue($card->expires_at->eq($expiry->addDays(2)));
        $this->assertSame(12 * 3600, $card->timerRemainingSeconds());
        $this->assertSame('active', $card->status);
        $this->assertSame('active', $card->user_status);
        $this->assertFalse($card->card_is_frozen);
        $this->assertNull($card->frozen_at);
        $this->assertNull($card->user_frozen_at);
        $this->assertSame('logged_out', $session->fresh()->status);
        $thawedExpiry = $card->expires_at;
        $this->travelTo($at->addDays(3));
        $this->action($card, 'unfreeze')->assertSessionHasNoErrors();
        $this->assertTrue($card->fresh()->expires_at->eq($thawedExpiry));
        $this->assertSame(123456, $agent->fresh()->agent_balance_cents);
        $this->assertSame(0, AgentTransaction::query()->count());
    }

    public function test_legacy_administrator_freeze_uses_existing_software_freeze_time(): void
    {
        $agent = $this->agent();
        $card = $this->activeCard($agent);
        $frozenAt = CarbonImmutable::now()->subDays(3);
        $originalExpiry = $frozenAt->addHours(9)->addMinutes(4);
        $card->forceFill([
            'activated_at' => $frozenAt->subDay(), 'expires_at' => $originalExpiry,
            'card_is_frozen' => true, 'frozen_at' => $frozenAt,
            'user_status' => 'frozen', 'user_frozen_at' => $frozenAt,
        ])->save();
        $this->actingAs($agent, 'agent');
        $this->action($card, 'unfreeze')->assertSessionHasNoErrors();
        $card->refresh();
        $this->assertSame(9 * 3600 + 4 * 60, $card->timerRemainingSeconds());
        $this->assertTrue($card->expires_at->eq($originalExpiry->addDays(3)));
        $this->assertFalse($card->card_is_frozen);
        $this->assertSame('active', $card->user_status);
        $this->assertSame(123456, $agent->fresh()->agent_balance_cents);
    }

    public function test_another_agent_cannot_freeze_or_thaw_a_card_even_with_forged_owner_input(): void
    {
        $owner = $this->agent();
        $attacker = $this->agent('another-agent');
        $card = $this->activeCard($owner);
        $before = $card->getRawOriginal();
        $auditCount = AuditLog::query()->count();
        $this->actingAs($attacker, 'agent');
        foreach (['freeze', 'unfreeze'] as $action) {
            $this->post('/agent/cards/'.$card->id.'/action', [
                'action' => $action, 'owner_agent_id' => $attacker->id,
            ])->assertNotFound();
            $this->assertSame($before, $card->fresh()->getRawOriginal());
        }
        $this->assertSame($auditCount, AuditLog::query()->count());
        $this->assertSame(123456, $owner->fresh()->agent_balance_cents);
        $this->assertSame(123456, $attacker->fresh()->agent_balance_cents);
    }

    public function test_expired_before_freeze_and_revoked_cards_cannot_be_revived(): void
    {
        $agent = $this->agent();
        $expired = $this->activeCard($agent);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $revoked = $this->activeCard($agent, $expired->cardType);
        $revoked->forceFill([
            'status' => 'revoked', 'revoked_at' => now(), 'user_status' => 'revoked',
            'card_is_frozen' => true, 'frozen_at' => now()->subHour(),
        ])->save();
        $this->actingAs($agent, 'agent');
        $beforeExpired = $expired->fresh()->getRawOriginal();
        $this->action($expired, 'freeze')->assertSessionHasErrors('action');
        $this->assertSame($beforeExpired, $expired->fresh()->getRawOriginal());
        $beforeRevoked = $revoked->fresh()->getRawOriginal();
        foreach (['freeze', 'unfreeze'] as $action) {
            $this->action($revoked, $action)->assertSessionHasErrors('action');
            $this->assertSame($beforeRevoked, $revoked->fresh()->getRawOriginal());
        }
        $this->assertSame(123456, $agent->fresh()->agent_balance_cents);
        $this->assertSame(0, AgentTransaction::query()->count());
    }

    public function test_running_timer_receives_only_the_administrative_freeze_interval(): void
    {
        $agent = $this->agent();
        $card = $this->activeCard($agent);
        $card->forceFill(['is_timer' => true, 'expires_at' => now()->addHours(4)])->save();
        $at = CarbonImmutable::now();
        $this->actingAs($agent, 'agent');
        $this->action($card, 'freeze')->assertSessionHasNoErrors();
        $this->travelTo($at->addHours(3));
        $this->action($card, 'unfreeze')->assertSessionHasNoErrors();
        $card->refresh();
        $this->assertTrue($card->is_timer);
        $this->assertNull($card->timer_paused_at);
        $this->assertSame(4 * 3600, $card->timerRemainingSeconds());
        $this->assertTrue($card->expires_at->eq($at->addHours(7)));
        $this->assertSame(123456, $agent->fresh()->agent_balance_cents);
    }

    public function test_user_timer_pause_overlap_is_not_credited_twice_and_deadline_does_not_restart(): void
    {
        $agent = $this->agent();
        $unlimited = $this->activeCard($agent);
        $limited = $this->activeCard($agent, $unlimited->cardType);
        $at = CarbonImmutable::now();
        foreach ([$unlimited, $limited] as $card) {
            $card->forceFill([
                'is_timer' => true, 'expires_at' => $at->addHours(4),
                'timer_paused_at' => $at->subHours(2), 'timer_pause_count' => 2,
                'timer_pause_limit' => 5,
                'timer_pause_max_seconds' => $card->id === $limited->id ? 3 * 3600 : 0,
            ])->save();
        }
        $deadline = $limited->timerPauseDeadline();
        $this->actingAs($agent, 'agent');
        $this->action($unlimited, 'freeze')->assertSessionHasNoErrors();
        $this->action($limited, 'freeze')->assertSessionHasNoErrors();
        $this->travelTo($at->addHours(3));
        $this->action($unlimited, 'unfreeze')->assertSessionHasNoErrors();
        $this->action($limited, 'unfreeze')->assertSessionHasNoErrors();
        $unlimited->refresh();
        $limited->refresh();
        $this->assertSame(6 * 3600, $unlimited->timerRemainingSeconds());
        $this->assertSame(6 * 3600, $limited->timerRemainingSeconds());
        $this->assertTrue($unlimited->isTimerPaused());
        $this->assertFalse($limited->isTimerPaused());
        $this->assertTrue($unlimited->timer_paused_at->eq($at->subHours(2)));
        $this->assertTrue($limited->timer_paused_at->eq($at->subHours(2)));
        $this->assertTrue($deadline->eq($limited->timerPauseDeadline()));
        $this->assertTrue($unlimited->expires_at->eq($at->addHours(4)));
        $this->assertTrue($limited->expires_at->eq($at->addHours(6)));
        $this->assertSame(2, $limited->timer_pause_count);
        $this->assertSame(123456, $agent->fresh()->agent_balance_cents);
    }

    private function action(Card $card, string $action): TestResponse
    {
        return $this->from('/agent/cards')->post('/agent/cards/'.$card->id.'/action', ['action' => $action]);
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
