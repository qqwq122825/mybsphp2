<?php
namespace Tests\Feature;

use App\Auth\SystemAccessSynchronizer;
use App\Cards\CardGenerationService;
use App\Install\InstallationManager;
use App\Models\{Administrator, Application, ApplicationAccount, Card, CardType, Role};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserStatusSortTest extends TestCase
{
    use RefreshDatabase;
    private string $lockPath;
    private Administrator $admin;
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026,12,8)->setTime(21,0));
        app(SystemAccessSynchronizer::class)->sync();
        $this->lockPath = storage_path('framework/testing/status-sort.lock');
        @unlink($this->lockPath);
        config(['mybsphp.installed'=>false, 'mybsphp.install_lock'=>$this->lockPath]);
        app(InstallationManager::class)->writeLock(['admin_path'=>'private-console', 'app_name'=>'Sort Test', 'secondary_password_enabled'=>false]);
        $this->admin = Administrator::create(['username'=>'sort-admin','password'=>'test-secret','role'=>'super_admin','status'=>'active']);
        $this->admin->roles()->attach(Role::where('code','super_admin')->sole());
        $this->actingAs($this->admin,'admin');
    }
    protected function tearDown(): void { @unlink($this->lockPath); parent::tearDown(); }
    private function fixture(string $mode): array
    {
        $this->post('/private-console/applications',['code'=>$mode==='card_login'?'1002':'1003','name'=>'状态排序测试','mode'=>$mode])->assertRedirect();
        $application=Application::where('code',$mode==='card_login'?'1002':'1003')->sole();
        if ($mode==='card_login') {
            $type=CardType::create(['public_id'=>(string)Str::ulid(),'application_id'=>$application->id,'name'=>'测试卡','code'=>'SORT','purpose'=>'login','benefit_kind'=>'duration','duration_seconds'=>86400,'face_price_cents'=>100,'default_agent_price_cents'=>100,'code_prefix'=>'SORT','code_length'=>25,'secret_length'=>8,'status'=>'active']);
            $batch=app(CardGenerationService::class)->generate($type,36,$this->admin,'isolated sorting test')['batch'];
            $models=$batch->cards()->orderBy('id')->get();
            foreach($models as $i=>$card) {
                $card->forceFill(['status'=>'active','user_status'=>'active','activated_at'=>now()->subDay(),'expires_at'=>now()->addDay()])->save();
            }
            $models[31]->forceFill(['is_timer'=>true,'timer_paused_at'=>now()->subHour(),'timer_pause_limit'=>5,'timer_pause_max_seconds'=>7200,'expires_at'=>now()->subMinutes(30)])->save();
            $models[32]->forceFill(['user_status'=>'frozen','user_frozen_at'=>now()->subHour(),'expires_at'=>now()->subMinute()])->save();
            $models[33]->forceFill(['expires_at'=>now()->subSecond()])->save();
            $models[34]->forceFill(['user_status'=>'revoked'])->save();
            $models[35]->forceFill(['status'=>'disabled'])->save();
        } else {
            foreach(range(0,35) as $i) ApplicationAccount::create(['public_id'=>(string)Str::ulid(),'application_id'=>$application->id,'username'=>'SORT-'.str_pad((string)$i,2,'0',STR_PAD_LEFT),'password_hash'=>'unused','status'=>$i===34?'revoked':($i===35?'disabled':'active'),'expires_at'=>$i===33?now()->subSecond():now()->addDay()]);
            $models=$application->accounts()->orderBy('id')->get();
            $models[31]->forceFill(['status'=>'frozen'])->save();
            $models[32]->forceFill(['status'=>'frozen'])->save();
        }
        return [$application,$models];
    }
    private function response(Application $app, string $query='')
    { return $this->get('/private-console/applications/'.$app->public_id.'/users'.$query)->assertOk(); }
    public function test_card_header_sorts_all_matches_before_pagination_and_is_read_only(): void
    {
        [$app,$cards]=$this->fixture('card_login');
        $before=Card::orderBy('id')->get()->toJson();
        $default=$this->response($app)->viewData('users');
        $this->assertSame($cards->reverse()->take(30)->pluck('id')->values()->all(),$default->pluck('id')->all());
        $first=$this->response($app,'?status_sort=asc');
        $this->assertSame(36,$first->viewData('users')->total());
        $this->assertSame(array_fill(0,30,'active'),$first->viewData('users')->getCollection()->map->softwareUserStatus()->all());
        $first->assertSee('data-status-sort-header',false)->assertSee('aria-sort="ascending"',false)->assertSee('name="status_sort" value="asc"',false);
        $second=$this->response($app,'?status_sort=asc&page=2')->viewData('users');
        $this->assertSame(['active','paused','frozen','expired','revoked','disabled'],$second->getCollection()->map->softwareUserStatus()->all());
        $desc=$this->response($app,'?status_sort=desc')->viewData('users');
        $this->assertSame(['disabled','revoked','expired','frozen','paused'], $desc->getCollection()->take(5)->map->softwareUserStatus()->all());
        $this->assertSame($default->pluck('id')->all(),$this->response($app,'?status_sort=invalid')->viewData('users')->pluck('id')->all());
        $this->assertSame($before,Card::orderBy('id')->get()->toJson());
    }
    public function test_card_sort_combines_with_encrypted_keyword_and_existing_id_order(): void
    {
        [$app,$cards]=$this->fixture('card_login');
        $keyword=substr($cards[33]->code_ciphertext,3,12);
        $response=$this->response($app,'?keyword='.urlencode($keyword).'&sort=oldest&status_sort=asc');
        $this->assertSame([$cards[33]->id],$response->viewData('users')->pluck('id')->all());
        $response->assertSee('status_sort=desc',false)->assertSee('sort=oldest',false);
        $this->assertSame($cards->take(30)->pluck('id')->all(),$this->response($app,'?sort=oldest')->viewData('users')->pluck('id')->all());
        $this->response($app,'?status_sort=desc')->assertSee('data-sort-order="desc"',false)->assertSee('恢复默认排序');
    }
    public function test_account_sort_is_global_and_preserves_keyword(): void
    {
        [$app,$accounts]=$this->fixture('account_recharge');
        $before=ApplicationAccount::orderBy('id')->get()->toJson();
        $first=$this->response($app,'?status_sort=asc&keyword=SORT')->viewData('users');
        $this->assertSame(array_fill(0,30,'active'),$first->getCollection()->map->softwareUserStatus()->all());
        $second=$this->response($app,'?status_sort=asc&keyword=SORT&page=2')->viewData('users');
        $this->assertSame(['active','frozen','frozen','expired','revoked','disabled'],$second->getCollection()->map->softwareUserStatus()->all());
        $this->assertSame($before,ApplicationAccount::orderBy('id')->get()->toJson());
    }
}
