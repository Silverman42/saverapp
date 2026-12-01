<?php

use App\Enums\AdminPermission;
use App\Enums\CustomerStatus;
use App\Enums\ThriftPlanStatus;
use App\Jobs\RunPlanWalletSweep;
use App\Models\BusinessProfile;
use App\Models\CollectionReceipt;
use App\Models\CustomerProfile;
use App\Models\FeeRule;
use App\Models\LedgerPostingGroup;
use App\Models\PlanNotificationIntent;
use App\Models\PlanWalletSweep;
use App\Models\ThriftPlan;
use App\Models\User;
use App\Services\CollectionReadService;
use App\Services\CollectionService;
use App\Services\PlanWalletSweepService;
use App\Services\ThriftPlanService;
use App\Services\WalletBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/../CollectionFixtures.php';
require_once __DIR__.'/../WalletFixtures.php';
require_once __DIR__.'/../CashExecutionFixtures.php';

beforeEach(function (): void {
    config()->set('collections.enabled', true);
    Queue::fake();
});

/** @return array{0: User, 1: CustomerProfile, 2: ThriftPlan} */
function completeWalletPlan(bool $walletActive = true): array
{
    [$agent, $customer, $assignment, $plan, $today] = collectionFixture(1);
    if ($walletActive) {
        enableWallet();
    }
    $payload = collectionPayload($customer, $assignment, $plan, $today, '2000.00');
    $payload['preview_fingerprint'] = app(CollectionService::class)->preview($agent, $customer, $payload)['preview_fingerprint'];
    app(CollectionService::class)->record($agent, $customer, $payload);

    return [$agent, $customer->fresh(), $plan->fresh()];
}

test('completing a plan records one sweep that moves all its savings into the wallet', function (): void {
    [, $customer, $plan] = completeWalletPlan();
    $sweep = PlanWalletSweep::query()->sole();
    Queue::assertPushed(RunPlanWalletSweep::class, fn (RunPlanWalletSweep $job): bool => $job->sweepId === $sweep->id);
    expect($sweep->status)->toBe('pending');

    $sweep = app(PlanWalletSweepService::class)->run($sweep->id);

    expect($sweep->status)->toBe('posted')
        ->and($sweep->withdrawal->initiated_by)->toBe('system')
        ->and($sweep->withdrawal->type)->toBe('end_of_cycle')
        ->and($sweep->withdrawal->submitted_by_user_id)->toBeNull()
        ->and(app(WalletBalanceService::class)->position($customer)['liability_kobo'])->toBe(200000)
        ->and(app(CollectionReadService::class)->position($customer)['liability_kobo'])->toBe(0)
        ->and($plan->fresh()->status)->toBe(ThriftPlanStatus::Completed);
});

test('running a posted sweep again posts nothing more', function (): void {
    completeWalletPlan();
    $sweep = PlanWalletSweep::query()->sole();
    app(PlanWalletSweepService::class)->run($sweep->id);

    app(PlanWalletSweepService::class)->run($sweep->id);

    expect(LedgerPostingGroup::query()->where('event_type', 'plan_to_wallet_transfer')->count())->toBe(1);
});

test('a sweep after a manual end-of-cycle transfer finishes without posting', function (): void {
    [$agent, $customer, $plan] = completeWalletPlan();
    transferToWallet($agent, $customer, $plan, 'end_of_cycle', '2000.00');

    $sweep = app(PlanWalletSweepService::class)->run(PlanWalletSweep::query()->sole()->id);

    expect($sweep->status)->toBe('posted')
        ->and($sweep->withdrawal_request_id)->toBeNull()
        ->and(LedgerPostingGroup::query()->where('event_type', 'plan_to_wallet_transfer')->count())->toBe(1);
});

