<?php

namespace App\Services\Payments;

use App\Models\Account;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\CustomerPaymentAllocation;
use App\Models\Sales;
use App\Services\AccountTransactionService;
use App\Services\CustomerLedgerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Customer receipt (collecting dues) shared by the web screen and the
 * mobile API. Moved from CustomerPaymentController.
 */
class CustomerPaymentService
{
    public function __construct(
        private readonly CustomerLedgerService $customerLedgerService,
        private readonly AccountTransactionService $accountTransactionService
    ) {}

    public static function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer'],
            'account_id' => ['required', 'integer'],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'payment_mode' => [
                'required',
                'string',
                Rule::in(self::paymentModes()),
            ],
            'reference_no' => ['nullable', 'string', 'max:150'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.sale_id' => ['required', 'integer', 'distinct'],
            'allocations.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
        ];
    }

    /**
     * Record a receipt, allocate it to invoices, post the cash/bank entry
     * and the customer ledger entry. Any unallocated part stays as advance.
     *
     * @param array $validated Data validated against self::rules().
     */
    public function create(
        array $validated,
        int $companyId,
        int $storeId,
        int $userId
    ): CustomerPayment {
        $customerLedgerService = $this->customerLedgerService;
        $accountTransactionService = $this->accountTransactionService;

        return DB::transaction(function () use (
            $validated,
            $companyId,
            $storeId,
            $userId,
            $customerLedgerService,
            $accountTransactionService
        ): CustomerPayment {
            $customer = $this->customerQuery($companyId, $storeId)

                ->lockForUpdate()

                ->findOrFail((int) $validated['customer_id']);



            $account = Account::query()

                ->where('company_id', $companyId)

                ->where('store_id', $storeId)

                ->where('status', true)

                ->lockForUpdate()

                ->findOrFail((int) $validated['account_id']);



            if (!$this->accountSupportsPaymentMode($account, $validated['payment_mode'])) {

                throw ValidationException::withMessages([

                    'payment_mode' =>

                    'The payment mode does not match the selected cash/bank account.',

                ]);
            }



            $allocations = collect($validated['allocations'] ?? [])

                ->map(fn(array $allocation): array => [

                    'sale_id' => (int) $allocation['sale_id'],

                    'amount' => round((float) $allocation['amount'], 2),

                ])

                ->filter(fn(array $allocation): bool => $allocation['amount'] > 0)

                ->values();



            $allocatedTotal = round((float) $allocations->sum('amount'), 2);

            $paymentAmount = round((float) $validated['amount'], 2);



            if ($allocatedTotal > $paymentAmount + 0.009) {

                throw ValidationException::withMessages([

                    'allocations' =>

                    'The allocated invoice amount cannot exceed the receipt amount.',

                ]);
            }



            $payment = CustomerPayment::create([

                'company_id' => $companyId,

                'store_id' => $storeId,

                'customer_id' => $customer->id,

                'sale_id' => null,

                'account_id' => $account->id,

                'receipt_no' => 'TMP-' . Str::uuid(),

                'payment_date' => $validated['payment_date'],

                'amount' => $paymentAmount,

                'payment_mode' => $validated['payment_mode'],

                'reference_no' => $this->nullableString($validated['reference_no'] ?? null),

                'status' => CustomerPayment::STATUS_COMPLETED,

                'remarks' => $this->nullableString($validated['remarks'] ?? null),

                'created_by' => $userId,

            ]);



            $payment->update([

                'receipt_no' => 'RCPT' . str_pad(

                    (string) $payment->id,

                    6,

                    '0',

                    STR_PAD_LEFT

                ),

            ]);



            foreach ($allocations as $allocation) {

                $sale = Sales::query()

                    ->where('company_id', $companyId)

                    ->where('store_id', $storeId)

                    ->where('customer_id', $customer->id)

                    ->where('status', '!=', 'Cancelled')

                    ->lockForUpdate()

                    ->findOrFail($allocation['sale_id']);



                $outstanding = round((float) $sale->balance_amount, 2);



                if ($allocation['amount'] > $outstanding + 0.009) {

                    throw ValidationException::withMessages([

                        'allocations' => sprintf(

                            'Allocation for invoice %s cannot exceed its outstanding amount of %.2f.',

                            $sale->invoice_no,

                            $outstanding

                        ),

                    ]);
                }



                CustomerPaymentAllocation::create([

                    'company_id' => $companyId,

                    'store_id' => $storeId,

                    'customer_payment_id' => $payment->id,

                    'sale_id' => $sale->id,

                    'allocated_amount' => $allocation['amount'],

                ]);



                $newPaid = round((float) $sale->paid_amount + $allocation['amount'], 2);

                $newBalance = max(0, round((float) $sale->balance_amount - $allocation['amount'], 2));



                $sale->update([

                    'paid_amount' => $newPaid,

                    'balance_amount' => $newBalance,

                    'payment_status' => $this->salePaymentStatus($newPaid, $newBalance),

                ]);
            }



            $accountTransactionService->postCustomerReceipt(

                $payment,

                $userId

            );



            $customerLedgerService->postCustomerPayment(

                $payment,

                $userId

            );



            return $payment;
        }, 3);
    }

    /**
     * Allocate [amount] to the customer's unpaid invoices, oldest first.
     *
     * @return array<int, array{sale_id:int, amount:float}>
     */
    public function oldestFirstAllocations(
        int $customerId,
        float $amount,
        int $companyId,
        int $storeId
    ): array {
        $remaining = round($amount, 2);
        $allocations = [];

        $sales = Sales::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId)
            ->where('status', '!=', 'Cancelled')
            ->where('balance_amount', '>', 0)
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get(['id', 'balance_amount']);

        foreach ($sales as $sale) {
            if ($remaining <= 0.009) {
                break;
            }

            $take = round(min($remaining, (float) $sale->balance_amount), 2);

            if ($take > 0) {
                $allocations[] = ['sale_id' => (int) $sale->id, 'amount' => $take];
                $remaining = round($remaining - $take, 2);
            }
        }

        return $allocations;
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------

    */



    public function customerQuery(

        int $companyId,

        int $storeId

    ): Builder {

        return Customer::query()

            ->where('company_id', $companyId)

            ->where('status', true)

            ->whereHas('stores', function (Builder $query) use ($storeId): void {

                $query->where('stores.id', $storeId);
            });
    }

    public function salePaymentStatus(

        float $paidAmount,

        float $balanceAmount

    ): string {

        if ($balanceAmount <= 0.009) {

            return 'Paid';
        }



        return $paidAmount > 0.009

            ? 'Partially Paid'

            : 'Unpaid';
    }

    public function accountSupportsPaymentMode(

        Account $account,

        string $paymentMode

    ): bool {

        $accountMode = $this->normalizePaymentMode((string) $account->payment_mode);



        return $accountMode === ''

            || $accountMode === $this->normalizePaymentMode($paymentMode);
    }

    public function normalizePaymentMode(string $paymentMode): string

    {

        $mode = str_replace(

            ['-', ' '],

            '_',

            strtolower(trim($paymentMode))

        );



        return match ($mode) {

            'upi', 'phonepe', 'g_pay' => 'gpay',

            'bank', 'banktransfer', 'cheque' => 'bank_transfer',

            default => $mode,
        };
    }

    public static function paymentModes(): array

    {

        return [

            'Cash',

            'GPay',

            'PhonePe',

            'UPI',

            'Card',

            'Bank Transfer',

            'Cheque',

        ];
    }

    private function nullableString(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
