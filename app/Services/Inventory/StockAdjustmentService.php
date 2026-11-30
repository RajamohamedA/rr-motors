<?php

namespace App\Services\Inventory;

use App\Models\Godown;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Stock count corrections (increase / decrease) shared by the web
 * Stock Adjustment screen and the mobile API.
 * Moved verbatim from StockAdjustmentController.
 */
class StockAdjustmentService
{
    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    public static function rules(): array
    {
        return [
            'adjustment_date' => ['required', 'date'],
            'type' => ['required', Rule::in(['increase', 'decrease'])],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => [
                'required',
                'integer',
                'exists:products,id',
            ],
            'items.*.godown_id' => [
                'nullable',
                'integer',
                'exists:godowns,id',
            ],
            'items.*.qty' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * @param array $validated Data validated against self::rules().
     */
    public function create(
        array $validated,
        int $companyId,
        int $storeId,
        ?int $userId
    ): StockAdjustment {
        $this->ensureUniqueItemLocations($validated['items']);

        return DB::transaction(function () use (
            $validated,
            $companyId,
            $storeId,
            $userId
        ) {
            $adjustment = StockAdjustment::query()->create([
                'company_id' => $companyId,
                'store_id' => $storeId,
                'adjustment_date' => $validated['adjustment_date'],
                'adjustment_no' => $this->generateAdjustmentNo($storeId),
                'type' => $validated['type'],
                'remarks' => $this->nullableText(
                    $validated['remarks'] ?? null
                ),
                'status' => 'Completed',
                'created_by' => $userId,
            ]);

            foreach ($validated['items'] as $index => $item) {
                $this->applyItem(
                    $adjustment,
                    $item,
                    $index,
                    $companyId,
                    $storeId,
                    $validated['type'],
                    'STOCK_ADJUSTMENT'
                );
            }

            return $adjustment;
        }, 3);
    }

    public function ensureUniqueItemLocations(array $items): void
    {
        $seen = [];

        foreach ($items as $index => $item) {
            $key = (int) $item['product_id']
                . ':'
                . ($item['godown_id'] ?? 'shop');

            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" =>
                    'The same product and stock location is listed more than once.',
                ]);
            }

            $seen[$key] = true;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Apply / Reverse Stock
    |--------------------------------------------------------------------------
    */

    public function applyItem(
        StockAdjustment $adjustment,
        array $item,
        int $index,
        int $companyId,
        int $storeId,
        string $type,
        string $transactionType
    ): void {
        $product = Product::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('status', true)
            ->lockForUpdate()
            ->find((int) $item['product_id']);

        if (!$product) {
            throw ValidationException::withMessages([
                "items.{$index}.product_id" =>
                'The selected product is unavailable in this branch.',
            ]);
        }

        $godownId = filled($item['godown_id'] ?? null)
            ? (int) $item['godown_id']
            : null;

        $this->ensureGodown($godownId, $companyId, $storeId, $index);

        $quantity = round((float) $item['qty'], 2);
        $unitCost = round((float) $item['unit_cost'], 2);
        $before = $this->lockedCurrentStock(
            $companyId,
            $storeId,
            $godownId,
            $product->id
        );

        if ($type === 'decrease' && $quantity > $before) {
            throw ValidationException::withMessages([
                "items.{$index}.qty" =>
                'Quantity exceeds available stock of '
                    . $this->formatQuantity($before)
                    . '.',
            ]);
        }

        $after = round(
            $type === 'increase'
                ? $before + $quantity
                : $before - $quantity,
            2
        );
        $totalCost = round($quantity * $unitCost, 2);

        $adjustment->items()->create([
            'product_id' => $product->id,
            'godown_id' => $godownId,
            'qty' => $quantity,
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'stock_before' => $before,
            'stock_after' => $after,
        ]);

        $this->createLedger(
            $adjustment,
            $product,
            $godownId,
            $type === 'increase' ? $quantity : 0,
            $type === 'decrease' ? $quantity : 0,
            $after,
            $unitCost,
            $totalCost,
            $transactionType
        );

        if ($godownId === null) {
            $product->update(['current_stock' => $after]);
        }
    }

    public function reverseItem(
        StockAdjustment $adjustment,
        mixed $item,
        int $index,
        int $companyId,
        int $storeId,
        string $transactionType
    ): void {
        $product = Product::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->lockForUpdate()
            ->findOrFail($item->product_id);

        $godownId = $item->godown_id !== null
            ? (int) $item->godown_id
            : null;
        $quantity = round((float) $item->qty, 2);
        $before = $this->lockedCurrentStock(
            $companyId,
            $storeId,
            $godownId,
            $product->id
        );

        $reverseType = $adjustment->type === 'increase'
            ? 'decrease'
            : 'increase';

        if ($reverseType === 'decrease' && $quantity > $before) {
            throw ValidationException::withMessages([
                'adjustment' =>
                'Cannot reverse item '
                    . ($index + 1)
                    . ' because only '
                    . $this->formatQuantity($before)
                    . ' is currently available.',
            ]);
        }

        $after = round(
            $reverseType === 'increase'
                ? $before + $quantity
                : $before - $quantity,
            2
        );
        $unitCost = round((float) $item->unit_cost, 2);

        $this->createLedger(
            $adjustment,
            $product,
            $godownId,
            $reverseType === 'increase' ? $quantity : 0,
            $reverseType === 'decrease' ? $quantity : 0,
            $after,
            $unitCost,
            round($quantity * $unitCost, 2),
            $transactionType
        );

        if ($godownId === null) {
            $product->update(['current_stock' => $after]);
        }
    }

    public function createLedger(
        StockAdjustment $adjustment,
        Product $product,
        ?int $godownId,
        float $qtyIn,
        float $qtyOut,
        float $balance,
        float $unitCost,
        float $totalCost,
        string $transactionType
    ): void {
        StockLedger::query()->create([
            'company_id' => $adjustment->company_id,
            'store_id' => $adjustment->store_id,
            'godown_id' => $godownId,
            'product_id' => $product->id,
            'transaction_date' => $adjustment->adjustment_date,
            'transaction_type' => $transactionType,
            'reference_id' => $adjustment->id,
            'reference_no' => $adjustment->adjustment_no,
            'qty_in' => $qtyIn,
            'qty_out' => $qtyOut,
            'balance_qty' => $balance,
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'remarks' => $adjustment->remarks,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Stock Helpers
    |--------------------------------------------------------------------------
    */

    public function currentStock(
        int $companyId,
        int $storeId,
        ?int $godownId,
        int $productId
    ): float {
        return round(
            (float) ($this->stockLocationQuery(
                $companyId,
                $storeId,
                $godownId,
                $productId
            )
                ->latest('id')
                ->value('balance_qty') ?? 0),
            2
        );
    }

    public function lockedCurrentStock(
        int $companyId,
        int $storeId,
        ?int $godownId,
        int $productId
    ): float {
        $ledger = $this->stockLocationQuery(
            $companyId,
            $storeId,
            $godownId,
            $productId
        )
            ->latest('id')
            ->lockForUpdate()
            ->first(['id', 'balance_qty']);

        return round((float) ($ledger?->balance_qty ?? 0), 2);
    }

    public function stockLocationQuery(
        int $companyId,
        int $storeId,
        ?int $godownId,
        int $productId
    ): Builder {
        return StockLedger::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->when(
                $godownId === null,
                fn(Builder $query) => $query->whereNull('godown_id'),
                fn(Builder $query) => $query->where(
                    'godown_id',
                    $godownId
                )
            );
    }

    public function ensureGodown(
        ?int $godownId,
        int $companyId,
        int $storeId,
        ?int $itemIndex = null
    ): void {
        if ($godownId === null) {
            return;
        }

        $exists = Godown::query()
            ->where('company_id', $companyId)
            ->where('store_id', $storeId)
            ->where('status', true)
            ->whereKey($godownId)
            ->exists();

        if (!$exists) {
            $key = $itemIndex === null
                ? 'godown_id'
                : "items.{$itemIndex}.godown_id";

            throw ValidationException::withMessages([
                $key => 'The selected Godown is unavailable in this branch.',
            ]);
        }
    }

    public function generateAdjustmentNo(int $storeId): string
    {
        do {
            $number = 'ADJ-'
                . $storeId
                . '-'
                . now()->format('YmdHis')
                . '-'
                . Str::upper(Str::random(4));
        } while (
            StockAdjustment::query()
            ->where('adjustment_no', $number)
            ->exists()
        );

        return $number;
    }

    public function nullableText(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    public function formatQuantity(float $quantity): string
    {
        return number_format($quantity, 2, '.', '');
    }
}