test('a restricted Customer keeps the sweep pending, alerts the Agent after a day, and posts once the restriction lifts', function (): void {
    [$agent, $customer] = completeWalletPlan();
    $customer->update(['operational_status' => CustomerStatus::Restricted]);
    $sweep = app(PlanWalletSweepService::class)->run(PlanWalletSweep::query()->sole()->id);
    expect($sweep->status)->toBe('pending')->and($sweep->blocker)->toBe('customer_restricted');

    $this->travel(25)->hours();
    app(PlanWalletSweepService::class)->runDue();

    expect($sweep->fresh()->alerted_at)->not->toBeNull()
        ->and(PlanNotificationIntent::query()->where('recipient_user_id', $agent->id)->where('audience_type', 'current_agent')->count())->toBe(1);

    $customer->update(['operational_status' => CustomerStatus::Active]);
    $this->travel(6)->minutes();
    app(PlanWalletSweepService::class)->runDue();

    expect($sweep->fresh()->status)->toBe('posted')
        ->and(app(WalletBalanceService::class)->position($customer)['liability_kobo'])->toBe(200000);
});

test('a sweep is superseded when the plan is no longer the completion it was recorded for', function (): void {
    [, , $plan] = completeWalletPlan();
    DB::table('thrift_plans')->where('id', $plan->id)->update(['status' => ThriftPlanStatus::Paused->value]);

    $sweep = app(PlanWalletSweepService::class)->run(PlanWalletSweep::query()->sole()->id);

    expect($sweep->status)->toBe('superseded')
        ->and(LedgerPostingGroup::query()->where('event_type', 'plan_to_wallet_transfer')->count())->toBe(0);
});

test('plans completed while the wallet is inactive get no sweep', function (): void {
    completeWalletPlan(walletActive: false);

    expect(PlanWalletSweep::query()->count())->toBe(0);
    Queue::assertNotPushed(RunPlanWalletSweep::class);
});

