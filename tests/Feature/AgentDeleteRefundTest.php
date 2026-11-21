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

class AgentDeleteRefundTest extends TestCase
{
    use RefreshDatabase;

    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();
        app(SystemAccessSynchronizer::class)->sync();
        $this->lockPath = storage_path('framework/testing/agent-delete-refund.lock');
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

    private function purchased(): array
    {
        $agent = $this->agent('xmq');
        $template = $this->activeCard($agent);
        $this->actingAs($agent, 'agent')->post('/agent/purchase', ['card_type_id' => $template->card_type_id, 'quantity' => 1])->assertSessionHasNoErrors();
        $card = Card::query()->latest('id')->first();
        $card->forceFill(['status' => 'active', 'user_status' => 'active', 'activated_at' => now()->subHours(23), 'expires_at' => now()->addHours(2)])->save();

        return [$agent, $card];
    }

    public function test_paid_card_shows_refund_entry_and_confirmation_then_refunds_actual_price_once(): void
    {
        [$agent,$card] = $this->purchased();
        $session = $this->createSession($card, 'a');
        $paid = AgentTransaction::query()->where('type', 'card_purchase')->sole()->metadata['unit_price_cents'];
        $balance = $agent->fresh()->agent_balance_cents;
        $card->cardType->forceFill(['default_agent_price_cents' => 90000])->save();
        $this->get('/agent/cards?keyword='.$card->code_ciphertext)->assertOk()->assertSee('删卡退款')->assertSee('激活未满24小时');
        $this->action($card, 'delete_card')->assertSessionHas('agent_delete_card')->assertSessionHasNoErrors();
        $this->get('/agent/cards')->assertOk()->assertSee('退回实际购卡金额')->assertSee(number_format($paid / 100, 2));
        $this->assertSame($balance, $agent->fresh()->agent_balance_cents);
        $this->from('/agent/cards')->post('/agent/cards/'.$card->id.'/action', ['action' => 'delete_card', 'confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame('revoked', $card->fresh()->status);
        $this->assertSame('logged_out', $session->fresh()->status);
        $this->assertSame($balance + $paid, $agent->fresh()->agent_balance_cents);
        $this->post('/agent/cards/'.$card->id.'/action', ['action' => 'delete_card', 'confirmed' => 1]);
        $this->assertSame(1, AgentTransaction::query()->where('type', 'card_refund')->count());
        $this->assertSame($balance + $paid, $agent->fresh()->agent_balance_cents);
    }

    public function test_window_rechecked_at_confirmation_and_expired_revoked_future_or_foreign_cards_are_blocked(): void
    {
        [$agent,$card] = $this->purchased();
        $at = CarbonImmutable::now();
        $balance = $agent->fresh()->agent_balance_cents;
        $card->forceFill(['activated_at' => $at->subHours(24)->addSecond()])->save();
        $this->action($card, 'delete_card')->assertSessionHasNoErrors();
        $this->travelTo($at->addSecond());
        $this->post('/agent/cards/'.$card->id.'/action', ['action' => 'delete_card', 'confirmed' => 1])->assertSessionHasErrors();
        $this->assertFalse($card->fresh()->agentDeleteEligible());
        $this->travelTo($at);
        foreach ([['activated_at' => $at->addSecond()], ['expires_at' => $at], ['revoked_at' => $at], ['user_status' => 'revoked']] as $change) {
            $card->refresh()->forceFill(array_merge(['activated_at' => $at->subHour(), 'expires_at' => $at->addHour(), 'revoked_at' => null, 'user_status' => 'active'], $change))->save();
            $this->assertFalse($card->fresh()->agentDeleteEligible());
            $this->post('/agent/cards/'.$card->id.'/action', ['action' => 'delete_card', 'confirmed' => 1])->assertSessionHasErrors();
        }
        $other = $this->agent('other');
        $this->actingAs($other, 'agent');
        $this->post('/agent/cards/'.$card->id.'/action', ['action' => 'delete_card', 'confirmed' => 1])->assertNotFound();
        $this->assertSame($balance, $agent->fresh()->agent_balance_cents);
        $this->assertSame(0, AgentTransaction::query()->where('type', 'card_refund')->count());
    }

    public function test_transferred_and_no_debit_cards_cannot_create_a_refund(): void
    {
        [$agent,$card] = $this->purchased();
        $transferred = $this->activeCard($agent, $card->cardType);
        $transferred->forceFill(['activated_at' => now()->subHour()])->save();
        $this->post('/agent/cards/'.$transferred->id.'/action', ['action' => 'delete_card', 'confirmed' => 1])->assertSessionHasErrors();
        $balance = $agent->fresh()->agent_balance_cents;
        AgentTransaction::query()->where('type', 'card_purchase')->delete();
        $this->post('/agent/cards/'.$card->id.'/action', ['action' => 'delete_card', 'confirmed' => 1])->assertSessionHasErrors();
        $this->assertSame('active', $card->fresh()->status);
        $this->assertSame($balance, $agent->fresh()->agent_balance_cents);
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
