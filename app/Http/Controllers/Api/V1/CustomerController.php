<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\Sales;
use App\Services\CustomerLedgerService;
use App\Services\Customers\CustomerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Customers of the selected branch with their outstanding balance.
 */
class CustomerController extends ApiController
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly CustomerLedgerService $ledger
    ) {}

    /**
     * GET /customers?search=&has_due=1&sort=due|name&include_walk_in=0
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'has_due' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['due', 'name', 'recent'])],
            'include_walk_in' => ['nullable', 'boolean'],
            'include_inactive' => ['nullable', 'boolean'],
        ]);
        [$companyId, $storeId] = $this->context($request);
        $search = trim((string) ($filters['search'] ?? ''));

        $query = Customer::query()
            ->where('company_id', $companyId)
            ->forStore($storeId)
            ->when(!($filters['include_walk_in'] ?? false), fn(Builder $q) => $q->regular())
            ->when(!($filters['include_inactive'] ?? false), fn(Builder $q) => $q->active())
            ->when($search !== '', fn(Builder $q) => $q->where(function (Builder $q) use ($search) {
                $like = '%' . $search . '%';
                $q->where('customer_name', 'like', $like)
                    ->orWhere('customer_code', 'like', $like)
                    ->orWhere('mobile', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('gst_number', 'like', $like);
            }))
            ->addSelect(['outstanding' => $this->balanceSubquery($companyId, $storeId)]);

        if ($filters['has_due'] ?? false) {
            $query->where($this->balanceSubquery($companyId, $storeId), '>', 0);
        }

        match ($filters['sort'] ?? 'name') {
            'due' => $query->orderByDesc('outstanding')->orderBy('customer_name'),
            'recent' => $query->latest('id'),
            default => $query->orderBy('customer_name'),
        };

        return $this->paginated(
            $query->paginate($this->perPage($request, 30)),
            fn(Customer $c) => $this->customerRow($c),
            ['total_receivable' => app(\App\Services\Api\BranchMetrics::class)->receivable($companyId, $storeId)]
        );
    }

    /** GET /customers/{id} — details, balance, bill counts, unpaid invoices. */
    public function show(Request $request, int $customer): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);
        $model = $this->find($request, $customer);

        $sales = Sales::query()
            ->forContext($companyId, $storeId)
            ->where('customer_id', $model->id)
            ->where('status', '!=', 'Cancelled');

        $unpaid = (clone $sales)
            ->where('balance_amount', '>', 0)
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get(['id', 'invoice_no', 'invoice_date', 'grand_total', 'paid_amount', 'balance_amount', 'payment_status']);

        $data = $this->customerRow($model, true);
        $data['outstanding'] = $this->ledger->currentBalance($companyId, $storeId, $model->id);
        $data['stats'] = [
            'bills' => (clone $sales)->count(),
            'total_bought' => $this->money((clone $sales)->sum('grand_total')),
            'last_bill_date' => $this->date((clone $sales)->max('invoice_date')),
        ];
        $data['unpaid_invoices'] = $unpaid->map(fn(Sales $s) => [
            'id' => $s->id,
            'invoice_no' => $s->invoice_no,
            'invoice_date' => $this->date($s->invoice_date),
            'grand_total' => $this->money($s->grand_total),
            'paid_amount' => $this->money($s->paid_amount),
            'balance_amount' => $this->money($s->balance_amount),
            'payment_status' => $s->payment_status,
        ])->values();

        return $this->ok($data);
    }

    /**
     * GET /customers/{id}/ledger?from=&to= — every sale, receipt, return,
     * with running balance (positive = customer owes you).
     */
    public function ledger(Request $request, int $customer): JsonResponse
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        [$companyId, $storeId] = $this->context($request);
        $model = $this->find($request, $customer);

        $from = $request->query('from');
        $to = $request->query('to');

        $opening = 0.0;
        if ($from) {
            $opening = round((float) CustomerLedgerEntry::query()
                ->forContext($companyId, $storeId)
                ->forCustomer($model->id)
                ->whereDate('transaction_date', '<', $from)
                ->selectRaw('COALESCE(SUM(debit - credit), 0) AS b')
                ->value('b'), 2);
        }

        $entries = CustomerLedgerEntry::query()
            ->forContext($companyId, $storeId)
            ->forCustomer($model->id)
            ->when($from, fn($q) => $q->whereDate('transaction_date', '>=', $from))
            ->when($to, fn($q) => $q->whereDate('transaction_date', '<=', $to))
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $running = $opening;
        $rows = $entries->map(function (CustomerLedgerEntry $e) use (&$running) {
            $running = round($running + (float) $e->debit - (float) $e->credit, 2);

            return [
                'id' => $e->id,
                'date' => $this->date($e->transaction_date),
                'type' => $e->transaction_type,
                'reference_no' => $e->reference_no,
                'debit' => $this->money($e->debit),
                'credit' => $this->money($e->credit),
                'balance' => $running,
                'is_reversal' => (bool) $e->is_reversal,
                'remarks' => $e->remarks,
            ];
        });

        return $this->ok([
            'customer' => ['id' => $model->id, 'name' => $model->customer_name],
            'opening_balance' => $opening,
            'closing_balance' => $running,
            'entries' => $rows->values(),
        ]);
    }

    /**
     * POST /customers
     * If a customer with the same GST/mobile/email already exists in the
     * company, returns 409 with `existing_customer` — call
     * POST /customers/{id}/add-to-branch instead of creating a duplicate.
     */
    public function store(Request $request): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        $input = $request->all() + ['balance_type' => 'Dr', 'status' => true];
        $validated = $this->customers->normalizeCustomerData(
            validator($input, $this->customers->rules($companyId))->validate()
        );

        $duplicate = $this->customers->findDuplicate(
            companyId: $companyId,
            gstNumber: $validated['gst_number'] ?? null,
            mobile: $validated['mobile'] ?? null,
            email: $validated['email'] ?? null
        );

        if ($duplicate) {
            $inBranch = $duplicate->stores()->where('stores.id', $storeId)->exists();

            return response()->json([
                'message' => $inBranch
                    ? "Customer {$duplicate->customer_name} already exists in this branch."
                    : 'This customer already exists in another branch. Add them to this branch instead.',
                'existing_customer' => [
                    'id' => $duplicate->id,
                    'code' => $duplicate->customer_code,
                    'name' => $duplicate->customer_name,
                    'mobile' => $duplicate->mobile,
                    'in_this_branch' => $inBranch,
                ],
            ], 409);
        }

        $customer = $this->customers->create($validated, $companyId, $storeId, $request->user()->id);

        return $this->created($this->customerRow($customer->fresh(), true), 'Customer created.');
    }

    /** PUT /customers/{id} */
    public function update(Request $request, int $customer): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);
        $model = $this->find($request, $customer);

        abort_if((bool) $model->is_system_customer, 422, 'System customers cannot be modified.');

        $input = $request->all() + [
            'balance_type' => $model->balance_type ?? 'Dr',
            'status' => (bool) $model->status,
        ];
        $validated = $this->customers->normalizeCustomerData(
            validator($input, $this->customers->rules($companyId, $model->id))->validate()
        );

        $duplicate = $this->customers->findDuplicate(
            companyId: $companyId,
            gstNumber: $validated['gst_number'] ?? null,
            mobile: $validated['mobile'] ?? null,
            email: $validated['email'] ?? null,
            ignoreCustomerId: $model->id
        );

        abort_if(
            (bool) $duplicate,
            409,
            "Another customer already uses the same GST, mobile or email: {$duplicate?->customer_name}."
        );

        $model = $this->customers->update($model, $validated, $companyId, $storeId, $request->user()->id);

        return $this->ok($this->customerRow($model, true), 'Customer updated.');
    }

    /** POST /customers/{id}/add-to-branch — existing company customer. */
    public function addToBranch(Request $request, int $customer): JsonResponse
    {
        [$companyId, $storeId] = $this->context($request);

        $model = Customer::query()->where('company_id', $companyId)->findOrFail($customer);
        $this->customers->attachToBranch($model, $companyId, $storeId);

        return $this->ok($this->customerRow($model->fresh(), true), 'Customer added to this branch.');
    }

    // ---------------------------------------------------------------- helpers

    private function balanceSubquery(int $companyId, int $storeId)
    {
        return CustomerLedgerEntry::query()
            ->selectRaw('COALESCE(SUM(debit - credit), 0)')
            ->whereColumn('customer_ledger_entries.customer_id', 'customers.id')
            ->where('customer_ledger_entries.company_id', $companyId)
            ->where('customer_ledger_entries.store_id', $storeId);
    }

    private function find(Request $request, int $id): Customer
    {
        [$companyId, $storeId] = $this->context($request);

        return Customer::query()
            ->where('company_id', $companyId)
            ->forStore($storeId)
            ->findOrFail($id);
    }

    private function customerRow(Customer $c, bool $detailed = false): array
    {
        $data = [
            'id' => $c->id,
            'code' => $c->customer_code,
            'name' => $c->customer_name,
            'mobile' => $c->mobile,
            'city' => $c->city,
            'gst_number' => $c->gst_number,
            'credit_limit' => $this->money($c->credit_limit),
            'outstanding' => $c->outstanding !== null ? $this->money($c->outstanding) : null,
            'is_walk_in' => $c->customer_type === 'walk_in',
            'is_active' => (bool) $c->status,
        ];

        if ($detailed) {
            $data += [
                'contact_person' => $c->contact_person,
                'phone' => $c->phone,
                'email' => $c->email,
                'billing_address' => $c->billing_address,
                'shipping_address' => $c->shipping_address,
                'state' => $c->state,
                'pincode' => $c->pincode,
                'pan_number' => $c->pan_number,
                'credit_days' => (int) $c->credit_days,
                'opening_balance' => $this->money($c->opening_balance),
                'balance_type' => $c->balance_type,
                'remarks' => $c->remarks,
            ];
        }

        return $data;
    }
}
