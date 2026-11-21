<?php

namespace Tests\Feature;

use App\Applications\ApplicationCredentialService;
use App\Auth\SystemAccessSynchronizer;
use App\Cards\CardCredentialHasher;
use App\Install\InstallationManager;
use App\Models\Administrator;
use App\Models\AgentTransaction;
use App\Models\Application;
use App\Models\Card;
use App\Models\CardBatch;
use App\Models\CardType;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentPortalTest extends TestCase
{
    use RefreshDatabase;

    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();
        app(SystemAccessSynchronizer::class)->sync();
        $this->lockPath = storage_path('framework/testing/agent-portal.lock');
        @unlink($this->lockPath);
        config(['mybsphp.install_lock' => $this->lockPath]);
        app(InstallationManager::class)->writeLock([
            'admin_path' => 'private-console',
            'app_name' => 'MyBsPHP2 Agent',
            'secondary_password_enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->lockPath);
        parent::tearDown();
    }

    public function test_agent_entry_uses_extensionless_login_and_only_agent_accounts_can_login(): void
    {
        $agent = $this->agent();

        $this->get('/agent/login')
            ->assertOk()
            ->assertSee('代理商管理平台登录')
            ->assertSee('请输入代理账号信息')
            ->assertDontSee('图形验证码')
            ->assertDontSee('简体中文')
            ->assertDontSee('name="captcha"', false)
            ->assertDontSee('name="language"', false)
            ->assertSee('/assets/css/agent.css', false)
            ->assertSee('/agent/login"', false)
            ->assertDontSee('/agent/index.php"', false);

        $this->post('/agent/login', [
            'username' => $agent->username,
            'password' => 'agent-secret',
        ])->assertRedirect('/agent/dashboard');

        $this->get('/agent/dashboard')
            ->assertOk()
            ->assertSee('代理公告')
            ->assertSee('账户余额')
            ->assertSee('余额制卡')
            ->assertDontSee('我的用户管理')
            ->assertDontSee('我的代理')
            ->assertDontSee('库存制卡')
            ->assertDontSee('批量删除')
            ->assertDontSee('批量冻结')
            ->assertDontSee('批量解冻')
            ->assertDontSee('解除用户绑定')
            ->assertDontSee('代理工具')
            ->assertDontSee('批量查询')
            ->assertSee('卡密查询')
            ->assertSee($agent->username.'(1星)');

        $this->post('/agent/logout')->assertRedirect('/agent/login');
    }

    public function test_legacy_agent_php_entry_redirects_to_extensionless_login(): void
    {
        $this->get('/agent/index.php')->assertRedirect('/agent/login');
        $this->post('/agent/index.php', [
            'username' => 'legacy-agent',
            'password' => 'legacy-password',
        ])->assertStatus(307)->assertRedirect('/agent/login');

        $this->assertFileExists(public_path('agent/index.php'));
        $shim = (string) file_get_contents(public_path('agent/index.php'));
        $this->assertStringContainsString("'/login'", $shim);
        $this->assertStringContainsString('307', $shim);
    }

    public function test_agent_can_purchase_manage_issue_and_unbind_only_owned_cards(): void
    {
        $agent = $this->agent(10000);
        $administrator = Administrator::query()->create([
            'username' => 'admin-audit',
            'password' => 'admin-secret',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
        $administrator->roles()->attach(Role::query()->where('code', 'super_admin')->sole());
        $agent->forceFill(['agent_discount_basis_points' => 8800])->save();
        [$application, $cardType] = $this->applicationAndType();
        $blockedType = $cardType->replicate();
        $blockedType->forceFill([
            'public_id' => (string) Str::ulid(),
            'name' => '90天卡',
            'code' => 'agent90',
        ])->save();
        $agent->forceFill(['agent_all_applications' => false])->save();
        $agent->agentApplications()->sync([$application->getKey()]);
        $agent->agentCardTypes()->sync([$cardType->getKey()]);
        // Reproduce a browser that is signed in to both portals. Agent actions
        // must still be attributed to the agent rather than the admin guard.
        $this->actingAs($administrator, 'admin');
        $this->actingAs($agent, 'agent');

        $this->get('/agent/purchase')
            ->assertOk()
            ->assertSee('余额购卡')
            ->assertSee('系统会自动计算当前代理价格')
            ->assertSee('测试软件 &gt; 30天卡，价格4.40元', false)
            ->assertDontSee('存到库存卡')
            ->assertDontSee('90天卡');

        $this->post('/agent/purchase', [
            'card_type_id' => $blockedType->getKey(),
            'quantity' => 1,
        ])->assertNotFound();

        $this->post('/agent/purchase', [
            'card_type_id' => $cardType->getKey(),
            'quantity' => 2,
            'note' => '代理验收制卡',
        ])->assertRedirect('/agent/purchase');

        $agent->refresh();
        $this->assertSame(9120, $agent->agent_balance_cents);
        $this->assertDatabaseHas('agent_transactions', [
            'agent_id' => $agent->getKey(),
            'type' => 'card_purchase',
            'amount_cents' => -880,
            'balance_after_cents' => 9120,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'agent.cards_purchased',
            'actor_user_id' => $agent->getKey(),
            'actor_role_snapshot' => 'agent',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'agent.cards_purchased',
            'actor_user_id' => $administrator->getKey(),
        ]);
        $this->get('/private-console/system-logs/card-making')
            ->assertOk()
            ->assertSee($agent->username)
            ->assertSee('代理制卡成功，软件 测试软件，卡类 30天卡，代理UID:'.$agent->getKey().'，2张')
            ->assertDontSee('代理制卡成功，软件 测试软件，卡类 30天卡，代理UID:'.$administrator->getKey().'，2张');
        $ownedCards = Card::query()->whereHas('batch', fn ($query) => $query->where('created_by_administrator_id', $agent->getKey()))->get();
        $this->assertCount(2, $ownedCards);
        $this->assertTrue($ownedCards->every(fn (Card $card): bool => $card->status === 'issued'));
        $purchaseTransaction = AgentTransaction::query()->where('type', 'card_purchase')->sole();
        $this->assertEqualsCanonicalizing(
            $ownedCards->pluck('code_ciphertext')->all(),
            $purchaseTransaction->metadata['card_codes'],
        );
        $purchaseTransaction->forceFill([
            'metadata' => collect($purchaseTransaction->metadata)->except('card_codes')->all(),
        ])->save();

        $this->get('/agent/cards')
            ->assertOk()
            ->assertSee('卡列表')
            ->assertSee('测试软件')
            ->assertSee((string) $ownedCards->first()->code_ciphertext)
            ->assertSee('搜索完整卡号或后4位')
            ->assertSee('☆')
            ->assertSee('未激活')
            ->assertSee('status-issued')
            ->assertDontSee('全部软件')
            ->assertDontSee('全部卡类')
            ->assertDontSee('代理工具')
            ->assertDontSee('批量查询');
        $this->assertFalse((bool) $ownedCards->first()->fresh()->agent_starred);
        $this->from('/agent/cards')->postJson('/agent/cards/'.$ownedCards->first()->getKey().'/action', ['action' => 'star'])
            ->assertOk()
            ->assertJson(['starred' => true]);
        $this->assertTrue((bool) $ownedCards->first()->fresh()->agent_starred);
        $this->get('/agent/cards')->assertOk()->assertSee('★');
        $this->from('/agent/cards')->postJson('/agent/cards/'.$ownedCards->first()->getKey().'/action', ['action' => 'star'])
            ->assertOk()
            ->assertJson(['starred' => false]);
        $this->assertFalse((bool) $ownedCards->first()->fresh()->agent_starred);
        $this->get('/agent/tools/query')
            ->assertOk()
            ->assertSee('卡密查询')
            ->assertSee('请输入卡密后查询。');
        $this->get('/agent/cards?keyword='.urlencode((string) $ownedCards->first()->code_ciphertext))
            ->assertOk()
            ->assertSee((string) $ownedCards->first()->code_ciphertext)
            ->assertSee('冻结')
            ->assertSee('删卡退款')
            ->assertDontSee('value="unbind"', false)
            ->assertDontSee((string) $ownedCards->last()->code_ciphertext);

        $systemCode = 'SYSTEM-MADE-CARD-9001';
        $systemBinding = 'DEVICE-FINGERPRINT-SYSTEM-9001';
        $systemBatch = CardBatch::query()->create([
            'public_id' => (string) Str::ulid(),
            'card_type_id' => $cardType->getKey(),
            'batch_no' => 'SYS-'.Str::upper(Str::random(8)),
            'source' => 'generated',
            'planned_quantity' => 1,
            'actual_quantity' => 1,
            'status' => 'ready',
            'created_by_administrator_id' => $administrator->getKey(),
        ]);
        $systemCard = Card::query()->create([
            'public_id' => (string) Str::ulid(),
            'batch_id' => $systemBatch->getKey(),
            'card_type_id' => $cardType->getKey(),
            'application_id' => $application->getKey(),
            'code_lookup_hash' => app(CardCredentialHasher::class)->lookupHash($systemCode),
            'code_ciphertext' => $systemCode,
            'code_last4' => substr($systemCode, -4),
            'status' => 'active',
            'activated_at' => now()->subHour(),
            'bound_device_ciphertext' => $systemBinding,
        ]);
        $this->get('/agent/cards?keyword='.urlencode($systemCode))
            ->assertOk()
            ->assertSee('共 0 张');
        $this->get('/agent/tools/query?keyword='.urlencode($systemCode))
            ->assertOk()
            ->assertSee($systemCode)
            ->assertSee('系统管理员')
            ->assertSee('是否激活')
            ->assertSee('绑定特征')
            ->assertSee('已激活')
            ->assertSee($systemBinding)
            ->assertSee('共 1 张')
            ->assertDontSee('name="action"', false)
            ->assertDontSee('value="delete"', false)
            ->assertDontSee('value="freeze"', false)
            ->assertDontSee('value="unbind"', false);
        $this->post('/agent/cards/'.$systemCard->getKey().'/action', ['action' => 'freeze'])->assertNotFound();
        $this->get('/agent/tools/unbind')->assertRedirect('/agent/cards');
        $this->get('/agent/tools/freeze')->assertRedirect('/agent/cards');
        $this->get('/agent/tools/unfreeze')->assertRedirect('/agent/cards');
        $card = $ownedCards->first();
        $this->post('/agent/cards/'.$card->getKey().'/action', ['action' => 'freeze'])->assertRedirect();
        $this->assertTrue($card->fresh()->card_is_frozen);
        $this->post('/agent/cards/'.$ownedCards->last()->getKey().'/action', ['action' => 'freeze'])->assertRedirect();
        $this->assertTrue($ownedCards->last()->fresh()->card_is_frozen);

        $expiresAt = now()->addDays(30)->startOfSecond();
        $card->refresh()->forceFill([
            'status' => 'active',
            'user_status' => 'active',
            'activated_at' => now(),
            'expires_at' => $expiresAt,
            'card_is_frozen' => false,
        ])->save();
        $queryUrl = '/agent/cards?keyword='.urlencode((string) $card->code_ciphertext);
        $this->freezeTime();
        $this->get($queryUrl)
            ->assertOk()
            ->assertSee('删卡退款')
            ->assertSee('解绑')
            ->assertSee('已激活')
            ->assertSee('status-active')
            ->assertSee('value="freeze"', false);
        $this->from($queryUrl)->post('/agent/cards/'.$card->getKey().'/action', ['action' => 'freeze'])
            ->assertRedirect($queryUrl)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $this->assertSame('frozen', $card->fresh()->user_status);
        $this->assertTrue($card->fresh()->card_is_frozen);
        $this->get($queryUrl)->assertOk()->assertSee('value="unfreeze"', false);
        $this->from($queryUrl)->post('/agent/cards/'.$card->getKey().'/action', ['action' => 'unfreeze'])
            ->assertRedirect($queryUrl)
            ->assertSessionHasNoErrors();
        $this->assertSame('active', $card->fresh()->user_status);
        $this->assertFalse($card->fresh()->card_is_frozen);
        $this->travelBack();

        $card->forceFill(['bound_device_ciphertext' => 'DEVICE-AGENT-001', 'bound_device_mask' => 'DEV***'])->save();
        $this->from($queryUrl)->post('/agent/cards/'.$card->getKey().'/action', ['action' => 'unbind'])
            ->assertRedirect($queryUrl)
            ->assertSessionHas('success', '设备绑定已解除，未扣除时间。')
            ->assertSessionMissing('agent_unbind_card');
        $cleared = $card->fresh();
        $this->assertNull($cleared->bound_device_ciphertext);
        $this->assertSame($expiresAt->toDateTimeString(), $cleared->expires_at?->toDateTimeString());

        $application->forceFill([
            'rebind_deduction_value' => 2,
            'rebind_deduction_unit' => 'hour',
        ])->save();
        $card->forceFill(['bound_device_ciphertext' => 'DEVICE-AGENT-002', 'bound_device_mask' => 'DEV***'])->save();
        $this->from($queryUrl)->post('/agent/cards/'.$card->getKey().'/action', ['action' => 'unbind'])
            ->assertRedirect($queryUrl)
            ->assertSessionHas('agent_unbind_card');
        $this->assertSame('DEVICE-AGENT-002', $card->fresh()->bound_device_ciphertext);
        $this->get($queryUrl)
            ->assertOk()
            ->assertSee('确认解绑')
            ->assertSee('扣除时间')
            ->assertSee('不扣时间')
            ->assertSee('解绑扣时 2小时');

        $this->from($queryUrl)->post('/agent/cards/'.$card->getKey().'/action', [
            'action' => 'unbind',
            'deduct_time' => '1',
        ])
            ->assertRedirect($queryUrl)
            ->assertSessionHas('success', '设备绑定已解除，并已扣除解绑时间。');
        $deducted = $card->fresh();
        $this->assertNull($deducted->bound_device_ciphertext);
        $this->assertSame($expiresAt->copy()->subHours(2)->toDateTimeString(), $deducted->expires_at?->toDateTimeString());

        $this->from($queryUrl)->post('/agent/cards/'.$card->getKey().'/action', ['action' => 'delete_card'])
            ->assertRedirect($queryUrl)
            ->assertSessionHas('agent_delete_card');
        $this->get($queryUrl)
            ->assertOk()
            ->assertSee('确认删除')
            ->assertSee('4.40')
            ->assertSee('确认删除并退款');
        $this->assertSame('active', $card->fresh()->status);
        $this->assertSame(9120, $agent->fresh()->agent_balance_cents);

        $this->from($queryUrl)->post('/agent/cards/'.$card->getKey().'/action', [
            'action' => 'delete_card',
            'confirmed' => '1',
        ])
            ->assertRedirect($queryUrl)
            ->assertSessionHas('success');
        $this->assertSame('revoked', $card->fresh()->status);
        $this->assertSame(9560, $agent->fresh()->agent_balance_cents);
        $this->assertDatabaseHas('agent_transactions', [
            'agent_id' => $agent->getKey(),
            'type' => 'card_refund',
            'amount_cents' => 440,
            'balance_after_cents' => 9560,
            'reference_id' => (string) $card->public_id,
        ]);
        $refundTransaction = AgentTransaction::query()
            ->where('type', 'card_refund')
            ->where('reference_id', (string) $card->public_id)
            ->sole();
        $this->assertSame((string) $card->code_ciphertext, $refundTransaction->metadata['card_code']);
        $this->get('/agent/finance')
            ->assertOk()
            ->assertSee('关联卡密')
            ->assertSee((string) $card->code_ciphertext)
            ->assertSee((string) $ownedCards->last()->code_ciphertext)
            ->assertSee('删卡退款');
        $this->get($queryUrl)
            ->assertOk()
            ->assertSee('共 0 张');
        $this->get('/private-console/cards?keyword='.urlencode((string) $card->code_ciphertext))
            ->assertOk()
            ->assertSee((string) $card->code_ciphertext)
            ->assertSee('已删除');

        $usedCard = $ownedCards->last();
        $usedCard->forceFill([
            'status' => 'consumed',
            'user_status' => 'expired',
            'activated_at' => now()->subDays(31),
            'expires_at' => now()->subDay(),
            'card_is_frozen' => false,
        ])->save();
        $this->from($queryUrl)->post('/agent/cards/'.$usedCard->getKey().'/action', [
            'action' => 'delete_card',
            'confirmed' => '1',
        ])
            ->assertRedirect()
            ->assertSessionHasErrors('action');
        $this->assertSame('consumed', $usedCard->fresh()->status);
        $this->assertSame(9560, $agent->fresh()->agent_balance_cents);

        $usedCard->forceFill([
            'status' => 'active',
            'user_status' => 'active',
            'activated_at' => now()->subDays(2),
            'expires_at' => now()->addDays(28),
        ])->save();
        $this->from($queryUrl)->post('/agent/cards/'.$usedCard->getKey().'/action', [
            'action' => 'delete_card',
            'confirmed' => '1',
        ])
            ->assertRedirect()
            ->assertSessionHasErrors('action');
        $this->assertSame('active', $usedCard->fresh()->status);
        $this->assertSame(9560, $agent->fresh()->agent_balance_cents);

        $this->get('/agent/inventory')->assertNotFound();
        $this->post('/agent/cards/'.$card->getKey().'/action', ['action' => 'delete'])
            ->assertSessionHasErrors('action');
        $this->assertSame('revoked', $card->fresh()->status);

        $otherAgent = $this->agent(0, 'other-agent');
        $this->actingAs($otherAgent, 'agent');
        $this->post('/agent/cards/'.$card->getKey().'/action', ['action' => 'freeze'])->assertNotFound();
    }

    public function test_agent_purchase_inherits_timer_settings_without_changing_billing(): void
    {
        $agent = $this->agent(10000);
        [, $cardType] = $this->applicationAndType();
        $cardType->fill(['is_timer' => true, 'timer_pause_limit' => 3, 'timer_pause_max_seconds' => 86400])->save();

        $this->actingAs($agent, 'agent')->get('/agent/purchase')
            ->assertOk()->assertSee('30天卡（计时卡），价格5.00元')->assertDontSee('name="is_timer"', false);

        $this->post('/agent/purchase', [
            'card_type_id' => $cardType->id, 'quantity' => 2, 'is_timer' => '0',
        ])->assertRedirect('/agent/purchase')->assertSessionHasNoErrors();

        $batch = CardBatch::query()->sole();
        $this->assertTrue($batch->is_timer);
        $this->assertSame(2, $batch->cards()->where([
            'owner_agent_id' => $agent->id, 'status' => 'issued', 'is_timer' => true,
            'timer_pause_limit' => 3, 'timer_pause_max_seconds' => 86400,
        ])->count());
        $this->assertSame(9000, $agent->fresh()->agent_balance_cents);
        $this->assertSame(-1000, AgentTransaction::query()->where('type', 'card_purchase')->sole()->amount_cents);
    }

    public function test_agent_purchase_card_types_are_sorted_by_software(): void
    {
        $agent = $this->agent();
        [$application, $firstType] = $this->applicationAndType();
        $application->forceFill(['name' => '暗区国服越狱'])->save();
        $firstType->forceFill(['name' => '尊享卡', 'sort_order' => 5])->save();

        $secondType = $firstType->replicate();
        $secondType->forceFill([
            'public_id' => (string) Str::ulid(),
            'name' => '试用卡',
            'code' => 'agent-trial',
            'sort_order' => 1,
        ])->save();

        $otherCredentials = app(ApplicationCredentialService::class)->generate();
        $otherApplication = $application->replicate();
        $otherApplication->forceFill([
            'public_id' => (string) Str::ulid(),
            'code' => '3002',
            'name' => '三角洲国服巨魔',
            'client_secret_hash' => hash('sha256', $otherCredentials['communication_key_ciphertext']),
            ...$otherCredentials,
        ])->save();
        $otherFirst = $firstType->replicate();
        $otherFirst->forceFill([
            'public_id' => (string) Str::ulid(),
            'application_id' => $otherApplication->getKey(),
            'name' => '畅玩卡',
            'code' => 'agent-play',
            'sort_order' => 8,
        ])->save();
        $otherSecond = $firstType->replicate();
        $otherSecond->forceFill([
            'public_id' => (string) Str::ulid(),
            'application_id' => $otherApplication->getKey(),
            'name' => '入门卡',
            'code' => 'agent-intro',
            'sort_order' => 2,
        ])->save();

        $html = $this->actingAs($agent, 'agent')->get('/agent/purchase')->assertOk()->getContent();
        preg_match_all('/>([^<]+ &gt; [^，]+，价格)/u', $html, $matches);

        $this->assertSame([
            '三角洲国服巨魔 &gt; 入门卡，价格',
            '三角洲国服巨魔 &gt; 畅玩卡，价格',
            '暗区国服越狱 &gt; 试用卡，价格',
            '暗区国服越狱 &gt; 尊享卡，价格',
        ], $matches[1]);
    }

    public function test_agent_renewal_uses_the_configured_quote_and_charges_once_without_resuming_timer(): void
    {
        $agent = $this->agent(100000);
        $agent->forceFill(['agent_discount_basis_points' => 5000])->save();
        [, $type] = $this->applicationAndType();
        $type->forceFill(['default_agent_price_cents' => 60000, 'renewal_price_cents' => 42000])->save();
        $this->actingAs($agent, 'agent')->post('/agent/purchase', [
            'card_type_id' => $type->getKey(), 'quantity' => 1,
        ])->assertRedirect('/agent/purchase');
        $card = Card::query()->sole();
        $at = now()->startOfSecond();
        $this->travelTo($at);
        $card->forceFill([
            'status' => 'active', 'activated_at' => $at->copy()->subHours(4),
            'expires_at' => $at->copy()->addHours(2), 'is_timer' => true,
            'timer_paused_at' => $at->copy()->subHour(), 'timer_pause_max_seconds' => 7200,
        ])->save();

        $this->get('/agent/tools/query?keyword='.urlencode($card->code_ciphertext))->assertOk()
            ->assertSee('计时已暂停')->assertSee('查询结果仅供查看')->assertDontSee('value="renew"', false);
        $query = '/agent/cards';
        $action = '/agent/cards/'.$card->getKey().'/action';
        $this->get($query)->assertOk()->assertSee('value="renew"', false)
            ->assertSee('确认扣除 210.00 点并续费 30 天？');
        $this->actingAs($this->agent(100000, 'other-agent'), 'agent')
            ->get($query)->assertOk()->assertDontSee('value="renew"', false);
        $payload = [
            'action' => 'renew', 'renewal_id' => (string) Str::ulid(),
            'renewal_price_cents' => 21000, 'renewal_seconds' => 30 * 86400,
        ];
        $this->post($action, $payload)->assertNotFound();
        $this->actingAs($agent, 'agent');
        $this->from($query)->post($action, array_replace($payload, ['renewal_price_cents' => 1]))
            ->assertRedirect($query)->assertSessionHasErrors('action');
        $this->assertSame(70000, $agent->fresh()->agent_balance_cents);

        $before = $card->fresh()->timerRemainingSeconds();
        $deadline = $card->fresh()->timerPauseDeadline();
        $this->from($query)->post($action, $payload)->assertRedirect($query)->assertSessionHas('success', '续费成功，已扣除代理余额。');
        $this->assertSame(49000, $agent->fresh()->agent_balance_cents);
        $this->assertTrue($card->fresh()->isTimerPaused());
        $this->assertTrue($deadline->eq($card->fresh()->timerPauseDeadline()));
        $this->assertSame($before + 30 * 86400, $card->fresh()->timerRemainingSeconds());
        $this->assertSame(-21000, AgentTransaction::query()->where('type', 'card_renewal')->sole()->amount_cents);
        $this->assertSame(49000, AgentTransaction::query()->where('type', 'card_renewal')->sole()->balance_after_cents);
        $this->get('/agent/finance')->assertOk()->assertSee('卡密续费');
        $this->from($query)->post($action, $payload)->assertRedirect($query)->assertSessionHas('success', '这笔续费已处理，未重复扣点。');

        $type->forceFill(['renewal_price_cents' => null])->save();
        $payload['renewal_price_cents'] = 30000;
        $card->forceFill(['is_timer' => false, 'timer_paused_at' => null, 'expires_at' => $at->copy()->subDay(), 'status' => 'expired'])->save();
        $payload['renewal_id'] = (string) Str::ulid();
        $this->from($query)->post($action, $payload)->assertRedirect($query)->assertSessionHas('success', '续费成功，已扣除代理余额。');
        $this->assertSame(19000, $agent->fresh()->agent_balance_cents);
        $this->assertSame($at->copy()->addDays(30)->toDateTimeString(), $card->fresh()->expires_at->toDateTimeString());
        $this->assertSame('active', $card->fresh()->status);

        $payload['renewal_id'] = (string) Str::ulid();
        $this->from($query)->post($action, $payload)->assertRedirect($query)->assertSessionHasErrors('action');
        $this->assertSame(19000, $agent->fresh()->agent_balance_cents);
        $this->assertSame(2, AgentTransaction::query()->where('type', 'card_renewal')->count());
        $this->assertSame($at->copy()->addDays(30)->toDateTimeString(), $card->fresh()->expires_at->toDateTimeString());

    }

    public function test_admin_can_make_cards_owned_by_an_agent_for_management_and_renewal(): void
    {
        $agent = $this->agent(100000);
        $other = $this->agent(100000, 'other-agent');
        [$application, $type] = $this->applicationAndType();
        $type->forceFill(['default_agent_price_cents' => 60000, 'renewal_price_cents' => 42000])->save();
        $admin = Administrator::query()->create([
            'username' => 'system-maker', 'password' => 'admin-secret', 'role' => 'super_admin', 'status' => 'active',
        ]);
        $admin->roles()->attach(Role::query()->where('code', 'super_admin')->sole());

        $this->actingAs($admin, 'admin')
            ->get('/private-console/applications/'.$application->public_id.'/cards/make')
            ->assertOk()->assertSee('归属代理')->assertSee('agent-one');
        $this->post('/private-console/card-batches', [
            'card_type_id' => $type->getKey(), 'generation_mode' => 'automatic', 'quantity' => 1, 'owner_agent_id' => $admin->getKey(),
        ])->assertSessionHasErrors('owner_agent_id');
        $this->post('/private-console/card-batches', [
            'card_type_id' => $type->getKey(), 'generation_mode' => 'automatic', 'quantity' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertNull(Card::query()->sole()->owner_agent_id);
        $this->post('/private-console/card-batches', [
            'card_type_id' => $type->getKey(), 'generation_mode' => 'automatic', 'quantity' => 1, 'owner_agent_id' => $agent->getKey(),
        ])->assertSessionHasNoErrors();
        $card = Card::query()->where('owner_agent_id', $agent->getKey())->sole();
        $this->assertSame($admin->getKey(), $card->batch->created_by_administrator_id);
        $this->get('/private-console/cards')->assertOk()->assertSee('归属代理：agent-one');

        $expiry = now()->addDay()->startOfSecond();
        $card->forceFill(['status' => 'active', 'activated_at' => now(), 'expires_at' => $expiry])->save();
        $action = '/agent/cards/'.$card->getKey().'/action';
        $quote = [
            'action' => 'renew', 'renewal_id' => (string) Str::ulid(),
            'renewal_price_cents' => 42000, 'renewal_seconds' => 30 * 86400,
        ];

        $this->actingAs($agent, 'agent')->get('/agent/cards')->assertOk()->assertSee('共 1 张')
            ->assertSee('<code>'.e($card->code_ciphertext).'</code>', false)
            ->assertSee('value="renew"', false)->assertSee('确认扣除 420.00 点并续费 30 天？')
            ->assertSee('value="unbind"', false)->assertDontSee('value="delete_card"', false);
        $this->get('/agent/tools/query?keyword='.urlencode($card->code_ciphertext))
            ->assertOk()->assertDontSee('value="renew"', false);
        $this->from('/agent/cards')->post($action, ['action' => 'delete_card', 'confirmed' => 1])
            ->assertSessionHasErrors('action');
        $this->assertSame('active', $card->fresh()->status);
        $this->from('/agent/cards')->post($action, $quote)->assertSessionHas('success', '续费成功，已扣除代理余额。');
        $this->assertSame(58000, $agent->fresh()->agent_balance_cents);
        $this->assertSame($expiry->copy()->addDays(30)->toDateTimeString(), $card->fresh()->expires_at->toDateTimeString());

        $this->actingAs($other, 'agent')->get('/agent/cards')->assertOk()->assertSee('共 0 张');
        $this->post($action, array_replace($quote, ['renewal_id' => (string) Str::ulid()]))->assertNotFound();
        $this->post($action, ['action' => 'unbind'])->assertNotFound();
    }

    public function test_agent_card_list_shows_effective_expiry_and_distinguishes_unactivated_and_paused_cards(): void
    {
        $agent = $this->agent(100000);
        [, $type] = $this->applicationAndType();
        $at = now()->startOfSecond();
        $this->travelTo($at);
        $this->actingAs($agent, 'agent')->post('/agent/purchase', [
            'card_type_id' => $type->getKey(), 'quantity' => 5,
        ])->assertRedirect('/agent/purchase');
        [$valid, $expired, $paused, $autoResumed, $unused] = Card::query()->orderBy('id')->get()->all();
        $activated = ['status' => 'active', 'activated_at' => $at->copy()->subDay()];
        $valid->forceFill($activated + ['expires_at' => $at->copy()->addDay()])->save();
        $expired->forceFill($activated + ['expires_at' => $at->copy()->subSecond()])->save();
        $paused->forceFill($activated + [
            'is_timer' => true, 'timer_paused_at' => $at->copy()->subHours(2),
            'expires_at' => $at->copy()->subHour(),
        ])->save();
        $autoResumed->forceFill($activated + [
            'is_timer' => true, 'timer_paused_at' => $at->copy()->subHours(2), 'timer_pause_max_seconds' => 3600,
            'expires_at' => $at->copy()->addHour(),
        ])->save();
        $html = $this->get('/agent/cards')->assertOk()
            ->assertSeeInOrder(['data-agent-sort-label>激活状态</span>', 'data-agent-sort-label>到期时间</span>', 'data-agent-sort-label>是否到期</span>', '<th>操作</th>'], false)
            ->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<meta http-equiv="Content-Type" content="text/html; charset=utf-8">'.$html);
        $xpath = new \DOMXPath($dom);
        $row = static fn (Card $card): array => array_map(
            static fn ($cell) => trim($cell->textContent),
            iterator_to_array($xpath->query('//table[contains(@class,"agent-card-table")]/tbody/tr[td/code="'. $card->code_ciphertext .'"]/td')),
        );
        $this->assertSame([$at->copy()->addDay()->toDateTimeString(), '未到期'], array_slice($row($valid), -3, 2));
        $this->assertSame([$at->copy()->subSecond()->toDateTimeString(), '已到期'], array_slice($row($expired), -3, 2));
        $this->assertSame(['恢复计时后确定', '未到期'], array_slice($row($paused), -3, 2));
        $this->assertSame([$at->copy()->addHours(2)->toDateTimeString(), '未到期'], array_slice($row($autoResumed), -3, 2));
        $this->assertSame(['—', '未激活'], array_slice($row($unused), -3, 2));
        $this->get('/agent/cards?keyword=no-matching-expiry-card')
            ->assertOk()->assertSee('colspan="11"', false);
    }

    public function test_agent_card_sort_orders_all_results_before_pagination_and_puts_unknown_expiries_last(): void
    {
        $agent = $this->agent(100000);
        [, $type] = $this->applicationAndType();
        $at = now()->startOfSecond();
        $this->travelTo($at);
        $this->actingAs($agent, 'agent')->post('/agent/purchase', [
            'card_type_id' => $type->getKey(), 'quantity' => 23,
        ])->assertRedirect('/agent/purchase');
        $owned = Card::query()->orderBy('id')->get();
        [$early, $late, $resumed, $paused] = $owned->take(4)->all();
        $activated = ['status' => 'active', 'activated_at' => $at->copy()->subDay()];
        $early->forceFill($activated + ['expires_at' => $at->copy()->subDay()])->save();
        $late->forceFill($activated + ['expires_at' => $at->copy()->addDays(3), 'agent_starred' => true])->save();
        $resumed->forceFill($activated + [
            'is_timer' => true, 'timer_paused_at' => $at->copy()->subHours(2),
            'timer_pause_max_seconds' => 3600, 'expires_at' => $at->copy()->addDay(),
        ])->save();
        $paused->forceFill($activated + [
            'is_timer' => true, 'timer_paused_at' => $at->copy()->subHours(2),
            'expires_at' => $at->copy()->subHour(),
        ])->save();

        $asc = $this->get('/agent/cards?sort=expiry_asc')->assertOk()->assertSee('按到期时间降序')->assertSee('aria-sort="ascending"', false);
        $page = $asc->viewData('cards');
        $this->assertSame([$early->id, $resumed->id, $late->id], $page->getCollection()->take(3)->pluck('id')->all());
        $this->assertStringContainsString('sort=expiry_asc', $page->nextPageUrl());
        $second = $this->get($page->nextPageUrl())->assertOk()->viewData('cards');
        $this->assertCount(3, $second->getCollection());
        $this->assertEmpty(array_intersect($second->pluck('id')->all(), [$early->id, $resumed->id, $late->id]));

        $descending = $this->get('/agent/cards?sort=expiry_desc')->assertOk()->viewData('cards');
        $this->assertSame([$late->id, $resumed->id, $early->id], $descending->getCollection()->take(3)->pluck('id')->all());
        $this->assertTrue($descending->getCollection()->slice(3)->every(fn (Card $c): bool => $c->agent_sort_expiry === null));
        $latest = $this->get('/agent/cards?sort=unsupported')->assertOk()->viewData('cards');
        $this->assertSame([$late->id, $owned->last()->id], $latest->getCollection()->take(2)->pluck('id')->all());
        $oldest = $this->get('/agent/cards?sort=oldest')->assertOk()->viewData('cards');
        $this->assertSame([$late->id, $early->id], $oldest->getCollection()->take(2)->pluck('id')->all());
        $filtered = $this->get('/agent/cards?sort=expiry_desc&keyword='.urlencode($early->code_ciphertext))
            ->assertOk()->viewData('cards');
        $this->assertSame([$early->id], $filtered->pluck('id')->all());
        $this->assertStringContainsString('keyword=', $this->get('/agent/cards?sort=duration_desc&keyword='.urlencode($early->code_ciphertext))->assertOk()
            ->assertSee('按时间升序')->getContent());
        $shortType = $type->replicate();
        $shortType->forceFill(['public_id' => (string) Str::ulid(), 'code' => 'sort-short', 'duration_seconds' => 86400])->save();
        $early->forceFill(['card_type_id' => $shortType->id])->save();
        $duration = $this->get('/agent/cards?sort=duration_asc')->assertOk()->viewData('cards');
        $this->assertSame($early->id, $duration->getCollection()->first()->id);
        $duration = $this->get('/agent/cards?sort=duration_desc')->assertOk()->viewData('cards');
        $this->assertNotContains($early->id, $duration->getCollection()->pluck('id')->all());
    }

    public function test_agent_card_list_sorts_number_activation_and_expiry_status(): void
    {
        $agent = $this->agent(100000);
        [, $type] = $this->applicationAndType();
        $at = now()->startOfSecond();
        $this->travelTo($at);
        $this->actingAs($agent, 'agent')->post('/agent/purchase', [
            'card_type_id' => $type->getKey(), 'quantity' => 6,
        ])->assertRedirect('/agent/purchase');
        [$unused, $current, $past, $paused, $noDate, $expiredStatus] = Card::query()->orderBy('id')->get()->all();
        $activated = ['status' => 'active', 'activated_at' => $at->copy()->subDay()];
        $current->forceFill($activated + ['expires_at' => $at->copy()->addDay(), 'agent_starred' => true])->save();
        $past->forceFill($activated + ['expires_at' => $at->copy()->subSecond()])->save();
        $paused->forceFill($activated + [
            'is_timer' => true, 'timer_paused_at' => $at->copy()->subHours(2), 'expires_at' => $at->copy()->subHour(),
        ])->save();
        $noDate->forceFill($activated)->save();
        $expiredStatus->forceFill(['status' => 'expired', 'activated_at' => $at->copy()->subDay()])->save();

        $this->get('/agent/cards')->assertOk()->assertSee('按编号升序')
            ->assertSee('按激活状态升序')->assertSee('按是否到期升序');
        $read = fn (string $sort) => $this->get('/agent/cards?sort='.$sort)->assertOk()->viewData('cards')->pluck('id')->all();
        $this->assertSame([$unused->id, $current->id, $past->id, $paused->id, $noDate->id, $expiredStatus->id], $read('number_asc'));
        $this->assertSame([$expiredStatus->id, $noDate->id, $paused->id, $past->id, $current->id, $unused->id], $read('number_desc'));
        $this->assertSame($unused->id, $read('activation_asc')[0]);
        $this->assertSame($unused->id, $read('activation_desc')[5]);
        $this->assertSame([$paused->id, $current->id, $expiredStatus->id, $past->id, $noDate->id, $unused->id], $read('expiry_status_asc'));
        $this->assertSame([$expiredStatus->id, $past->id, $paused->id, $current->id, $noDate->id, $unused->id], $read('expiry_status_desc'));
        $this->get('/agent/cards?sort=expiry_status_asc')->assertOk()->assertSee('按是否到期降序')
            ->assertSee('aria-sort="ascending"', false);
    }

    private function agent(int $balanceCents = 0, string $username = 'agent-one'): Administrator
    {
        $agent = Administrator::query()->create([
            'username' => $username,
            'password' => 'agent-secret',
            'role' => 'agent',
            'status' => 'active',
            'agent_balance_cents' => $balanceCents,
            'agent_level' => 1,
        ]);
        $agent->roles()->attach(Role::query()->where('code', 'agent')->sole());

        return $agent;
    }

    /** @return array{Application, CardType} */
    private function applicationAndType(): array
    {
        $credentials = app(ApplicationCredentialService::class)->generate();
        $application = Application::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => '3001',
            'name' => '测试软件',
            'mode' => 'card_login',
            'entitlement_kind' => 'duration',
            'status' => 'active',
            'payload_mode' => 'constant',
            'payload_value_ciphertext' => 'agent-test',
            'client_secret_hash' => hash('sha256', $credentials['communication_key_ciphertext']),
            'bind_device_enabled' => true,
            'max_bound_devices' => 1,
            'max_concurrent_sessions' => 1,
            ...$credentials,
        ]);
        $cardType = CardType::query()->create([
            'public_id' => (string) Str::ulid(),
            'application_id' => $application->getKey(),
            'name' => '30天卡',
            'code' => 'agent30',
            'purpose' => 'login_credential',
            'benefit_kind' => 'duration',
            'duration_seconds' => 30 * 86400,
            'duration_value' => 30,
            'duration_unit' => 'day',
            'face_price_cents' => 1000,
            'default_agent_price_cents' => 500,
            'code_prefix' => 'AG',
            'code_length' => 20,
            'secret_length' => 0,
            'status' => 'active',
            'max_activations' => 1,
        ]);

        return [$application, $cardType];
    }
}