function reconcileSweptBatch(object $test, string $date): void
{
    $admin = User::factory()->admin()->withTwoFactor()->create();
    $admin->givePermissionTo([AdminPermission::CashExecute, AdminPermission::ReconciliationManage]);
    $batch = CollectionReceipt::query()->oldest('id')->firstOrFail()->batch;
    $test->travel(1)->days();
    $test->artisan('collections:freeze-batches')->assertSuccessful();
    $test->travelBack();
    $test->actingAs($admin)->withSession(cashSession())->post(route('collection-batches.remittances.store', $batch), [
        'batch_version' => $batch->fresh()->version, 'handoff_reference' => 'SWEEP-'.Str::upper(Str::random(6)), 'amount_ngn' => '2000.00',
        'handoff_date' => $date, 'receiving_location' => 'Business till', 'source_attestation' => 'Counted the original contribution.', 'confirmed' => true,
    ])->assertRedirect()->assertSessionHasNoErrors();
    $test->post(route('collection-batches.review', $batch), ['batch_version' => $batch->fresh()->version,
        'reason' => 'Independent review matches the original tender.', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
}

/** @return array<string, mixed> */
function nextPageTerms(CustomerProfile $customer, ThriftPlan $predecessor, ?string $predecessorPlanId): array
{
    $rule = FeeRule::query()->findOrFail($predecessor->currentTermsRevision()->feeSnapshot->fee_rule_id);
    $customer = $customer->fresh();

    return ['name' => 'Next page', 'amount_ngn' => '2000.00', 'start_date' => CarbonImmutable::now('Africa/Lagos')->toDateString(),
        'contribution_days' => 2, 'customer_visible_notes' => '', 'fee_rule_id' => $rule->id, 'fee_rule_version' => $rule->version,
        'customer_version' => $customer->version, 'assignment_version' => $customer->currentAssignment->version,
        'business_version' => BusinessProfile::current()->version, 'customer_agreement_attested' => true,
        'predecessor_plan_id' => $predecessorPlanId];
}

test('completing a plan releases its open-plan slot so the Agent can renew it straight away', function (): void {
    [$agent, $customer, $plan] = completeWalletPlan();

    expect($plan->status)->toBe(ThriftPlanStatus::Completed)
        ->and($plan->open_customer_profile_id)->toBeNull()
        ->and($plan->isSettling())->toBeTrue()
        ->and($plan->lifecycleEvents()->where('event_type', 'settlement_handed_off')->count())->toBe(1);

    $plans = app(ThriftPlanService::class);
    $terms = nextPageTerms($customer, $plan, $plan->plan_id);
    $terms['preview_fingerprint'] = $plans->preview($agent, $customer->fresh(), $terms)['preview_fingerprint'];
    $next = $plans->create($agent, $customer->fresh(), (string) Str::uuid(), $terms)['plan'];
    app(PlanWalletSweepService::class)->run(PlanWalletSweep::query()->sole()->id);

    expect($next->predecessor_plan_id)->toBe($plan->id)
        ->and($next->open_customer_profile_id)->toBe($customer->id)
        ->and($plan->fresh()->status)->toBe(ThriftPlanStatus::Completed)
        ->and(app(WalletBalanceService::class)->position($customer)['liability_kobo'])->toBe(200000)
        ->and($plan->lifecycleEvents()->where('event_type', 'settlement_handed_off')->count())->toBe(1);
});

test('a settling plan closes on its own once its batch is reconciled', function (): void {
    [, , $plan] = completeWalletPlan();
    app(PlanWalletSweepService::class)->run(PlanWalletSweep::query()->sole()->id);
    $this->artisan('plans:close-pending')->expectsOutputToContain('Closed 0 pending pages.')->assertSuccessful();
    expect($plan->fresh()->status)->toBe(ThriftPlanStatus::Completed);

    reconcileSweptBatch($this, CarbonImmutable::now('Africa/Lagos')->toDateString());
    $this->artisan('plans:close-pending')->expectsOutputToContain('Closed 1 pending pages.')->assertSuccessful();

    $plan->refresh();
    expect($plan->status)->toBe(ThriftPlanStatus::Closed)
        ->and($plan->lifecycleEvents()->where('event_type', 'closed')->count())->toBe(1);
});

test('a plan that is still collecting cannot be renewed', function (): void {
    [$agent, $customer, , $plan] = collectionFixture(2);

    expect(fn () => app(ThriftPlanService::class)->preview($agent, $customer->fresh(), nextPageTerms($customer, $plan, $plan->plan_id)))
        ->toThrow(ValidationException::class);
});

test('a payment larger than the plan needs is refused with the amount to record now and the amount left over', function (): void {
    [$agent, $customer, $assignment, $plan, $today] = collectionFixture(1);

    $preview = fn () => app(CollectionService::class)->preview($agent, $customer, collectionPayload($customer, $assignment, $plan, $today, '3000.00'));

    expect($preview)->toThrow(ValidationException::class,
        'This plan needs only ₦2,000.00 to finish. Record ₦2,000.00 here, then start the next plan for the remaining ₦1,000.00.');
});

test('recording just enough with a carry-over leads the Agent to the next plan and then to record the remainder on it', function (): void {
    [$agent, $customer, $assignment, $plan, $today] = collectionFixture(1);
    $this->actingAs($agent)->get(route('customers.collections.create', $customer->customer_id))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('plans.0.remaining_kobo', 200000));
    $payload = collectionPayload($customer, $assignment, $plan, $today, '2000.00');
    $payload['preview_fingerprint'] = $this->postJson(route('customers.collections.preview', $customer->customer_id), $payload)
        ->assertOk()->json('preview_fingerprint');

    $this->post(route('customers.collections.store', $customer->customer_id), [...$payload, 'carry_over_ngn' => '1000.00'])
        ->assertRedirect(route('customers.plans.create', [$customer->customer_id, 'predecessor_plan_id' => $plan->plan_id, 'carry_over_ngn' => '1000.00']));

    $terms = nextPageTerms($customer, $plan, $plan->plan_id);
    $terms['preview_fingerprint'] = app(ThriftPlanService::class)->preview($agent, $customer->fresh(), $terms)['preview_fingerprint'];
    $this->post(route('customers.plans.store', $customer->customer_id), [...$terms, 'attempt_reference' => (string) Str::uuid(), 'carry_over_ngn' => '1000.00'])
        ->assertSessionHasNoErrors();
    $next = ThriftPlan::query()->where('predecessor_plan_id', $plan->id)->sole();

    $this->get(route('customers.collections.create', [$customer->customer_id, 'plan_id' => $next->plan_id, 'savings_ngn' => '1000.00']))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('prefill', ['plan_id' => $next->plan_id, 'savings_ngn' => '1000.00'])
            ->where('plans.0.id', $next->plan_id));
});

