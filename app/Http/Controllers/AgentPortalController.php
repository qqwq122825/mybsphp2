<?php

namespace App\Http\Controllers;

use App\Audit\AuditEvent;
use App\Audit\AuditLogger;
use App\Auth\AgentSupportSession;
use App\Cards\CardCredentialHasher;
use App\Cards\CardGenerationService;
use App\Cards\CardOperationLogger;
use App\Files\TipaLinkIssuer;
use App\Files\TipaPackage;
use App\Install\InstallationManager;
use App\Models\Administrator;
use App\Models\AgentTransaction;
use App\Models\Application;
use App\Models\ApplicationClientSession;
use App\Models\Card;
use App\Models\CardBatch;
use App\Models\CardType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class AgentPortalController extends Controller
{
    public function __construct(
        private readonly InstallationManager $installation,
        private readonly CardGenerationService $generator,
        private readonly CardCredentialHasher $credentialHasher,
        private readonly AuditLogger $audit,
    ) {}

    public function dashboard(): View
    {
        $agent = $this->agent();
        $cards = $this->ownedCardsQuery($agent)->where('cards.status', '!=', 'revoked');
        $today = today();
        $yesterday = today()->subDay();

        return view('agent.dashboard', [
            ...$this->layout($agent),
            'announcement' => Application::query()->where('status', 'active')->whereNotNull('announcement')->value('announcement'),
            'metrics' => [
                'balance' => $agent->agent_balance_cents,
                'total' => (clone $cards)->count(),
                'activated' => (clone $cards)->whereIn('status', ['active', 'expired', 'consumed'])->count(),
                'unused' => (clone $cards)->whereIn('status', ['inventory', 'issued'])->count(),
                'frozen' => (clone $cards)->where('card_is_frozen', true)->count(),
                'today_created' => (clone $cards)->whereDate('cards.created_at', $today)->count(),
                'today_activated' => (clone $cards)->whereDate('activated_at', $today)->count(),
                'today_frozen' => (clone $cards)->whereDate('frozen_at', $today)->count(),
                'yesterday_activated' => (clone $cards)->whereDate('activated_at', $yesterday)->count(),
            ],
        ]);
    }

    public function cards(Request $request): View
    {
        $agent = $this->agent();
        $query = $this->ownedCardsQuery($agent)
            ->with(['application', 'cardType', 'batch'])
            ->where('cards.status', '!=', 'revoked');

        if ($request->filled('application')) {
            $query->where('application_id', $request->integer('application'));
        }
        if ($request->filled('card_type')) {
            $query->where('card_type_id', $request->integer('card_type'));
        }
        if ($request->filled('usage')) {
            $request->input('usage') === 'used'
                ? $query->whereIn('cards.status', ['active', 'expired', 'consumed'])
                : $query->whereIn('cards.status', ['inventory', 'issued']);
        }
        if ($request->filled('freeze')) {
            $query->where('card_is_frozen', $request->input('freeze') === 'frozen');
        }
        if ($request->filled('keyword')) {
            $this->applyCardKeyword($query, (string) $request->input('keyword'));
        }
        $sort = $request->query('sort');
        $sort = in_array($sort, [
            'latest', 'oldest', 'number_asc', 'number_desc', 'duration_asc', 'duration_desc',
            'activation_asc', 'activation_desc', 'expiry_asc', 'expiry_desc', 'expiry_status_asc', 'expiry_status_desc',
        ], true) ? $sort : 'latest';
        $listTime = CarbonImmutable::now();
        $this->orderCardList($query, $sort, $listTime);
        $cards = $query->paginate(20)->withQueryString();

        return view('agent.cards.index', [
            ...$this->layout($agent),
            'cards' => $cards,
            'sort' => $sort,
            'listTime' => $listTime,
            'renewable' => $cards->getCollection()
                ->filter(fn (Card $card): bool => $this->cardRenewable($card, $card->cardType))
                ->mapWithKeys(fn (Card $card): array => [$card->getKey() => [
                    'price' => $this->agentRenewalPrice($agent, $card->cardType),
                    'seconds' => (int) $card->cardType->duration_seconds,
                ]]),
            'purchasedBatchIds' => $this->purchasedBatchIds($agent, $cards->getCollection()),
            'unbindCard' => session('agent_unbind_card'),
            'deleteCard' => session('agent_delete_card'),
        ]);
    }

    private function orderCardList(Builder $query, string $sort, CarbonImmutable $at): void
    {
        if (in_array($sort, ['latest', 'oldest'], true)) {
            $query->orderByDesc('cards.agent_starred')->orderBy('cards.id', $sort === 'oldest' ? 'asc' : 'desc');

            return;
        }

        $direction = str_ends_with($sort, '_asc') ? 'asc' : 'desc';
        if (str_starts_with($sort, 'number_')) {
            $query->orderBy('cards.id', $direction);

            return;
        }

        // Same activation rule as the card-list labels, including legacy rows.
        $activated = "(cards.activated_at IS NOT NULL OR cards.status IN ('active', 'expired', 'consumed'))";
        if (str_starts_with($sort, 'activation_')) {
            $query->orderByRaw("$activated $direction")->orderByDesc('cards.id');

            return;
        }

        $query->select('cards.*');
        if (str_starts_with($sort, 'expiry_status_')) {
            // 0: not expired, 1: expired. Unactivated cards or cards with no
            // known expiry stay last. Timers use the same paused-time credit as the view.
            $query->selectRaw(<<<SQL
                CASE
                    WHEN NOT $activated THEN NULL
                    WHEN cards.status = 'expired' THEN 1
                    WHEN cards.expires_at IS NULL THEN NULL
                    WHEN TIMESTAMPADD(SECOND,
                        CASE WHEN cards.is_timer = 1 AND cards.timer_paused_at IS NOT NULL THEN
                            GREATEST(0, TIMESTAMPDIFF(SECOND, cards.timer_paused_at,
                                CASE WHEN COALESCE(cards.timer_pause_max_seconds, 0) > 0
                                    THEN LEAST(TIMESTAMPADD(SECOND, cards.timer_pause_max_seconds, cards.timer_paused_at), ?)
                                    ELSE ? END))
                            ELSE 0 END,
                        cards.expires_at) <= ? THEN 1
                    ELSE 0
                END AS agent_sort_expired
                SQL, array_fill(0, 3, $at->toDateTimeString()))
                ->orderByRaw('agent_sort_expired IS NULL')->orderBy('agent_sort_expired', $direction);
        } elseif (str_starts_with($sort, 'duration_')) {
            $query->selectSub(
                CardType::withTrashed()->selectRaw('NULLIF(card_types.duration_seconds, 0)')
                    ->whereColumn('card_types.id', 'cards.card_type_id'),
                'agent_sort_duration',
            )->orderByRaw('agent_sort_duration IS NULL')->orderBy('agent_sort_duration', $direction);
        } else {
            // Mirror Card::effectiveExpiresAt for auto-resumed timers. A still
            // paused timer has no fixed date and sorts last in either direction.
            $query->selectRaw(<<<'SQL'
                CASE
                    WHEN cards.activated_at IS NULL AND cards.status NOT IN ('active', 'expired', 'consumed') THEN NULL
                    WHEN cards.expires_at IS NULL THEN NULL
                    WHEN cards.is_timer = 1 AND cards.timer_paused_at IS NOT NULL THEN
                        CASE
                            WHEN COALESCE(cards.timer_pause_max_seconds, 0) <= 0
                                OR TIMESTAMPADD(SECOND, cards.timer_pause_max_seconds, cards.timer_paused_at) > ? THEN NULL
                            ELSE TIMESTAMPADD(SECOND, cards.timer_pause_max_seconds, cards.expires_at)
                        END
                    ELSE cards.expires_at
                END AS agent_sort_expiry
                SQL, [$at->toDateTimeString()])
                ->orderByRaw('agent_sort_expiry IS NULL')->orderBy('agent_sort_expiry', $direction);
        }

        $query->orderByDesc('cards.id');
    }

    public function cardAction(Request $request, Card $card): RedirectResponse|JsonResponse
    {
        $agent = $this->agent();
        $this->ensureOwnedCard($agent, $card);
        if ($request->input('action') === 'renew') {
            return $this->renewCard($request, $agent, $card);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['freeze', 'unfreeze', 'delete_card', 'unbind', 'star'])],
            'deduct_time' => ['nullable', 'boolean'],
            'confirmed' => ['nullable', 'boolean'],
        ]);
        $card->loadMissing(['application', 'cardType', 'batch']);

        if ($validated['action'] === 'star') {
            $starred = ! $card->agent_starred;
            $card->forceFill(['agent_starred' => $starred])->save();
            if ($request->expectsJson()) {
                return response()->json(['starred' => $starred]);
            }

            return back();
        }

        if (in_array($validated['action'], ['freeze', 'unfreeze'], true)) {
            $message = DB::transaction(function () use ($agent, $card, $request, $validated): string {
                $locked = $this->ownedCardsQuery($agent)->with(['application', 'cardType'])
                    ->lockForUpdate()->findOrFail($card->getKey());
                if (in_array($locked->status, ['revoked', 'consumed'], true)
                    || $locked->revoked_at !== null || $locked->user_status === 'revoked') {
                    throw ValidationException::withMessages(['action' => '已删除或已使用完的卡密不支持冻结、解冻。']);
                }

                return $validated['action'] === 'freeze'
                    ? $this->freezeOwnedCard($locked, $request)
                    : $this->unfreezeOwnedCard($locked, $request);
            }, 3);

            return back()->with('success', $message);
        }

        if ($validated['action'] === 'delete_card' && ! $this->purchasedByAgent($agent, $card)) {
            return back()->withErrors(['action' => '管理员移交的卡密不能删除退款。']);
        }

        if ($validated['action'] === 'delete_card' && ($error = $this->agentCardDeleteError($card))) {
            return back()->withErrors(['action' => $error]);
        }

        if ($validated['action'] === 'delete_card' && ! $request->boolean('confirmed')) {
            $refundCents = $this->agentCardRefundCents($agent, $card);
            if ($refundCents <= 0) {
                return back()->withErrors(['action' => '未找到可退款的实际购卡扣款，请联系管理员核对。']);
            }

            return back()->with('agent_delete_card', [
                'id' => $card->getKey(),
                'code' => $card->code_ciphertext,
                'application' => $card->application?->name ?? '',
                'type' => $card->cardType?->name ?? '',
                'refund' => number_format($refundCents / 100, 2),
            ]);
        }

        if ($validated['action'] === 'unbind' && ! $request->has('deduct_time')
            && (int) ($card->application?->rebindDeductionSeconds() ?? 0) > 0) {
            return back()->with('agent_unbind_card', [
                'id' => $card->getKey(),
                'code' => $card->code_ciphertext,
                'application' => $card->application?->name ?? '',
                'type' => $card->cardType?->name ?? '',
                'deduction' => $this->rebindDeductionLabel($card->application),
            ]);
        }

        $message = match ($validated['action']) {
            'delete_card' => $this->deleteOwnedCard($card, $request),
            'unbind' => $this->unbindOwnedCard($card, $request, $request->boolean('deduct_time')),
        };

        return back()->with('success', $message);
    }

    public function tipa(Request $request): View
    {
        $agent = $this->agent();
        $query = Application::query()->where('status', 'active')
            ->whereExists(fn ($files) => $files->selectRaw('1')->from('tipa_files')
                ->whereColumn('tipa_files.application_id', 'applications.id'));
        $this->limitToAssignedApplications($query, $agent, 'applications.id');
        $apps = $query->orderBy('name')->orderBy('id')->get(['id', 'public_id', 'name', 'code']);
        $selected = $apps->first();
        if ($request->filled('software')) {
            $selected = $apps->firstWhere('public_id', '===', $request->query('software'));
            abort_unless($selected, 404);
        }
        $readOnly = (bool) $request->attributes->get(AgentSupportSession::ATTRIBUTE);
        $files = $selected ? DB::table('tipa_files')->where('application_id', $selected->id)
            ->latest('id')->paginate(20, ['public_id', 'original_name', 'size', 'created_at', 'path']) : null;

        return view('agent.tipa', [
            ...$this->layout($agent),
            'tipa' => [
                'readOnly' => $readOnly,
                'apps' => $apps->map(fn (Application $app) => [
                    'label' => $app->name.' · '.$app->code,
                    'url' => route('agent.tipa.index', ['software' => $app->public_id]),
                ])->values(),
                'selected' => $selected ? route('agent.tipa.index', ['software' => $selected->public_id]) : null,
                'rows' => $files?->getCollection()->map(fn ($file) => [
                    'id' => $file->public_id,
                    'name' => $file->original_name,
                    'release' => TipaPackage::storedRelease($file->path),
                    'size' => $file->size,
                    'time' => CarbonImmutable::parse($file->created_at)->setTimezone('Asia/Shanghai')->toDateTimeString(),
                    'issue' => $readOnly ? null : route('agent.tipa.issue', ['application' => $selected, 'tipa' => $file->public_id]),
                ]) ?? [],
                'total' => $files?->total() ?? 0,
                'page' => $files?->currentPage() ?? 1,
                'perPage' => $files?->perPage() ?? 20,
            ],
        ]);
    }

    public function issueTipa(Request $request, Application $application, string $tipa, TipaLinkIssuer $issuer): JsonResponse
    {
        abort_unless($application->status === 'active'
            && $this->canAccessApplication($this->agent(), (int) $application->id), 404);

        return $issuer->issue($request, $application, $tipa, asAgent: true);
    }

    public function purchase(): View
    {
        $agent = $this->agent();
        $types = CardType::query()
            ->with('application')
            ->where('status', 'active')
            ->where('default_agent_price_cents', '>=', 0)
            ->whereHas('application', fn (Builder $query) => $query->where('status', 'active'));
        $this->limitToAssignedApplications($types, $agent);
        $this->limitToAssignedCardTypes($types, $agent);
        $types = $types
            ->orderBy(
                Application::query()->select('name')->whereColumn('applications.id', 'card_types.application_id')
            )
            ->orderBy('application_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return view('agent.cards.purchase', [
            ...$this->layout($agent),
            'cardTypes' => $types,
            'agentPrices' => $types->mapWithKeys(fn (CardType $type): array => [
                $type->getKey() => $this->agentUnitPrice($agent, $type),
            ]),
            'generatedCards' => session('agent_generated_cards', []),
            'generatedMeta' => session('agent_generated_meta', []),
        ]);
    }

    public function storePurchase(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'card_type_id' => ['required', 'integer', 'exists:card_types,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:500'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $actor = $this->agent();
        $cardType = CardType::query()->with('application')
            ->where('status', 'active')
            ->where('default_agent_price_cents', '>=', 0)
            ->findOrFail($validated['card_type_id']);
        abort_unless($cardType->application?->status === 'active', 404);
        abort_unless(
            $this->canAccessApplication($actor, (int) $cardType->application_id)
            && $this->canAccessCardType($actor, (int) $cardType->getKey()),
            404,
        );
        $quantity = (int) $validated['quantity'];
        $unitPrice = $this->agentUnitPrice($actor, $cardType);
        $total = $unitPrice * $quantity;

        $result = DB::transaction(function () use ($actor, $cardType, $quantity, $unitPrice, $total, $validated): array {
            $agent = Administrator::query()->lockForUpdate()->findOrFail($actor->getKey());
            if ((int) $agent->agent_balance_cents < $total) {
                throw ValidationException::withMessages(['quantity' => '当前代理余额不足，请联系平台管理员充值。']);
            }

            $generated = $this->generator->generate(
                $cardType,
                $quantity,
                $agent,
                $validated['note'] ?? '代理余额购卡',
                'sale',
                $agent->username,
            );
            CardOperationLogger::updateCards($generated['batch']->cards()->getQuery(), ['status' => 'issued', 'issued_at' => now(), 'updated_at' => now()]);

            $agent->decrement('agent_balance_cents', $total);
            $agent->refresh();
            AgentTransaction::query()->create([
                'public_id' => (string) Str::ulid(),
                'agent_id' => $agent->getKey(),
                'type' => 'card_purchase',
                'amount_cents' => -$total,
                'balance_after_cents' => $agent->agent_balance_cents,
                'reference_type' => 'card_batch',
                'reference_id' => (string) $generated['batch']->public_id,
                'note' => $validated['note'] ?? null,
                'metadata' => [
                    'card_type_id' => $cardType->getKey(),
                    'card_codes' => collect($generated['credentials'])->pluck('code')->values()->all(),
                    'quantity' => $quantity,
                    'unit_price_cents' => $unitPrice,
                    'issue_mode' => 'immediate',
                ],
            ]);

            return $generated;
        }, 3);

        $this->audit->record(new AuditEvent(
            action: 'agent.cards_purchased',
            targetType: 'card_batch',
            targetId: (string) $result['batch']->public_id,
            applicationId: (int) $cardType->application_id,
            after: [
                'quantity' => $quantity,
                'total_cents' => $total,
                'issue_mode' => 'immediate',
                'application_name' => $cardType->application?->name,
                'card_type_name' => $cardType->name,
            ],
            actorRole: 'agent',
        ), $request);

        return redirect()->route('agent.cards.purchase')
            ->with('success', '购卡成功，卡号仅在本次页面展示。')
            ->with('agent_generated_cards', $result['credentials'])
            ->with('agent_generated_meta', [
                'application' => $cardType->application->name,
                'card_type' => $cardType->name,
                'quantity' => $quantity,
                'total' => $total,
            ]);
    }

    public function queryCards(Request $request): View
    {
        $agent = $this->agent();
        $keyword = trim((string) $request->query('keyword', ''));
        $query = Card::query()
            ->with(['application', 'cardType', 'batch'])
            ->latest('id');

        if ($keyword === '') {
            $query->whereRaw('1 = 0');
        } else {
            $this->applyCardKeyword($query, $keyword);
        }

        return view('agent.tools.query', [
            ...$this->layout($agent),
            'keyword' => $keyword,
            'cards' => $query->paginate(20)->withQueryString(),
        ]);
    }

    private function cardRenewable(Card $card, ?CardType $type): bool
    {
        return $type !== null && ! $type->trashed() && $type->status === 'active'
            && (int) $type->application_id === (int) $card->application_id
            && $type->benefit_kind === 'duration' && $type->duration_seconds > 0
            && $type->agentSalesEnabled()
            && $card->application?->status === 'active' && $card->application->mode === 'card_login'
            && $card->activated_at !== null && $card->expires_at !== null
            && in_array($card->status, ['active', 'expired'], true)
            && ! $card->card_is_frozen && $card->revoked_at === null
            && ! in_array($card->user_status, ['frozen', 'revoked'], true);
    }

    private function renewCard(Request $request, Administrator $actor, Card $original): RedirectResponse
    {
        $quote = $request->validate([
            'renewal_id' => ['required', 'ulid'],
            'renewal_price_cents' => ['required', 'integer', 'min:0'],
            'renewal_seconds' => ['required', 'integer', 'min:1'],
        ]);
        $renewed = DB::transaction(function () use ($actor, $original, $quote): bool {
            $agent = Administrator::query()->lockForUpdate()->findOrFail($actor->getKey());
            $card = $this->ownedCardsQuery($agent)->with('application')
                ->lockForUpdate()->findOrFail($original->getKey());

            $existing = AgentTransaction::query()->where('public_id', $quote['renewal_id'])->first();
            if ($existing) {
                abort_unless((int) $existing->agent_id === (int) $agent->getKey()
                    && $existing->type === 'card_renewal' && $existing->reference_id === $card->public_id, 409);

                return false;
            }

            $type = CardType::query()->lockForUpdate()->find($card->card_type_id);
            if (! $this->cardRenewable($card, $type)) {
                throw ValidationException::withMessages(['action' => '这张卡目前不能续费。']);
            }
            $price = $this->agentRenewalPrice($agent, $type);
            $seconds = (int) $type->duration_seconds;
            if ($price !== (int) $quote['renewal_price_cents'] || $seconds !== (int) $quote['renewal_seconds']) {
                throw ValidationException::withMessages(['action' => '续费价格或期限已变化，请刷新卡管理页面后重新确认。']);
            }
            if ((int) $agent->agent_balance_cents < $price) {
                throw ValidationException::withMessages(['action' => '代理余额不足，未扣点。']);
            }

            $at = CarbonImmutable::now();
            $paused = $card->isTimerPaused($at);
            $previousExpiry = $card->expires_at;
            if (! $paused) {
                $card->resumeTimer($at);
            }
            // Keep the original pause deadline: renewal must not grant a fresh pause window.
            $anchor = $paused ? $card->timer_paused_at : $at;
            $base = $card->expires_at->gt($anchor) ? $card->expires_at : $anchor;
            $expiry = $base->addSeconds($seconds);
            if ($expiry->year > 9999) {
                throw ValidationException::withMessages(['action' => '续费后的到期时间超出允许范围，未扣点。']);
            }
            $card->forceFill(['expires_at' => $expiry, 'status' => 'active'])->save();
            $agent->decrement('agent_balance_cents', $price);
            AgentTransaction::query()->create([
                'public_id' => $quote['renewal_id'],
                'agent_id' => $agent->getKey(),
                'type' => 'card_renewal',
                'amount_cents' => -$price,
                'balance_after_cents' => $agent->agent_balance_cents,
                'reference_type' => 'card',
                'reference_id' => $card->public_id,
                'note' => '卡密续费',
                'metadata' => [
                    'card_type_id' => $type->getKey(),
                    'seconds' => $seconds,
                    'before_expires_at' => $previousExpiry->toIso8601String(),
                    'after_expires_at' => $expiry->toIso8601String(),
                    'timer_paused' => $paused,
                ],
            ]);

            return true;
        }, 3);

        return back()->with('success', $renewed ? '续费成功，已扣除代理余额。' : '这笔续费已处理，未重复扣点。');
    }

    public function unbind(): RedirectResponse
    {
        return redirect()->route('agent.cards.index');
    }

    public function freeze(): RedirectResponse
    {
        return redirect()->route('agent.cards.index');
    }

    public function unfreeze(): RedirectResponse
    {
        return redirect()->route('agent.cards.index');
    }

    public function finance(): View
    {
        $agent = $this->agent();
        $transactions = $agent->agentTransactions()->latest()->paginate(20);
        $cardPublicIds = collect($transactions->items())
            ->filter(fn (AgentTransaction $transaction): bool => $transaction->reference_type === 'card')
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values();
        $cardCodes = Card::query()
            ->whereIn('public_id', $cardPublicIds)
            ->get(['public_id', 'code_ciphertext'])
            ->mapWithKeys(fn (Card $card): array => [(string) $card->public_id => (string) $card->code_ciphertext]);
        $batchPublicIds = collect($transactions->items())
            ->filter(fn (AgentTransaction $transaction): bool => $transaction->reference_type === 'card_batch')
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values();
        $batchCardCodes = CardBatch::query()
            ->with('cards:id,batch_id,code_ciphertext')
            ->whereIn('public_id', $batchPublicIds)
            ->get(['id', 'public_id'])
            ->mapWithKeys(fn (CardBatch $batch): array => [
                (string) $batch->public_id => $batch->cards->pluck('code_ciphertext')->map(strval(...))->values()->all(),
            ]);
        $transactions->getCollection()->each(function (AgentTransaction $transaction) use ($cardCodes, $batchCardCodes): void {
            $metadataCode = (string) ($transaction->metadata['card_code'] ?? '');
            $metadataCodes = collect($transaction->metadata['card_codes'] ?? [])
                ->filter(fn ($code): bool => is_string($code) && $code !== '')
                ->values()
                ->all();
            $codes = match ($transaction->reference_type) {
                'card' => $metadataCode !== ''
                    ? [$metadataCode]
                    : array_filter([$cardCodes[(string) $transaction->reference_id] ?? null]),
                'card_batch' => $metadataCodes !== []
                    ? $metadataCodes
                    : ($batchCardCodes[(string) $transaction->reference_id] ?? []),
                default => [],
            };
            $transaction->setAttribute(
                'card_reference_codes',
                array_values($codes),
            );
        });

        return view('agent.finance', [
            ...$this->layout($agent),
            'transactions' => $transactions,
        ]);
    }

    private function deleteOwnedCard(Card $card, Request $request): string
    {
        $agentId = $this->agent()->getKey();

        return DB::transaction(function () use ($card, $request, $agentId): string {
            $agent = Administrator::query()->lockForUpdate()->findOrFail($agentId);
            $lockedCard = $this->ownedCardsQuery($agent)->lockForUpdate()->findOrFail($card->getKey());
            $lockedCard->loadMissing(['batch', 'cardType']);
            if ($lockedCard->status === 'revoked') {
                return $lockedCard->code_ciphertext.'：卡密原本已删除';
            }
            if (! $this->purchasedByAgent($agent, $lockedCard)) {
                throw ValidationException::withMessages(['action' => '管理员移交的卡密不能删除退款。']);
            }
            if ($error = $this->agentCardDeleteError($lockedCard)) {
                throw ValidationException::withMessages(['action' => $error]);
            }

            $refundCents = $this->agentCardRefundCents($agent, $lockedCard);
            if ($refundCents <= 0) {
                throw ValidationException::withMessages(['action' => '未找到可退款的实际购卡扣款，请联系管理员核对。']);
            }
            $alreadyRefunded = AgentTransaction::query()
                ->where('agent_id', $agent->getKey())
                ->where('type', 'card_refund')
                ->where('reference_type', 'card')
                ->where('reference_id', (string) $lockedCard->public_id)
                ->exists();

            $lockedCard->forceFill([
                'status' => 'revoked',
                'user_status' => 'revoked',
                'revoked_at' => now(),
            ])->save();
            $this->closeCardSessions($lockedCard);

            $refunded = false;
            if ($refundCents > 0 && ! $alreadyRefunded) {
                $agent->increment('agent_balance_cents', $refundCents);
                $agent->refresh();
                AgentTransaction::query()->create([
                    'public_id' => (string) Str::ulid(),
                    'agent_id' => $agent->getKey(),
                    'type' => 'card_refund',
                    'amount_cents' => $refundCents,
                    'balance_after_cents' => $agent->agent_balance_cents,
                    'reference_type' => 'card',
                    'reference_id' => (string) $lockedCard->public_id,
                    'note' => '删除卡密退回制卡金额',
                    'metadata' => [
                        'batch_public_id' => $lockedCard->batch?->public_id,
                        'card_code' => (string) $lockedCard->code_ciphertext,
                        'unit_price_cents' => $refundCents,
                    ],
                ]);
                $refunded = true;
            }

            $this->audit->record(new AuditEvent(
                action: 'agent.card_delete',
                targetType: 'card',
                targetId: (string) $lockedCard->public_id,
                applicationId: (int) $lockedCard->application_id,
                after: [
                    'refunded' => $refunded,
                    'refund_cents' => $refunded ? $refundCents : 0,
                ],
                actorRole: 'agent',
            ), $request);

            return $refunded
                ? $lockedCard->code_ciphertext.'：卡密已删除，已退回制卡金额 '.number_format($refundCents / 100, 2).' 元'
                : $lockedCard->code_ciphertext.'：卡密已删除，用户无法继续登录';
        }, 3);
    }

    private function agentCardRefundCents(Administrator $agent, Card $card): int
    {
        $card->loadMissing(['batch', 'cardType']);
        $purchase = AgentTransaction::query()
            ->where('agent_id', $agent->getKey())
            ->where('type', 'card_purchase')
            ->where('reference_type', 'card_batch')
            ->where('reference_id', (string) ($card->batch?->public_id ?? ''))
            ->latest('id')
            ->first();
        if ($purchase instanceof AgentTransaction) {
            return max(0, (int) ($purchase->metadata['unit_price_cents'] ?? 0));
        }

        // Never invent a refund from today's price without an original debit.
        return 0;
    }

    private function agentCardDeleteError(Card $card): ?string
    {
        if ($card->agentDeleteEligible()) {
            return null;
        }

        if (in_array($card->status, ['expired', 'consumed'], true) || $card->expires_at?->lte(now())) {
            return '已使用完或已到期的卡密不能删除退款。';
        }

        return '仅支持未激活或激活未满 24 小时且仍有效的自购卡退款。';
    }

    private function freezeOwnedCard(Card $card, Request $request): string
    {
        if ($this->cardIsActivated($card)) {
            return $this->freezeActivatedCard($card, $request);
        }
        if ($card->card_is_frozen) {
            app(CardOperationLogger::class)->record($card, $card, 'unchanged');

            return $card->code_ciphertext.'：未激活卡密原本已封卡';
        }
        $card->forceFill(['card_is_frozen' => true, 'frozen_at' => now()])->save();
        $this->audit->record(new AuditEvent(
            action: 'agent.card_freeze',
            targetType: 'card',
            targetId: (string) $card->public_id,
            applicationId: (int) $card->application_id,
            actorRole: 'agent',
        ), $request);

        return $card->code_ciphertext.'：未激活卡密已封卡';
    }

    private function freezeActivatedCard(Card $card, Request $request): string
    {
        $at = CarbonImmutable::now()->startOfSecond();
        if ($card->user_status === 'frozen' && $card->card_is_frozen) {
            $this->closeCardSessions($card);
            app(CardOperationLogger::class)->record($card, $card, 'unchanged');

            return $card->code_ciphertext.'：用户原本已冻结，冻结起点未重置';
        }
        if ($card->user_status !== 'frozen'
            && ($card->status !== 'active' || $card->application?->status !== 'active'
                || $card->expires_at === null || $card->timerRemainingSeconds($at) <= 0)) {
            throw ValidationException::withMessages(['action' => '请先续费有效的卡密，再冻结使用时间。']);
        }

        $card->forceFill([
            'card_is_frozen' => true,
            'frozen_at' => $card->card_is_frozen ? ($card->frozen_at ?? $at) : $at,
            'user_status' => 'frozen',
            'user_frozen_at' => $card->user_status === 'frozen' ? ($card->user_frozen_at ?? $at) : $at,
        ])->save();
        $this->closeCardSessions($card);
        $this->audit->record(new AuditEvent(
            action: 'agent.user_freeze',
            targetType: 'card',
            targetId: (string) $card->public_id,
            applicationId: (int) $card->application_id,
            after: [
                'expires_at' => $card->expires_at?->toIso8601String(),
                'frozen_at' => $card->user_frozen_at?->toIso8601String(),
                'remaining_seconds' => $card->timerRemainingSeconds($at),
            ],
            actorRole: 'agent',
        ), $request);

        return $card->code_ciphertext.'：用户已冻结，现有登录已注销，解冻时补回冻结期间时长';
    }

    private function unfreezeOwnedCard(Card $card, Request $request): string
    {
        $changed = false;
        $creditedSeconds = 0;
        $at = CarbonImmutable::now()->startOfSecond();
        // Only software-user freeze stops an activated user's authorization.
        // A used card's card-only seal must not create a free time grant.
        if ($this->cardIsActivated($card) && $card->user_status === 'frozen'
            && $card->user_frozen_at !== null && $card->expires_at !== null) {
            $frozenAt = CarbonImmutable::instance($card->user_frozen_at);
            $elapsed = max(0, $at->getTimestamp() - $frozenAt->getTimestamp());
            // A timer's own pause already credits the overlapping interval.
            // Keep that pause and its original deadline; credit only the part
            // not covered by it, including time after a finite pause deadline.
            $timerCredit = max(0,
                ($card->effectiveExpiresAt($at)?->getTimestamp() ?? 0)
                - ($card->effectiveExpiresAt($frozenAt)?->getTimestamp() ?? 0),
            );
            $creditedSeconds = max(0, $elapsed - $timerCredit);
            $expiry = $card->expires_at->addSeconds($creditedSeconds);
            if ($expiry->year > 9999) {
                throw ValidationException::withMessages(['action' => '解冻后的到期时间超出允许范围。']);
            }
            $card->forceFill(['expires_at' => $expiry]);
            if ($card->status === 'expired' && $card->effectiveExpiresAt($at)?->gt($at)) {
                $card->forceFill(['status' => 'active']);
            }
        }
        if ($card->card_is_frozen) {
            $card->forceFill(['card_is_frozen' => false, 'frozen_at' => null]);
            $changed = true;
        }
        if ($this->cardIsActivated($card) && $card->user_status === 'frozen') {
            $card->forceFill(['user_status' => 'active', 'user_frozen_at' => null]);
            $changed = true;
        }
        if (! $changed) {
            app(CardOperationLogger::class)->record($card, $card, 'unchanged');

            return $card->code_ciphertext.'：当前未冻结，到期时间未改动';
        }
        $card->save();
        $this->audit->record(new AuditEvent(
            action: $this->cardIsActivated($card) ? 'agent.user_unfreeze' : 'agent.card_unfreeze',
            targetType: 'card',
            targetId: (string) $card->public_id,
            applicationId: (int) $card->application_id,
            after: [
                'expires_at' => $card->expires_at?->toIso8601String(),
                'freeze_credited_seconds' => $creditedSeconds,
            ],
            actorRole: 'agent',
        ), $request);

        return $this->cardIsActivated($card)
            ? $card->code_ciphertext.'：用户已解冻，已补回冻结期间时长'
            : $card->code_ciphertext.'：未激活卡密已解封';
    }

    private function unbindOwnedCard(Card $card, Request $request, bool $deductTime): string
    {
        $values = [
            'bound_device_ciphertext' => null,
            'bound_device_mask' => null,
        ];
        $seconds = (int) ($card->application?->rebindDeductionSeconds() ?? 0);
        $deducted = false;
        if ($deductTime && $seconds > 0 && $card->expires_at) {
            $values['expires_at'] = $card->expires_at->copy()->subSeconds($seconds);
            $deducted = true;
        }
        $card->forceFill($values)->save();
        $this->closeCardSessions($card);
        $this->audit->record(new AuditEvent(
            action: 'agent.card_binding_updated',
            targetType: 'card',
            targetId: (string) $card->public_id,
            applicationId: (int) $card->application_id,
            after: [
                'binding_cleared' => true,
                'time_deducted' => $deducted,
                'expires_at' => $card->expires_at?->toIso8601String(),
            ],
            actorRole: 'agent',
        ), $request);

        if ($deductTime && ! $deducted) {
            return '设备绑定已解除，当前软件未配置解绑扣时。';
        }

        return $deducted ? '设备绑定已解除，并已扣除解绑时间。' : '设备绑定已解除，未扣除时间。';
    }

    private function rebindDeductionLabel(?Application $application): string
    {
        $seconds = (int) ($application?->rebindDeductionSeconds() ?? 0);
        if ($seconds <= 0) {
            return '当前软件未配置解绑扣时';
        }
        $value = (int) ($application->rebind_deduction_value ?? 0);
        $unit = ['minute' => '分钟', 'hour' => '小时', 'day' => '天', 'month' => '月', 'year' => '年'][$application->rebind_deduction_unit ?? 'hour'] ?? '小时';

        return '解绑扣时 '.$value.$unit;
    }

    private function cardIsActivated(Card $card): bool
    {
        return $card->activated_at !== null || $card->status === 'active';
    }

    private function closeCardSessions(Card $card): void
    {
        ApplicationClientSession::query()
            ->where('card_id', $card->getKey())
            ->where('status', 'active')
            ->update([
                'status' => 'logged_out',
                'logged_out_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function applyCardKeyword(Builder $query, string $keyword): void
    {
        $tokens = preg_split('/[\s,;]+/', trim($keyword), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return;
        }

        $query->where(function (Builder $inner) use ($tokens): void {
            foreach ($tokens as $token) {
                if (strlen($token) <= 4) {
                    $inner->orWhere('code_last4', $token);
                    if ($token !== strtoupper($token)) {
                        $inner->orWhere('code_last4', strtoupper($token));
                    }

                    continue;
                }
                $inner->orWhere('code_lookup_hash', $this->credentialHasher->lookupHash($token));
            }
        });
    }

    private function ownedCardsQuery(Administrator $agent): Builder
    {
        return Card::query()->where('cards.owner_agent_id', $agent->getKey());
    }

    /**
     * Batches this agent paid for. Cards handed over by an administrator are
     * managed by the agent but were never bought, so they cannot be refunded.
     *
     * @param  iterable<Card>  $cards
     * @return list<int>
     */
    private function purchasedBatchIds(Administrator $agent, iterable $cards): array
    {
        $batchIds = collect($cards)->pluck('batch_id')->filter()->unique()->values();
        if ($batchIds->isEmpty()) {
            return [];
        }

        return CardBatch::query()->whereKey($batchIds)
            ->where('created_by_administrator_id', $agent->getKey())
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function purchasedByAgent(Administrator $agent, Card $card): bool
    {
        return $this->purchasedBatchIds($agent, [$card]) !== [];
    }

    private function ensureOwnedCard(Administrator $agent, Card $card): void
    {
        abort_unless($this->ownedCardsQuery($agent)->whereKey($card->getKey())->exists(), 404);
    }

    private function limitToAssignedApplications(Builder $query, Administrator $agent, string $column = 'application_id'): void
    {
        if ($agent->agent_all_applications === false) {
            $query->whereIn($column, $agent->agentApplications()->pluck('applications.id'));
        }
    }

    private function canAccessApplication(Administrator $agent, int $applicationId): bool
    {
        return $agent->agent_all_applications !== false
            || $agent->agentApplications()->whereKey($applicationId)->exists();
    }

    private function limitToAssignedCardTypes(Builder $query, Administrator $agent): void
    {
        if ($agent->agent_all_applications === false) {
            $query->whereIn('id', $agent->agentCardTypes()->pluck('card_types.id'));
        }
    }

    private function canAccessCardType(Administrator $agent, int $cardTypeId): bool
    {
        return $agent->agent_all_applications !== false
            || $agent->agentCardTypes()->whereKey($cardTypeId)->exists();
    }

    private function agentUnitPrice(Administrator $agent, CardType $type): int
    {
        return $this->discountedPrice($agent, $type->basePriceCents());
    }

    private function agentRenewalPrice(Administrator $agent, CardType $type): int
    {
        return $this->discountedPrice($agent, $type->renewal_price_cents ?? $type->basePriceCents());
    }

    private function discountedPrice(Administrator $agent, int $basePrice): int
    {
        $basisPoints = min(10000, max(1, (int) ($agent->agent_discount_basis_points ?: 10000)));

        return (int) round($basePrice * $basisPoints / 10000);
    }

    /** @return array<string, mixed> */
    private function layout(Administrator $agent): array
    {
        return ['appName' => $this->installation->applicationName(), 'agent' => $agent];
    }

    private function agent(): Administrator
    {
        $agent = Auth::guard('agent')->user();
        abort_unless($agent instanceof Administrator, 401);

        return $agent;
    }
}
