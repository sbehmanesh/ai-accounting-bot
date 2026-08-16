<?php

namespace Tests\Feature\Reports;

use App\DTOs\AmountCondition;
use App\DTOs\ReportRequest;
use App\Enums\ReportEmptyReason;
use App\Enums\ReportKind;
use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\CounterpartyBalance;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Reports\ReportQuery;
use Carbon\Carbon;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The report query layer (Decision 4; spec: report-generation).
 *
 * Privacy is the invariant under test in every kind: another user's rows —
 * identical in every filterable dimension — must never surface, because the
 * user scope is the query root, not a filter. The remaining scenarios pin the
 * contract: filters are respected, the list caps at twenty rows with a
 * has-more hint on overflow, the summary aggregates per category, and debt
 * details resolve counterparties against the user's own relationships.
 */
class ReportQueryTest extends TestCase
{
    use RefreshDatabase;

    private ReportQuery $query;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CategorySeeder::class);
        $this->query = $this->app->make(ReportQuery::class);
    }

    // ---- transaction list -------------------------------------------------------

    public function test_list_returns_latest_first_respecting_filters(): void
    {
        $user = User::factory()->create();
        $food = Category::query()->where('slug', 'food')->firstOrFail();

        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense,
            'amount' => 500000,
            'category_id' => $food->id,
            'transaction_date' => '2026-08-10',
        ]);
        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense,
            'amount' => 50000, // below the amount floor
            'category_id' => $food->id,
            'transaction_date' => '2026-08-11',
        ]);
        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense,
            'amount' => 800000,
            'category_id' => null, // uncategorized — excluded by the filter
            'transaction_date' => '2026-08-12',
        ]);

        $result = $this->query->transactionList($user, new ReportRequest(
            kind: ReportKind::TransactionList,
            from: Carbon::parse('2026-08-01')->startOfDay(),
            to: Carbon::parse('2026-08-31')->endOfDay(),
            categoryId: $food->id,
            amount: AmountCondition::over(100000),
        ));

        $this->assertCount(1, $result->rows);
        $this->assertSame(500000, $result->rows->first()->amount);
        $this->assertFalse($result->hasMore);
    }

    public function test_list_covers_only_one_side_of_period_boundary(): void
    {
        $user = User::factory()->create();

        Transaction::factory()->for($user)->create(['transaction_date' => '2026-07-31']);
        $inside = Transaction::factory()->for($user)->create(['transaction_date' => '2026-08-01']);

        $result = $this->query->transactionList($user, new ReportRequest(
            kind: ReportKind::TransactionList,
            from: Carbon::parse('2026-08-01')->startOfDay(),
            to: Carbon::parse('2026-08-31')->endOfDay(),
        ));

        $this->assertCount(1, $result->rows);
        $this->assertSame($inside->id, $result->rows->first()->id);
    }

    public function test_list_at_exactly_twenty_rows_has_no_more_hint(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->count(20)->create();

        $result = $this->query->transactionList($user, new ReportRequest(kind: ReportKind::TransactionList));

        $this->assertCount(20, $result->rows);
        $this->assertFalse($result->hasMore);
    }

    public function test_list_over_twenty_rows_returns_twenty_with_hint(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->count(25)->create();

        $result = $this->query->transactionList($user, new ReportRequest(kind: ReportKind::TransactionList));

        $this->assertCount(20, $result->rows);
        $this->assertTrue($result->hasMore);
        // Most recent first: the 20 latest of 25.
        $dates = $result->rows->pluck('transaction_date')->map(fn ($d) => $d->toDateString());
        $this->assertSame(today()->toDateString(), $dates->first());
    }

    public function test_list_orders_most_recent_first(): void
    {
        $user = User::factory()->create();

        Transaction::factory()->for($user)->create(['transaction_date' => '2026-08-01']);
        $latest = Transaction::factory()->for($user)->create(['transaction_date' => '2026-08-05']);
        Transaction::factory()->for($user)->create(['transaction_date' => '2026-08-03']);

        $result = $this->query->transactionList($user, new ReportRequest(kind: ReportKind::TransactionList));

        $this->assertSame($latest->id, $result->rows->first()->id);
    }

    public function test_list_with_explicit_limit_returns_exactly_n_rows(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->count(5)->create();

        $result = $this->query->transactionList($user, new ReportRequest(
            kind: ReportKind::TransactionList,
            limit: 5,
        ));

        $this->assertCount(5, $result->rows);
        $this->assertFalse($result->hasMore);
    }

    public function test_list_with_explicit_limit_has_more_when_exceeding(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->count(10)->create();

        $result = $this->query->transactionList($user, new ReportRequest(
            kind: ReportKind::TransactionList,
            limit: 5,
        ));

        $this->assertCount(5, $result->rows);
        $this->assertTrue($result->hasMore);
    }

    public function test_list_with_limit_larger_than_matches_returns_all_no_has_more(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->count(3)->create();

        $result = $this->query->transactionList($user, new ReportRequest(
            kind: ReportKind::TransactionList,
            limit: 10,
        ));

        $this->assertCount(3, $result->rows);
        $this->assertFalse($result->hasMore);
    }

    public function test_list_with_limit_null_uses_default_20(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->count(25)->create();

        $result = $this->query->transactionList($user, new ReportRequest(
            kind: ReportKind::TransactionList,
            limit: null,
        ));

        $this->assertCount(20, $result->rows);
        $this->assertTrue($result->hasMore);
    }

    public function test_list_with_no_filters_spans_all_time(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->create(['transaction_date' => '2020-01-01']);

        $result = $this->query->transactionList($user, new ReportRequest(kind: ReportKind::TransactionList));

        $this->assertFalse($result->isEmpty());
        $this->assertCount(1, $result->rows);
    }

    public function test_list_empty_for_period_without_matches(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->create(['transaction_date' => '2026-01-15']);

        $result = $this->query->transactionList($user, new ReportRequest(
            kind: ReportKind::TransactionList,
            from: Carbon::parse('2026-08-01')->startOfDay(),
            to: Carbon::parse('2026-08-31')->endOfDay(),
        ));

        $this->assertTrue($result->isEmpty());
        $this->assertSame(ReportEmptyReason::NoMatches, $result->emptyReason);
    }

    public function test_list_unknown_category_is_empty_not_unfiltered(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->count(3)->create();

        $result = $this->query->transactionList($user, new ReportRequest(
            kind: ReportKind::TransactionList,
            categoryName: 'زراعت',
        ));

        $this->assertTrue($result->isEmpty());
        $this->assertSame(ReportEmptyReason::UnknownCategory, $result->emptyReason);
        // Never an error, and never a silently unfiltered report.
        $this->assertCount(0, $result->rows);
    }

    // ---- summary ----------------------------------------------------------------

    public function test_summary_totals_and_per_category_breakdown(): void
    {
        $user = User::factory()->create();
        $food = Category::query()->where('slug', 'food')->firstOrFail();
        $transport = Category::query()->where('slug', 'transport')->firstOrFail();
        $salary = Category::query()->where('slug', 'salary')->firstOrFail();

        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense, 'amount' => 100000, 'category_id' => $food->id, 'transaction_date' => '2026-08-02',
        ]);
        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense, 'amount' => 250000, 'category_id' => $food->id, 'transaction_date' => '2026-08-03',
        ]);
        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense, 'amount' => 80000, 'category_id' => $transport->id, 'transaction_date' => '2026-08-04',
        ]);
        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Income, 'amount' => 50000000, 'category_id' => $salary->id, 'transaction_date' => '2026-08-01',
        ]);
        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense, 'amount' => 700000, 'category_id' => null, 'transaction_date' => '2026-08-05',
        ]);

        $result = $this->query->transactionSummary($user, new ReportRequest(
            kind: ReportKind::TransactionSummary,
            from: Carbon::parse('2026-08-01')->startOfDay(),
            to: Carbon::parse('2026-08-31')->endOfDay(),
        ));

        $this->assertFalse($result->isEmpty());
        $this->assertSame(1130000, $result->totalExpenses);
        $this->assertSame(50000000, $result->totalIncome);

        $byKey = collect($result->categoryTotals)->keyBy(fn ($c) => $c->categoryId ?? 'none');
        $this->assertSame(350000, $byKey[$food->id]->expense);
        $this->assertSame(0, $byKey[$food->id]->income);
        $this->assertSame(80000, $byKey[$transport->id]->expense);
        $this->assertSame(50000000, $byKey[$salary->id]->income);
        // Null category renders «بدون دسته» — still present, never dropped.
        $this->assertSame(700000, $byKey['none']->expense);
        $this->assertNull($byKey['none']->categoryId);
    }

    public function test_summary_excludes_loans_from_totals(): void
    {
        $user = User::factory()->create();

        Transaction::factory()->for($user)->create([
            'type' => TransactionType::LoanGiven, 'amount' => 900000, 'counterparty' => 'علی', 'transaction_date' => '2026-08-01',
        ]);
        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense, 'amount' => 100000, 'transaction_date' => '2026-08-02',
        ]);

        $result = $this->query->transactionSummary($user, new ReportRequest(kind: ReportKind::TransactionSummary));

        // A loan given is not spending.
        $this->assertSame(100000, $result->totalExpenses);
        $this->assertSame(0, $result->totalIncome);
    }

    public function test_summary_empty_when_no_data_in_period(): void
    {
        $user = User::factory()->create();

        $result = $this->query->transactionSummary($user, new ReportRequest(
            kind: ReportKind::TransactionSummary,
            from: Carbon::parse('2030-01-01')->startOfDay(),
            to: Carbon::parse('2030-12-31')->endOfDay(),
        ));

        $this->assertTrue($result->isEmpty());
        $this->assertSame(ReportEmptyReason::NoMatches, $result->emptyReason);
    }

    public function test_summary_with_category_filter_reports_that_category(): void
    {
        $user = User::factory()->create();
        $food = Category::query()->where('slug', 'food')->firstOrFail();
        $transport = Category::query()->where('slug', 'transport')->firstOrFail();

        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense, 'amount' => 300000, 'category_id' => $food->id,
        ]);
        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense, 'amount' => 90000, 'category_id' => $transport->id,
        ]);

        $result = $this->query->transactionSummary($user, new ReportRequest(
            kind: ReportKind::TransactionSummary,
            categoryId: $food->id,
            categoryName: $food->name,
        ));

        $this->assertSame(300000, $result->totalExpenses);
        $this->assertCount(1, $result->categoryTotals);
        $this->assertSame($food->id, $result->categoryTotals[0]->categoryId);
    }

    // ---- debt details -----------------------------------------------------------

    public function test_debt_without_counterparty_lists_all_relationships(): void
    {
        $user = User::factory()->create();
        CounterpartyBalance::factory()->for($user)->create([
            'counterparty_name' => 'علی', 'owed_to_user' => 500000, 'owed_by_user' => 0,
        ]);
        CounterpartyBalance::factory()->for($user)->create([
            'counterparty_name' => 'مریم', 'owed_to_user' => 0, 'owed_by_user' => 200000,
        ]);

        $result = $this->query->debtDetails($user, new ReportRequest(kind: ReportKind::DebtDetails));

        $this->assertFalse($result->isEmpty());
        $this->assertNotNull($result->balances);
        $this->assertCount(2, $result->balances);
        $names = $result->balances->pluck('counterparty_name')->all();
        $this->assertContains('علی', $names);
        $this->assertContains('مریم', $names);
    }

    public function test_debt_without_counterparty_and_without_relationships_is_empty(): void
    {
        $user = User::factory()->create();

        $result = $this->query->debtDetails($user, new ReportRequest(kind: ReportKind::DebtDetails));

        $this->assertTrue($result->isEmpty());
        $this->assertSame(ReportEmptyReason::NoRelationship, $result->emptyReason);
    }

    public function test_debt_with_counterparty_returns_balance_and_history(): void
    {
        $user = User::factory()->create();

        CounterpartyBalance::factory()->for($user)->create([
            'counterparty_name' => 'علی', 'owed_to_user' => 300000, 'owed_by_user' => 0,
        ]);
        $loan = Transaction::factory()->for($user)->create([
            'type' => TransactionType::LoanGiven, 'amount' => 800000, 'counterparty' => 'علی', 'transaction_date' => '2026-08-01',
        ]);
        $repayment = Transaction::factory()->for($user)->create([
            'type' => TransactionType::ReceivableRepayment, 'amount' => 500000, 'counterparty' => 'علی', 'transaction_date' => '2026-08-10',
        ]);
        // Same-counterparty expense — part of their story, not of the debt.
        Transaction::factory()->for($user)->create([
            'type' => TransactionType::Expense, 'amount' => 100000, 'counterparty' => 'علی', 'transaction_date' => '2026-08-05',
        ]);

        $result = $this->query->debtDetails($user, new ReportRequest(
            kind: ReportKind::DebtDetails,
            counterpartyName: 'علی',
        ));

        $this->assertFalse($result->isEmpty());
        $this->assertNotNull($result->balance);
        $this->assertSame(300000, $result->balance->owed_to_user);
        $this->assertSame(0, $result->balance->owed_by_user);

        $this->assertSame(
            [$repayment->id, $loan->id],
            $result->rows->pluck('id')->all(),
            'history holds only loan/repayment rows, most recent first',
        );
    }

    public function test_debt_with_unknown_counterparty_is_empty_not_error(): void
    {
        $user = User::factory()->create();
        CounterpartyBalance::factory()->for($user)->create(['counterparty_name' => 'علی']);

        $result = $this->query->debtDetails($user, new ReportRequest(
            kind: ReportKind::DebtDetails,
            counterpartyName: 'رضا',
        ));

        $this->assertTrue($result->isEmpty());
        $this->assertSame(ReportEmptyReason::UnknownCounterparty, $result->emptyReason);
    }

    // ---- privacy ----------------------------------------------------------------

    /**
     * The scenario the spec leads with: identical rows owned by another user
     * must never surface in any report kind, whatever filters are applied.
     */
    public function test_other_users_data_never_surfaces_in_any_kind(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $food = Category::query()->where('slug', 'food')->firstOrFail();

        // Bob's rows mirror what Alice asks for, exactly.
        Transaction::factory()->for($bob)->create([
            'type' => TransactionType::Expense,
            'amount' => 400000,
            'category_id' => $food->id,
            'counterparty' => 'علی',
            'transaction_date' => '2026-08-05',
        ]);
        Transaction::factory()->for($bob)->create([
            'type' => TransactionType::LoanGiven,
            'amount' => 900000,
            'counterparty' => 'علی',
            'transaction_date' => '2026-08-06',
        ]);
        CounterpartyBalance::factory()->for($bob)->create([
            'counterparty_name' => 'علی', 'owed_to_user' => 900000,
        ]);

        $period = [
            'from' => Carbon::parse('2026-08-01')->startOfDay(),
            'to' => Carbon::parse('2026-08-31')->endOfDay(),
        ];

        $list = $this->query->transactionList($alice, new ReportRequest(
            kind: ReportKind::TransactionList, from: $period['from'], to: $period['to'], categoryId: $food->id,
        ));
        $this->assertTrue($list->isEmpty(), 'list must not surface Bob’s rows');

        $summary = $this->query->transactionSummary($alice, new ReportRequest(
            kind: ReportKind::TransactionSummary, from: $period['from'], to: $period['to'],
        ));
        $this->assertTrue($summary->isEmpty(), 'summary must not aggregate Bob’s rows');

        $debts = $this->query->debtDetails($alice, new ReportRequest(kind: ReportKind::DebtDetails));
        $this->assertTrue($debts->isEmpty(), 'all-counterparty debt must not surface Bob’s balance');

        $debt = $this->query->debtDetails($alice, new ReportRequest(
            kind: ReportKind::DebtDetails, counterpartyName: 'علی',
        ));
        $this->assertTrue($debt->isEmpty(), 'single-counterparty debt must not resolve to Bob’s relationship');
        $this->assertSame(ReportEmptyReason::UnknownCounterparty, $debt->emptyReason);
    }

    // ---- read-only --------------------------------------------------------------

    public function test_running_reports_writes_nothing(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->count(3)->create();

        $before = [
            'transactions' => Transaction::count(),
            'balances' => CounterpartyBalance::count(),
        ];

        $this->query->transactionList($user, new ReportRequest(kind: ReportKind::TransactionList));
        $this->query->transactionSummary($user, new ReportRequest(kind: ReportKind::TransactionSummary));
        $this->query->debtDetails($user, new ReportRequest(kind: ReportKind::DebtDetails));

        $this->assertSame($before['transactions'], Transaction::count());
        $this->assertSame($before['balances'], CounterpartyBalance::count());
    }
}
