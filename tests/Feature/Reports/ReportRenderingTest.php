<?php

namespace Tests\Feature\Reports;

use App\DTOs\ReportRequest;
use App\DTOs\ReportResult;
use App\Enums\ReportEmptyReason;
use App\Enums\ReportKind;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\TransactionSummary;
use App\Services\JalaliDate;
use App\Services\PersianDigits;
use App\Services\Reports\ReportQuery;
use Carbon\Carbon;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Persian rendering of reports (spec: persian-localization; Decision 6).
 *
 * The renderer turns a materialized {@see ReportResult} into a Persian message:
 * Jalali dates, Persian-digit amounts, Persian type labels, category names from
 * the seeded vocabulary («بدون دسته» when null), and the narrowing hint only
 * when the query layer flagged `hasMore`.
 */
class ReportRenderingTest extends TestCase
{
    use RefreshDatabase;

    private TransactionSummary $renderer;

    private ReportQuery $query;

    private PersianDigits $digits;

    private JalaliDate $jalali;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CategorySeeder::class);
        $this->renderer = $this->app->make(TransactionSummary::class);
        $this->query = $this->app->make(ReportQuery::class);
        $this->digits = $this->app->make(PersianDigits::class);
        $this->jalali = $this->app->make(JalaliDate::class);
    }

    /**
     * A list report renders Persian type labels, Persian-digit amounts, Jalali
     * dates, the seeded category name — and «بدون دسته» for a null category.
     */
    public function test_list_report_renders_persian_labels_digits_and_jalali_dates(): void
    {
        $user = User::factory()->create();
        $food = Category::query()->where('slug', 'food')->firstOrFail();

        Transaction::factory()->for($user)->create([
            'type' => \App\Enums\TransactionType::Expense,
            'amount' => 250000,
            'category_id' => $food->id,
            'transaction_date' => '2026-08-10',
        ]);
        Transaction::factory()->for($user)->create([
            'type' => \App\Enums\TransactionType::Expense,
            'amount' => 90000,
            'category_id' => null,
            'transaction_date' => '2026-08-09',
        ]);

        $result = $this->query->transactionList($user, $this->request(ReportKind::TransactionList));
        $output = $this->renderer->forReport($user, $result);

        $this->assertStringContainsString(__('messages.reporting.title_list'), $output);
        $this->assertStringContainsString(__('messages.types.expense'), $output);
        $this->assertStringContainsString($this->digits->formatAmount(250000), $output);
        $this->assertStringContainsString($this->digits->formatAmount(90000), $output);
        $this->assertStringContainsString($this->jalali->formatJalali(Carbon::parse('2026-08-10')), $output);
        $this->assertStringContainsString($food->name, $output);
        $this->assertStringContainsString(__('messages.reporting.uncategorized'), $output);
        // Amounts carry the Persian currency label, not a Latin one.
        $this->assertStringContainsString(__('messages.balance.currency'), $output);
        $this->assertStringNotContainsString('250,000', $output);
    }

    /**
     * A row with a counterparty renders the counterparty variant of the row
     * template so the lender/borrower name is visible.
     */
    public function test_list_row_with_counterparty_shows_the_counterparty(): void
    {
        $user = User::factory()->create();

        Transaction::factory()->for($user)->create([
            'type' => \App\Enums\TransactionType::LoanGiven,
            'amount' => 500000,
            'counterparty' => 'علی',
            'transaction_date' => '2026-08-01',
        ]);

        $result = $this->query->transactionList($user, $this->request(ReportKind::TransactionList));
        $output = $this->renderer->forReport($user, $result);

        $this->assertStringContainsString('علی', $output);
        $this->assertStringContainsString(__('messages.types.loan_given'), $output);
    }

    /**
     * The narrowing hint appears only when `hasMore` is set — 20 rows render
     * without it, 21 set it.
     */
    public function test_narrowing_hint_only_when_has_more(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->count(20)->create();
        $hint = __('messages.reporting.narrowing_hint');

        $exactlyTwenty = $this->query->transactionList($user, $this->request(ReportKind::TransactionList));
        $this->assertFalse($exactlyTwenty->hasMore);
        $this->assertStringNotContainsString($hint, $this->renderer->forReport($user, $exactlyTwenty));

        Transaction::factory()->for($user)->create();

        $twentyOne = $this->query->transactionList($user, $this->request(ReportKind::TransactionList));
        $this->assertTrue($twentyOne->hasMore);
        $this->assertStringContainsString($hint, $this->renderer->forReport($user, $twentyOne));
    }

    /**
     * A summary renders both totals with Persian digits and the per-category
     * breakdown with seeded names; a null-category bucket renders «بدون دسته».
     */
    public function test_summary_report_renders_totals_and_category_breakdown(): void
    {
        $user = User::factory()->create();
        $food = Category::query()->where('slug', 'food')->firstOrFail();
        $salary = Category::query()->where('slug', 'salary')->firstOrFail();

        Transaction::factory()->for($user)->create([
            'type' => \App\Enums\TransactionType::Expense,
            'amount' => 300000,
            'category_id' => $food->id,
        ]);
        Transaction::factory()->for($user)->create([
            'type' => \App\Enums\TransactionType::Expense,
            'amount' => 150000,
            'category_id' => null,
        ]);
        Transaction::factory()->for($user)->create([
            'type' => \App\Enums\TransactionType::Income,
            'amount' => 5000000,
            'category_id' => $salary->id,
        ]);

        $result = $this->query->transactionSummary($user, $this->request(ReportKind::TransactionSummary));
        $output = $this->renderer->forReport($user, $result);

        $this->assertStringContainsString(__('messages.reporting.title_summary'), $output);
        $this->assertStringContainsString($this->digits->formatAmount(450000), $output);
        $this->assertStringContainsString($this->digits->formatAmount(5000000), $output);
        $this->assertStringContainsString(__('messages.reporting.by_category'), $output);
        $this->assertStringContainsString($food->name, $output);
        $this->assertStringContainsString($salary->name, $output);
        $this->assertStringContainsString(__('messages.reporting.uncategorized'), $output);
    }

    /**
     * When no period was requested, the summary carries the all-time note.
     */
    public function test_all_time_note_when_no_period_requested(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->create(['amount' => 100000]);

        $result = $this->query->transactionSummary($user, $this->request(ReportKind::TransactionSummary));
        $this->assertTrue($result->allTime);
        $this->assertStringContainsString(__('messages.reporting.all_time_note'),
            $this->renderer->forReport($user, $result));
    }

    /**
     * The single-counterparty debt report shows the balance line and the
     * loan/repayment history with Jalali dates.
     */
    public function test_single_counterparty_debt_report_renders_balance_and_history(): void
    {
        $user = User::factory()->create();
        \App\Models\CounterpartyBalance::factory()->for($user)->create([
            'counterparty_name' => 'علی',
            'owed_to_user' => 500000,
            'owed_by_user' => 0,
        ]);
        Transaction::factory()->for($user)->create([
            'type' => \App\Enums\TransactionType::LoanGiven,
            'amount' => 500000,
            'counterparty' => 'علی',
            'transaction_date' => '2026-08-01',
        ]);

        $request = $this->request(ReportKind::DebtDetails, counterparty: 'علی');
        $result = $this->query->debtDetails($user, $request);
        $output = $this->renderer->forReport($user, $result);

        $this->assertStringContainsString(__('messages.reporting.title_debt_one', ['name' => 'علی']), $output);
        $this->assertStringContainsString(
            __('messages.reporting.debt_owes_you', ['name' => 'علی', 'amount' => $this->digits->formatAmount(500000).' '.__('messages.balance.currency')]),
            $output,
        );
        $this->assertStringContainsString(__('messages.reporting.debt_history'), $output);
        $this->assertStringContainsString($this->jalali->formatJalali(Carbon::parse('2026-08-01')), $output);
        $this->assertStringContainsString(__('messages.types.loan_given'), $output);
    }

    /**
     * The all-counterparty debt report splits balances into owes-you / you-owe
     * lines; a settled relationship renders the settled line.
     */
    public function test_all_debt_report_renders_both_sides(): void
    {
        $user = User::factory()->create();
        \App\Models\CounterpartyBalance::factory()->for($user)->create([
            'counterparty_name' => 'علی',
            'owed_to_user' => 200000,
            'owed_by_user' => 0,
        ]);
        \App\Models\CounterpartyBalance::factory()->for($user)->create([
            'counterparty_name' => 'رضا',
            'owed_to_user' => 0,
            'owed_by_user' => 100000,
        ]);
        \App\Models\CounterpartyBalance::factory()->for($user)->create([
            'counterparty_name' => 'سینا',
            'owed_to_user' => 0,
            'owed_by_user' => 0,
        ]);

        $result = $this->query->debtDetails($user, $this->request(ReportKind::DebtDetails));
        $output = $this->renderer->forReport($user, $result);

        $this->assertStringContainsString(__('messages.reporting.title_debt_all'), $output);
        $this->assertStringContainsString(__('messages.reporting.debt_owes_you', [
            'name' => 'علی', 'amount' => $this->digits->formatAmount(200000).' '.__('messages.balance.currency'),
        ]), $output);
        $this->assertStringContainsString(__('messages.reporting.debt_you_owe', [
            'name' => 'رضا', 'amount' => $this->digits->formatAmount(100000).' '.__('messages.balance.currency'),
        ]), $output);
        $this->assertStringContainsString(__('messages.reporting.debt_settled', ['name' => 'سینا']), $output);
    }

    /**
     * Each empty reason renders its own Persian explanation, with the proposed
     * name interpolated for unknown-filter replies.
     */
    public function test_empty_reasons_render_persian_explanations(): void
    {
        $user = User::factory()->create();

        $noMatches = new ReportResult(kind: ReportKind::TransactionList, emptyReason: ReportEmptyReason::NoMatches);
        $this->assertSame(__('messages.reporting.empty_no_matches'), $this->renderer->forReport($user, $noMatches));

        $unknownCategory = new ReportResult(
            kind: ReportKind::TransactionSummary,
            emptyReason: ReportEmptyReason::UnknownCategory,
            emptyName: 'زراعت',
        );
        $this->assertSame(
            __('messages.reporting.empty_unknown_category', ['name' => 'زراعت']),
            $this->renderer->forReport($user, $unknownCategory),
        );

        $unknownCounterparty = new ReportResult(
            kind: ReportKind::DebtDetails,
            emptyReason: ReportEmptyReason::UnknownCounterparty,
            emptyName: 'مهدی',
        );
        $this->assertSame(
            __('messages.reporting.empty_unknown_counterparty', ['name' => 'مهدی']),
            $this->renderer->forReport($user, $unknownCounterparty),
        );

        $noRelationship = new ReportResult(kind: ReportKind::DebtDetails, emptyReason: ReportEmptyReason::NoRelationship);
        $this->assertSame(__('messages.reporting.empty_no_relationship'), $this->renderer->forReport($user, $noRelationship));
    }

    // ---- helpers ----------------------------------------------------------------

    private function request(ReportKind $kind, ?string $counterparty = null): ReportRequest
    {
        return new ReportRequest(kind: $kind, counterpartyName: $counterparty);
    }
}
