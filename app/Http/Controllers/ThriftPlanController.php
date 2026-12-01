<?php

namespace App\Http\Controllers;

use App\Enums\ThriftPlanStatus;
use App\Enums\UserType;
use App\Http\Requests\PlanTransitionRequest;
use App\Http\Requests\StoreThriftPlanRequest;
use App\Http\Requests\UpdateThriftPlanRequest;
use App\Models\BusinessProfile;
use App\Models\CustomerProfile;
use App\Models\PlanOperationAttempt;
use App\Models\PlanTermsRevision;
use App\Models\ThriftPlan;
use App\Models\User;
use App\Services\PlanClosureBlockerReadService;
use App\Services\PlanEstimateService;
use App\Services\PlanFeeHistoryReadService;
use App\Services\PlanFinancialActivityReadService;
use App\Services\PlanFundingReadService;
use App\Services\PlanSavingsReadService;
use App\Services\RegistrationFeeService;
use App\Services\ResourceScopeService;
use App\Services\ThriftPlanService;
use App\Support\MoneyFormatter;
use App\Support\Toast;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ThriftPlanController extends Controller
{
    public function index(Request $request, ResourceScopeService $scopeService, PlanFundingReadService $fundingReader, PlanFeeHistoryReadService $feeReader, PlanSavingsReadService $savingsReader, PlanFinancialActivityReadService $activityReader): Response
    {
        /** @var User $viewer */
        $viewer = $request->user();
        if ($viewer->user_type !== UserType::Customer) {
            Gate::authorize('viewAny', CustomerProfile::class);
        }

        $filters = $this->directoryFilters($request, $viewer);

        $query = ThriftPlan::query()
            ->whereIn('customer_profile_id', $scopeService->forCustomers($viewer)->select('customer_profiles.id'))
            ->with(['customerProfile.user', 'customerProfile.currentAssignment.agentProfile.user', 'termsRevisions.feeSnapshot'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (filled($filters['agent'] ?? null)) {
            $query->whereHas('customerProfile.currentAssignment.agentProfile', fn (Builder $agentQuery): Builder => $agentQuery
                ->where('agent_id', $filters['agent']));
        }
        if (filled($filters['start_from'] ?? null) || filled($filters['start_to'] ?? null)) {
            $query->whereHas('termsRevisions', function (Builder $termsQuery) use ($filters): void {
                $termsQuery->whereColumn('revision', 'thrift_plans.current_terms_revision');
                if (filled($filters['start_from'] ?? null)) {
                    $termsQuery->where('start_date', '>=', $filters['start_from']);
                }
                if (filled($filters['start_to'] ?? null)) {
                    $termsQuery->where('start_date', '<=', $filters['start_to']);
                }
            });
        }

        if (($filters['backdated'] ?? null) === '1') {
            $query->whereHas('termsRevisions', fn (Builder $termsQuery): Builder => $termsQuery
                ->whereColumn('revision', 'thrift_plans.current_terms_revision')
                ->whereNotNull('created_local_date')
                ->whereColumn('start_date', '<', 'created_local_date'));
        }

        $status = $filters['status'] ?? null;
        if (filled($status) && $status !== 'all') {
            $query->where('status', $status);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery->where('plan_id', 'like', "%{$search}%")
                    ->orWhereHas('customerProfile', function (Builder $customerQuery) use ($search): void {
                        $customerQuery->where('customer_id', 'like', "%{$search}%")
                            ->orWhereHas('user', fn (Builder $userQuery) => $userQuery->where('name', 'like', "%{$search}%"));
                    })
                    ->orWhereHas('termsRevisions', fn (Builder $revisionQuery) => $revisionQuery->where('name', 'like', "%{$search}%"));
            });
        }

        $plans = $query->paginate((int) ($filters['per_page'] ?? 25))->withQueryString();
        $funding = $fundingReader->readMany($viewer, array_values($plans->getCollection()->map(fn (ThriftPlan $plan): string => $plan->plan_id)->all()));
        $feeSummaries = $feeReader->readMany($viewer, array_values($plans->getCollection()->all()));
        $savings = $savingsReader->readMany($viewer, array_values($plans->getCollection()->all()));
        $activity = $activityReader->readMany($viewer, array_values($plans->getCollection()->all()));
        $plans->through(function (ThriftPlan $plan) use ($viewer, $funding, $fundingReader, $feeSummaries, $feeReader, $savings, $savingsReader, $activity, $activityReader): array {
            $revision = $this->currentRevision($plan);
            $agent = $plan->customerProfile->currentAssignment?->agentProfile;
            $fee = $revision?->feeSnapshot;

            return [
                'id' => $plan->plan_id,
                'name' => $revision === null ? 'Daily thrift plan' : $revision->name,
                'customer' => [
                    'id' => $plan->customerProfile->customer_id,
                    'name' => $plan->customerProfile->user->name ?? 'Customer',
                    'status' => $plan->customerProfile->operational_status->displayName(),
                ],
                'agent' => $viewer->user_type === UserType::Customer || $agent === null ? null : [
                    'id' => $agent->agent_id, 'name' => $agent->user->name,
                ],
                'timezone' => $revision?->timezone,
                'currency' => $revision?->currency,
                'fee' => $fee === null ? null : ['name' => $fee->name, 'amount' => $fee->formattedAmount(),
                    'description' => $fee->customer_description],
                'fee_actuals' => $feeSummaries[$plan->plan_id] ?? $feeReader->unavailable(),
                'savings_summary' => $savings[$plan->plan_id] ?? $savingsReader->unavailableSummary(),
                'posted_activity' => $activity[$plan->plan_id] ?? $activityReader->unavailableSummary(),
                'status' => $plan->status->value,
                'status_label' => $plan->status->displayName(),
                'terms_revision' => $plan->current_terms_revision,
                'contribution_amount' => $revision === null ? null : MoneyFormatter::formatNaira($revision->contribution_amount_kobo),
                'start_date' => $revision?->start_date,
                'backdated' => $revision?->isBackdated() ?? false,
                'scheduled_end_date' => $revision === null ? null : $this->scheduledEndDate($revision),
                'financials' => $funding[$plan->plan_id] ?? $fundingReader->unavailable(),
                'can_manage' => Gate::forUser($viewer)->allows('managePlan', $plan->customerProfile),
                'created_at' => $plan->created_at?->toDateString(),
                'updated_at' => $plan->updated_at?->toDateString(),
            ];
        });

        return Inertia::render('plans/Index', [
            'plans' => $plans,
            'directory_context' => [...$filters, 'per_page' => $plans->perPage(), 'page' => $plans->currentPage()],
            'filters' => [
                'search' => $filters['search'] ?? '',
                'status' => $filters['status'] ?? '',
                'per_page' => (int) ($filters['per_page'] ?? 25),
                'start_from' => $filters['start_from'] ?? '',
                'start_to' => $filters['start_to'] ?? '',
                'agent' => $filters['agent'] ?? '',
                'backdated' => $filters['backdated'] ?? '',
            ],
            'viewer_type' => $viewer->user_type->value,
        ]);
    }

    public function create(
        Request $request,
        string $customer,
        ResourceScopeService $scopeService,
        RegistrationFeeService $feeService,
        ThriftPlanService $planService,
    ): Response {
        /** @var User $actor */
        $actor = $request->user();
        $customerProfile = $scopeService->forCustomers($actor)
            ->where('customer_id', $customer)
            ->with(['user', 'currentAssignment'])
            ->first();
        if ($customerProfile === null) {
            abort(404, 'Record unavailable.');
        }
        Gate::authorize('managePlan', $customerProfile);
        $this->rejectUnsupportedQuery($request, [
            'preview', 'name', 'amount_ngn', 'start_date', 'contribution_days',
            'customer_visible_notes', 'fee_rule_id', 'predecessor_plan_id', 'backdate_reason', 'carry_over_ngn',
        ]);

        $business = BusinessProfile::current();
        if (! in_array($business->timezone, timezone_identifiers_list(), true)) {
            throw ValidationException::withMessages(['timezone' => ['The configured business timezone is not a valid IANA timezone.']]);
        }
        $feeOptions = $feeService->getCurrentPlanOptions();
        $predecessorId = $request->validate(['predecessor_plan_id' => ['nullable', 'string', 'max:32']])['predecessor_plan_id'] ?? null;
        $today = CarbonImmutable::now($business->timezone)->toDateString();
        $previous = $this->renewalDefaults($customerProfile->id, $predecessorId, $feeOptions->pluck('id')->all());
        $form = [
            'name' => (string) $request->query('name', $previous['name'] ?? ($predecessorId ? 'Renewed daily thrift plan' : 'Daily thrift plan')),
            'amount_ngn' => (string) $request->query('amount_ngn', $previous['amount_ngn'] ?? ''),
            'start_date' => (string) $request->query('start_date', $today),
            'contribution_days' => (string) $request->query('contribution_days', $previous['contribution_days'] ?? '30'),
            'customer_visible_notes' => (string) $request->query('customer_visible_notes', ''),
            'fee_rule_id' => (string) $request->query('fee_rule_id', $previous['fee_rule_id'] ?? ($feeOptions->first()->id ?? '')),
            'backdate_reason' => (string) $request->query('backdate_reason', ''),
        ];

        $preview = null;
        if ($request->boolean('preview')) {
            $validated = $request->validate([
                'name' => ['required', 'string', 'min:1', 'max:100'],
                'amount_ngn' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?\z/'],
                'start_date' => ['required', 'date_format:Y-m-d'],
                'contribution_days' => ['required', 'integer', 'between:1,366'],
                'customer_visible_notes' => ['nullable', 'string', 'max:2000'],
                'fee_rule_id' => ['required', 'integer', 'min:1'],
                'predecessor_plan_id' => ['nullable', 'string', 'max:32'],
                'backdate_reason' => ['nullable', 'string', 'max:500'],
            ]);
            $preview = $planService->preview($actor, $customerProfile, $validated);
            $form = [
                ...$form,
                'name' => $validated['name'],
                'amount_ngn' => $validated['amount_ngn'],
                'start_date' => $validated['start_date'],
                'contribution_days' => (string) $validated['contribution_days'],
                'customer_visible_notes' => $validated['customer_visible_notes'] ?? '',
                'fee_rule_id' => (string) $validated['fee_rule_id'],
                'backdate_reason' => $validated['backdate_reason'] ?? '',
            ];
        }

        return Inertia::render('plans/Create', [
            'customer' => [
                'id' => $customerProfile->customer_id,
                'name' => $customerProfile->user->name ?? 'Customer',
                'status' => $customerProfile->operational_status->value,
                'version' => $customerProfile->version,
                'assignment_version' => $customerProfile->currentAssignment?->version,
            ],
            'business' => ['timezone' => $business->timezone, 'version' => $business->version],
            'fee_options' => $feeOptions->map(fn ($rule): array => [
                'id' => $rule->id,
                'version' => $rule->version,
                'name' => $rule->name,
                'formatted_amount' => $rule->formattedAmount(),
                'model' => $rule->model->value,
                'timing' => $rule->timing->value,
                'customer_description' => $rule->customer_description,
            ])->values(),
            'form' => $form,
            'preview' => $preview,
            'today' => $today,
            'attempt_reference' => (string) Str::uuid(),
            'predecessor_plan_id' => $predecessorId,
            'carry_over_ngn' => $request->validate(['carry_over_ngn' => ['nullable', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?\z/']])['carry_over_ngn'] ?? null,
        ]);
    }

    public function store(
        StoreThriftPlanRequest $request,
        string $customer,
        ResourceScopeService $scopeService,
        ThriftPlanService $planService,
    ): RedirectResponse {
        /** @var User $actor */
        $actor = $request->user();
        $customerProfile = $scopeService->forCustomers($actor)->where('customer_id', $customer)->first();
        if ($customerProfile === null) {
            abort(404, 'Record unavailable.');
        }
        Gate::authorize('managePlan', $customerProfile);

        $data = $request->validated();
        $carryOver = $data['carry_over_ngn'] ?? null;
        unset($data['carry_over_ngn']);
        $result = $planService->create($actor, $customerProfile, $data['attempt_reference'], $data);
        Toast::success('Plan created', $result['replayed'] ? 'Existing plan creation resolved.' : 'Daily thrift plan created.');

        if ($carryOver !== null && $result['plan']->status === ThriftPlanStatus::Active
            && Gate::allows('recordCollection', $customerProfile)) {
            return to_route('customers.collections.create', [$customer, 'plan_id' => $result['plan']->plan_id, 'savings_ngn' => $carryOver]);
        }

        return to_route('plans.show', $result['plan']->plan_id);
    }

    public function show(Request $request, string $plan, ResourceScopeService $scopeService, PlanFundingReadService $fundingReader, PlanSavingsReadService $savingsReader, PlanFinancialActivityReadService $activityReader, PlanFeeHistoryReadService $feeReader, ThriftPlanService $planService, PlanClosureBlockerReadService $closureBlockers): Response
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $record = $this->scopedPlan($scopeService, $viewer, $plan);
        Gate::authorize('view', $record->customerProfile);
        $directoryContext = $this->directoryFilters($request, $viewer, true);
        $feePagination = $request->validate([
            'fee_page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'fee_per_page' => ['nullable', 'integer', 'in:25,50,100'],
            'activity_page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'activity_per_page' => ['nullable', 'integer', 'in:25,50,100'],
        ]);
        $revision = $this->currentRevision($record);
        $canManage = Gate::forUser($viewer)->allows('managePlan', $record->customerProfile);
        $canCancel = $canManage && $planService->canCancelUnusedCycle($record);
        $hasSuccessor = $record->successor()->exists();
        $serializedPlan = $this->serializePlan($record, $viewer);
        $funding = $fundingReader->readDetail($viewer, $record);
        $serializedPlan['financial_summary'] = $funding['summary'];
        $serializedPlan['savings_summary'] = $savingsReader->read($viewer, $record);
        $serializedPlan['posted_activity'] = $activityReader->read($viewer, $record);
        $serializedPlan['posting_history'] = $activityReader->history($viewer, $record, (int) ($feePagination['activity_page'] ?? 1), (int) ($feePagination['activity_per_page'] ?? 25));
        $serializedPlan['fee_history'] = $feeReader->read($viewer, $record, (int) ($feePagination['fee_page'] ?? 1), (int) ($feePagination['fee_per_page'] ?? 25));
        if ($funding['slots'] !== null) {
            $serializedPlan['slots'] = $funding['slots'];
        }

        return Inertia::render('plans/Show', [
            'plan' => $serializedPlan,
            'directory_context' => $directoryContext,
            'customer' => [
                'id' => $record->customerProfile->customer_id,
                'name' => $record->customerProfile->user->name ?? 'Customer',
                'status' => $record->customerProfile->operational_status->value,
                'version' => $record->customerProfile->version,
                'assignment_version' => $record->customerProfile->currentAssignment?->version,
            ],
            'actions' => [
                'can_manage' => $canManage,
                'can_settle' => $canManage && config('collections.settlement_enabled', false),
                'can_edit' => $canManage && in_array($record->status, [ThriftPlanStatus::Active, ThriftPlanStatus::Paused], true),
                'can_pause' => $canManage && $record->status === ThriftPlanStatus::Active,
                'can_resume' => $canManage && $record->status === ThriftPlanStatus::Paused && $record->closure_pending_at === null
                    && app(ThriftPlanService::class)->canReclaimOpenSlot($record)
                    && $record->customerProfile->operational_status->value === 'active',
                'can_cancel' => $canCancel,
                'can_renew' => $canManage && (in_array($record->status, [ThriftPlanStatus::Cancelled, ThriftPlanStatus::Closed], true) || $record->isSettling()) && ! $hasSuccessor
                    && $record->customerProfile->operational_status->value === 'active',
                'closure_pending' => $record->closure_pending_at !== null,
                'settling' => $record->isSettling(),
            ],
            'closure_blockers' => $closureBlockers->read($viewer, $record),
            'attempt_reference' => (string) Str::uuid(),
        ]);
    }

    public function edit(
        Request $request,
        string $plan,
        ResourceScopeService $scopeService,
        RegistrationFeeService $feeService,
        ThriftPlanService $planService,
    ): Response {
        /** @var User $actor */
        $actor = $request->user();
        $record = $this->scopedPlan($scopeService, $actor, $plan);
        Gate::authorize('managePlan', $record->customerProfile);
        $revision = $this->currentRevision($record);
        if ($revision === null) {
            abort(404, 'Plan terms unavailable.');
        }
        $this->rejectUnsupportedQuery($request, [
            'preview', 'name', 'amount_ngn', 'start_date', 'contribution_days',
            'customer_visible_notes', 'fee_rule_id', 'reason', 'customer_explanation', 'backdate_reason',
        ]);

        $currentRule = $revision->feeSnapshot->feeRule;
        $options = $feeService->getCurrentPlanOptions()->map(fn ($rule): array => [
            'id' => $rule->id,
            'version' => $rule->version,
            'name' => $rule->name,
            'formatted_amount' => $rule->formattedAmount(),
            'model' => $rule->model->value,
            'timing' => $rule->timing->value,
            'customer_description' => $rule->customer_description,
        ])->values();
        if (! $options->contains(fn (array $option): bool => $option['id'] === $currentRule->id)) {
            $options->prepend([
                'id' => $currentRule->id,
                'version' => $currentRule->version,
                'name' => $currentRule->name.' (existing terms)',
                'formatted_amount' => $currentRule->formattedAmount(),
                'model' => $currentRule->model->value,
                'timing' => $currentRule->timing->value,
                'customer_description' => $currentRule->customer_description,
            ]);
        }

        $form = [
            'name' => $revision->name,
            'amount_ngn' => $this->amountInput($revision->contribution_amount_kobo),
            'start_date' => $revision->start_date,
            'contribution_days' => $revision->contribution_days,
            'customer_visible_notes' => $revision->customer_visible_notes ?? '',
            'fee_rule_id' => $currentRule->id,
            'fee_rule_version' => $currentRule->version,
            'reason' => (string) $request->query('reason', ''),
            'customer_explanation' => (string) $request->query('customer_explanation', ''),
            'backdate_reason' => (string) $request->query('backdate_reason', ''),
        ];
        $preview = null;
        if ($request->boolean('preview')) {
            $validated = $request->validate([
                'name' => ['required', 'string', 'min:1', 'max:100'],
                'amount_ngn' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?\z/'],
                'start_date' => ['required', 'date_format:Y-m-d'],
                'contribution_days' => ['required', 'integer', 'between:1,366'],
                'customer_visible_notes' => ['nullable', 'string', 'max:2000'],
                'fee_rule_id' => ['required', 'integer', 'min:1'],
                'reason' => ['nullable', 'string', 'max:500'],
                'customer_explanation' => ['nullable', 'string', 'max:500'],
                'backdate_reason' => ['nullable', 'string', 'max:500'],
            ]);
            $preview = $planService->previewRevision($actor, $record, $validated);
            $form = [
                ...$form,
                ...$validated,
                'contribution_days' => (int) $validated['contribution_days'],
                'fee_rule_version' => $preview['fee']['rule_version'],
            ];
        }

        return Inertia::render('plans/Edit', [
            'plan' => $this->serializePlan($record, $actor),
            'customer' => [
                'id' => $record->customerProfile->customer_id,
                'name' => $record->customerProfile->user->name ?? 'Customer',
                'version' => $record->customerProfile->version,
                'assignment_version' => $record->customerProfile->currentAssignment?->version,
            ],
            'business' => ['version' => BusinessProfile::current()->version],
            'form' => $form,
            'preview' => $preview,
            'today' => CarbonImmutable::now($revision->timezone)->toDateString(),
            'fee_options' => $options,
            'attempt_reference' => (string) Str::uuid(),
            'financial_terms_locked' => $planService->hasCycleActivity($record),
        ]);
    }

    public function update(
        UpdateThriftPlanRequest $request,
        string $plan,
        ResourceScopeService $scopeService,
        ThriftPlanService $planService,
    ): RedirectResponse {
        /** @var User $actor */
        $actor = $request->user();
        $record = $this->scopedPlan($scopeService, $actor, $plan);
        Gate::authorize('managePlan', $record->customerProfile);
        $data = $request->validated();
        $planService->revise($actor, $record, $data['attempt_reference'], $data);
        Toast::success('Plan updated', 'Plan terms updated.');

        return to_route('plans.show', $record->plan_id);
    }

    public function pause(
        PlanTransitionRequest $request,
        string $plan,
        ResourceScopeService $scopeService,
        ThriftPlanService $planService,
    ): RedirectResponse {
        return $this->applyTransition($request, $plan, 'pause', $scopeService, $planService);
    }

    public function resume(
        PlanTransitionRequest $request,
        string $plan,
        ResourceScopeService $scopeService,
        ThriftPlanService $planService,
    ): RedirectResponse {
        return $this->applyTransition($request, $plan, 'resume', $scopeService, $planService);
    }

    public function cancel(
        PlanTransitionRequest $request,
        string $plan,
        ResourceScopeService $scopeService,
        ThriftPlanService $planService,
    ): RedirectResponse {
        return $this->applyTransition($request, $plan, 'cancel', $scopeService, $planService);
    }

    private function applyTransition(
        PlanTransitionRequest $request,
        string $plan,
        string $action,
        ResourceScopeService $scopeService,
        ThriftPlanService $planService,
    ): RedirectResponse {
        /** @var User $actor */
        $actor = $request->user();
        $record = $this->scopedPlan($scopeService, $actor, $plan);
        Gate::authorize('managePlan', $record->customerProfile);
        $data = $request->validated();
        $planService->transition($actor, $record, $action, $data['attempt_reference'], $data);
        Toast::success('Plan status updated', 'Plan status updated.');

        return to_route('plans.show', $record->plan_id);
    }

    /** @param array<int, string> $supportedFields */
    private function rejectUnsupportedQuery(Request $request, array $supportedFields): void
    {
        $unsupportedFields = array_diff(array_keys($request->query()), $supportedFields);
        if ($unsupportedFields === []) {
            return;
        }

        $errors = [];
        foreach ($unsupportedFields as $field) {
            $errors[$field] = "Field [{$field}] is not supported for this plan action.";
        }

        throw ValidationException::withMessages($errors);
    }

    public function showAttempt(Request $request, string $reference, ResourceScopeService $scopeService): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $attempt = PlanOperationAttempt::query()
            ->where('attempt_reference', $reference)
            ->where('user_id', $viewer->id)
            ->first();
        if ($attempt === null) {
            abort(404, 'Record unavailable.');
        }

        if ($attempt->status === 'committed') {
            $accessible = $scopeService->forCustomers($viewer)->whereKey($attempt->customer_profile_id)->exists();
            if (! $accessible) {
                abort(404, 'Record unavailable.');
            }
        }

        return response()->json([
            'status' => $attempt->status,
            'result' => $attempt->result_summary,
        ]);
    }

    private function scopedPlan(ResourceScopeService $scopeService, User $viewer, string $planId): ThriftPlan
    {
        $record = ThriftPlan::query()
            ->where('plan_id', $planId)
            ->whereIn('customer_profile_id', $scopeService->forCustomers($viewer)->select('customer_profiles.id'))
            ->with([
                'customerProfile.user',
                'customerProfile.currentAssignment',
                'termsRevisions.feeSnapshot.feeRule',
                'termsRevisions.feeSnapshot.obligation',
                'slots' => function (Relation $slotQuery): void {
                    $slotQuery->getQuery()->whereNotNull('active_ordinal')->orderBy('active_ordinal');
                },
                'lifecycleEvents.actor',
                'predecessor',
            ])
            ->first();
        if ($record === null) {
            abort(404, 'Record unavailable.');
        }

        return $record;
    }

    /**
     * The previous page's terms, used to pre-fill a new page. The fee rule is kept only while it is still offered.
     *
     * @param  list<int>  $offeredFeeRuleIds
     * @return array{name: string, amount_ngn: string, contribution_days: string, fee_rule_id: string|null}|null
     */
    private function renewalDefaults(int $customerProfileId, ?string $predecessorId, array $offeredFeeRuleIds): ?array
    {
        if ($predecessorId === null) {
            return null;
        }
        $predecessor = ThriftPlan::query()->where('plan_id', $predecessorId)->where('customer_profile_id', $customerProfileId)->first();
        $revision = $predecessor?->currentTermsRevision();
        if ($revision === null) {
            return null;
        }
        $feeRuleId = $revision->feeSnapshot?->fee_rule_id;

        return ['name' => $revision->name, 'amount_ngn' => $this->amountInput($revision->contribution_amount_kobo),
            'contribution_days' => (string) $revision->contribution_days,
            'fee_rule_id' => in_array($feeRuleId, $offeredFeeRuleIds, true) ? (string) $feeRuleId : null];
    }

    private function currentRevision(ThriftPlan $plan): ?PlanTermsRevision
    {
        return $plan->termsRevisions->firstWhere('revision', $plan->current_terms_revision);
    }

    private function scheduledEndDate(PlanTermsRevision $revision): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $revision->start_date, $revision->timezone)
            ->addDays($revision->contribution_days - 1)
            ->toDateString();
    }

    private function amountInput(int $amountKobo): string
    {
        return intdiv($amountKobo, 100).'.'.str_pad((string) ($amountKobo % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed> */
    private function directoryFilters(Request $request, User $viewer, bool $nested = false): array
    {
        $rules = [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:active,paused,completed,closed,cancelled,all'],
            'per_page' => ['nullable', 'integer', 'in:25,50,100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'start_from' => ['nullable', 'date_format:Y-m-d'],
            'start_to' => ['nullable', 'date_format:Y-m-d'],
            'agent' => ['nullable', 'string', 'max:100'],
            'backdated' => ['nullable', 'string', 'in:1'],
        ];
        $prefix = $nested ? 'directory.' : '';
        $validationRules = $nested ? ['directory' => ['nullable', 'array:'.implode(',', array_keys($rules))]] : [];
        foreach ($rules as $key => $rule) {
            $validationRules[$prefix.$key] = $rule;
        }
        $validated = $request->validate($validationRules);
        $filters = $nested ? ($validated['directory'] ?? []) : $validated;
        if (filled($filters['agent'] ?? null) && $viewer->user_type !== UserType::Admin) {
            abort(403);
        }
        if (filled($filters['start_from'] ?? null) && filled($filters['start_to'] ?? null)
            && $filters['start_to'] < $filters['start_from']) {
            throw ValidationException::withMessages([$prefix.'start_to' => ['Choose an end date on or after the start date.']]);
        }
        $filters = array_filter($filters, fn (mixed $value): bool => $value !== null && $value !== '');
        foreach (['per_page', 'page'] as $key) {
            if (isset($filters[$key])) {
                $filters[$key] = (int) $filters[$key];
            }
        }

        return $filters;
    }

    /** @return array<string, mixed> */
    private function serializePlan(ThriftPlan $plan, User $viewer): array
    {
        $currentRevision = $this->currentRevision($plan);
        $currentFeeSnapshot = $currentRevision?->feeSnapshot;
        $isCustomer = $viewer->user_type === UserType::Customer;

        return [
            'id' => $plan->plan_id,
            'status' => $plan->status->value,
            'status_label' => $plan->status->displayName(),
            'version' => $plan->version,
            'terms_revision' => $plan->current_terms_revision,
            'activity_started_at' => $plan->activity_started_at?->toIso8601String(),
            'customer' => [
                'id' => $plan->customerProfile->customer_id,
                'name' => $plan->customerProfile->user->name ?? 'Customer',
            ],
            'predecessor' => $plan->predecessor === null ? null : [
                'id' => $plan->predecessor->plan_id,
                'status' => $plan->predecessor->status->value,
            ],
            'current_terms' => $currentRevision === null ? null : [
                'name' => $currentRevision->name,
                'contribution_amount_kobo' => $currentRevision->contribution_amount_kobo,
                'formatted_contribution_amount' => MoneyFormatter::formatNaira($currentRevision->contribution_amount_kobo),
                'currency' => $currentRevision->currency,
                'start_date' => $currentRevision->start_date,
                'contribution_days' => $currentRevision->contribution_days,
                'scheduled_end_date' => $this->scheduledEndDate($currentRevision),
                'frequency' => $currentRevision->frequency,
                'timezone' => $currentRevision->timezone,
                'expected_gross_kobo' => $currentRevision->expected_gross_kobo,
                'formatted_expected_gross' => MoneyFormatter::formatNaira($currentRevision->expected_gross_kobo),
                'customer_visible_notes' => $currentRevision->customer_visible_notes,
                'reason' => $isCustomer ? null : $currentRevision->reason,
                'backdated' => $currentRevision->isBackdated(),
                'created_local_date' => app(ThriftPlanService::class)->creationLocalDate($plan, $currentRevision),
                'backdate_reason' => $isCustomer ? null : $currentRevision->backdate_reason,
            ],
            'fee' => $currentFeeSnapshot === null ? null : [
                'name' => $currentFeeSnapshot->name,
                'model' => $currentFeeSnapshot->model->value,
                'timing' => $currentFeeSnapshot->timing->value,
                'basis' => $currentFeeSnapshot->basis->value,
                'formatted_amount' => $currentFeeSnapshot->formattedAmount(),
                'estimated_amount' => $currentFeeSnapshot->model->value === 'percentage' && $currentFeeSnapshot->timing->value === 'withdrawal'
                    ? null
                    : MoneyFormatter::formatNaira($currentFeeSnapshot->amount_kobo),
                'estimate_available' => ! ($currentFeeSnapshot->model->value === 'percentage' && $currentFeeSnapshot->timing->value === 'withdrawal'),
                'description' => $currentFeeSnapshot->customer_description,
                'early_termination_policy_version' => $currentFeeSnapshot->early_termination_policy_version,
                'early_termination_description' => $currentFeeSnapshot->early_termination_description,
                'acknowledged_at' => $currentFeeSnapshot->acknowledged_at?->timezone($currentRevision->timezone)->format('Y-m-d H:i'),
            ],
            'estimate' => $currentRevision === null ? null : app(PlanEstimateService::class)->forSnapshot($plan, $currentRevision),
            'slots' => $plan->slots->whereNotNull('active_ordinal')->sortBy('active_ordinal')->values()->map(fn ($slot): array => [
                'ordinal' => $slot->active_ordinal,
                'due_date' => $slot->due_date,
                'formatted_expected_amount' => MoneyFormatter::formatNaira($slot->expected_amount_kobo),
                'collection_status' => 'unavailable',
                'formatted_funded_amount' => null,
                'formatted_remaining_amount' => null,
                'advance' => null,
            ]),
            'revisions' => $plan->termsRevisions->map(fn ($revision): array => [
                'revision' => $revision->revision,
                'name' => $revision->name,
                'formatted_contribution_amount' => MoneyFormatter::formatNaira($revision->contribution_amount_kobo),
                'start_date' => $revision->start_date,
                'contribution_days' => $revision->contribution_days,
                'timezone' => $revision->timezone,
                'reason' => $isCustomer ? null : $revision->reason,
                'created_at' => $revision->created_at?->timezone($revision->timezone)->format('Y-m-d H:i'),
            ])->values(),
            'history' => $plan->lifecycleEvents->map(fn ($event): array => [
                'event' => str_replace('_', ' ', ucfirst($event->event_type)),
                'status' => $event->to_status?->displayName() ?? $event->from_status?->displayName(),
                'explanation' => $event->customer_explanation,
                'reason' => $isCustomer ? null : $event->reason,
                'actor' => $isCustomer ? null : $event->actor?->name,
                'effective_at' => $event->effective_at->timezone($currentRevision === null ? 'Africa/Lagos' : $currentRevision->timezone)->format('Y-m-d H:i'),
            ])->values(),
            'financial_summary' => [
                'status' => 'unavailable',
                'message' => 'Actual collections, savings balance, and progress are unavailable until the financial modules are connected.',
            ],
            'created_at' => $plan->created_at?->timezone($currentRevision === null ? 'Africa/Lagos' : $currentRevision->timezone)->format('Y-m-d H:i'),
        ];
    }
}
