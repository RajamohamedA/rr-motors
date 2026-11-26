<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Expense;
use App\Services\Api\BranchMetrics;
use App\Services\Expenses\ExpenseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Branch expenses: rent, salary, electricity, transport...
 */
class ExpenseController extends ApiController
{
    public function __construct(
        private readonly ExpenseService $expenses
    ) {}

    /**
     * GET /expenses?from=&to=&category=&account_id=&status=Completed|Cancelled|all&search=
     * Default period: this month. meta.totals has the period totals and
     * per-category breakdown.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'account_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['all', Expense::STATUS_COMPLETED, Expense::STATUS_CANCELLED])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        [$companyId, $storeId] = $this->context($request);

        $today = now(BranchMetrics::TIMEZONE);
        $from = $filters['from'] ?? $today->copy()->startOfMonth()->toDateString();
        $to = $filters['to'] ?? $today->toDateString();
        $status = $filters['status'] ?? 'all';

        $query = Expense::query()
            ->forContext($companyId, $storeId)
            ->search(trim((string) ($filters['search'] ?? '')))
            ->when($filters['category'] ?? null, fn(Builder $q, $c) => $q->where('expense_category', $c))
            ->when($filters['account_id'] ?? null, fn(Builder $q, $id) => $q->where('account_id', $id))
            ->when($status !== 'all', fn(Builder $q) => $q->where('status', $status))
            ->whereDate('expense_date', '>=', $from)
            ->whereDate('expense_date', '<=', $to);

        $byCategory = (clone $query)
            ->where('status', Expense::STATUS_COMPLETED)
            ->selectRaw('expense_category, SUM(amount) AS total, COUNT(*) AS count')
            ->groupBy('expense_category')
            ->orderByDesc('total')
            ->get()
            ->map(fn($r) => [
                'category' => $r->expense_category,
                'total' => $this->money($r->total),
                'count' => (int) $r->count,
            ]);

        $page = $query
            ->with(['account:id,account_name', 'creator:id,name'])
            ->latest('expense_date')
            ->latest('id')
            ->paginate($this->perPage($request));

        return $this->paginated($page, fn(Expense $e) => $this->expensePayload($e), [
            'period' => ['from' => $from, 'to' => $to],
            'totals' => [
                'completed_total' => $this->money($byCategory->sum('total')),
                'by_category' => $byCategory->values(),
            ],
        ]);
    }

    /** GET /expenses/categories — suggestions for the category picker. */
    public function categories(Request $request): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        return $this->ok([
            'categories' => $this->expenses->categories($companyId, $storeId),
            'payment_modes' => ExpenseService::paymentModes(),
        ]);
    }

    /** GET /expenses/{id} */
    public function show(Request $request, int $expense): JsonResponse
    {
        return $this->ok($this->expensePayload($this->find($request, $expense), true));
    }

    /**
     * POST /expenses
     * { account_id, expense_date, expense_category, amount, payment_mode,
     *   payee_name?, reference_no?, remarks? }
     * The amount is paid out of the chosen cash/bank account; fails if the
     * account balance is not enough.
     */
    public function store(Request $request): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        $input = $request->all();
        $input['expense_date'] = $input['expense_date'] ?? BranchMetrics::today();

        $validated = validator($input, ExpenseService::rules())->validate();

        $expense = $this->expenses->create($validated, $companyId, $storeId, $request->user()->id);

        return $this->created(
            $this->expensePayload($expense->fresh(), true),
            "Expense {$expense->expense_no} recorded."
        );
    }

    /** POST /expenses/{id}/cancel { remarks? } — reverses the account entry. */
    public function cancel(Request $request, int $expense): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);
        $request->validate(['remarks' => ['nullable', 'string', 'max:1000']]);

        $model = $this->find($request, $expense);

        $model = $this->expenses->cancel(
            $model,
            $companyId,
            $storeId,
            $request->user()->id,
            $request->input('remarks')
        );

        return $this->ok($this->expensePayload($model->fresh(), true), 'Expense cancelled.');
    }

    private function find(Request $request, int $id): Expense
    {
        [$companyId, $storeId] = $this->context($request);

        return Expense::query()->forContext($companyId, $storeId)->findOrFail($id);
    }

    private function expensePayload(Expense $e, bool $detailed = false): array
    {
        $e->loadMissing(['account:id,account_name', 'creator:id,name']);

        $data = [
            'id' => $e->id,
            'expense_no' => $e->expense_no,
            'expense_date' => $this->date($e->expense_date),
            'category' => $e->expense_category,
            'payee_name' => $e->payee_name,
            'amount' => $this->money($e->amount),
            'payment_mode' => $e->payment_mode,
            'account' => $e->account?->account_name,
            'status' => $e->status,
        ];

        if ($detailed) {
            $e->loadMissing('canceller:id,name');
            $data += [
                'account_id' => $e->account_id,
                'reference_no' => $e->reference_no,
                'remarks' => $e->remarks,
                'created_by' => $e->creator?->name,
                'cancelled_by' => $e->canceller?->name,
                'cancelled_at' => $e->cancelled_at?->toIso8601String(),
            ];
        }

        return $data;
    }
}