test('without a carry-over a completing receipt opens the receipt as before', function (): void {
    [$agent, $customer, $assignment, $plan, $today] = collectionFixture(1);
    $payload = collectionPayload($customer, $assignment, $plan, $today, '2000.00');
    $payload['preview_fingerprint'] = $this->actingAs($agent)->postJson(route('customers.collections.preview', $customer->customer_id), $payload)
        ->assertOk()->json('preview_fingerprint');

    $this->post(route('customers.collections.store', $customer->customer_id), $payload)
        ->assertRedirect(route('collections.show', CollectionReceipt::query()->sole()));
});

test('the plan page tells staff the plan is settling and lists the remaining checks', function (): void {
    [$agent, , $plan] = completeWalletPlan();
    app(PlanWalletSweepService::class)->run(PlanWalletSweep::query()->sole()->id);

    $this->actingAs($agent)->get(route('plans.show', $plan->plan_id))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('actions.settling', true)
            ->where('actions.can_renew', true)
            ->where('closure_blockers.0.code', 'custody_unresolved'));
});

test('a settling plan reopened by a correction cannot resume while the next plan is open', function (): void {
    [$agent, $customer, $plan] = completeWalletPlan();
    app(PlanWalletSweepService::class)->run(PlanWalletSweep::query()->sole()->id);
    $plans = app(ThriftPlanService::class);
    $terms = nextPageTerms($customer, $plan, null);
    $terms['preview_fingerprint'] = $plans->preview($agent, $customer->fresh(), $terms)['preview_fingerprint'];
    $plans->create($agent, $customer->fresh(), (string) Str::uuid(), $terms);
    DB::table('thrift_plans')->where('id', $plan->id)->update(['status' => ThriftPlanStatus::Paused->value]);

    expect($plans->canReclaimOpenSlot($plan->fresh()))->toBeFalse();
    $this->actingAs($agent)->get(route('plans.show', $plan->plan_id))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('actions.can_resume', false));
});

test('ending a plan early into the wallet releases its slot so the Agent can renew it while the batch is unreconciled', function (): void {
    [$agent, $customer, , $plan] = walletFixture();

    transferToWallet($agent, $customer, $plan, 'full', '1000.00');

    $plan->refresh();
    expect($plan->status)->toBe(ThriftPlanStatus::Paused)
        ->and($plan->closure_pending_at)->not->toBeNull()
        ->and($plan->open_customer_profile_id)->toBeNull()
        ->and($plan->isSettling())->toBeTrue()
        ->and($plan->lifecycleEvents()->where('event_type', 'settlement_handed_off')->count())->toBe(1);

    $plans = app(ThriftPlanService::class);
    $terms = nextPageTerms($customer, $plan, $plan->plan_id);
    $terms['preview_fingerprint'] = $plans->preview($agent, $customer->fresh(), $terms)['preview_fingerprint'];
    $next = $plans->create($agent, $customer->fresh(), (string) Str::uuid(), $terms)['plan'];

    expect($next->predecessor_plan_id)->toBe($plan->id)
        ->and($next->open_customer_profile_id)->toBe($customer->id)
        ->and($plan->fresh()->status)->toBe(ThriftPlanStatus::Paused);
    $this->artisan('plans:close-pending')->expectsOutputToContain('Closed 0 pending pages.')->assertSuccessful();
    expect($plan->lifecycleEvents()->where('event_type', 'settlement_handed_off')->count())->toBe(1);
});

test('the pending-closure retry releases the slot of a plan already ended early into the wallet', function (): void {
    [$agent, $customer, , $plan] = walletFixture();
    transferToWallet($agent, $customer, $plan, 'full', '1000.00');
    $plan->lifecycleEvents()->where('event_type', 'settlement_handed_off')->delete();
    $plan->refresh()->update(['open_customer_profile_id' => $customer->id]);
    expect($plan->fresh()->open_customer_profile_id)->toBe($customer->id);

    $this->artisan('plans:close-pending')->expectsOutputToContain('Closed 0 pending pages.')->assertSuccessful();

    expect($plan->fresh()->open_customer_profile_id)->toBeNull()
        ->and($plan->lifecycleEvents()->where('event_type', 'settlement_handed_off')->count())->toBe(1);
});
