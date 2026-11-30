<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sales;
use App\Models\StockAdjustment;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The web screens now save through the same services as the mobile API.
 * These tests post to the web routes to prove that wiring still works.
 */
class WebSharedServicesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private Store $store;
    private Product $product;
    private Account $cash;
    private Supplier $supplier;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['company_name' => 'Web Co', 'company_code' => 'WEB', 'status' => true]);
        $this->store = Store::create([
            'company_id' => $this->company->id, 'store_name' => 'Main', 'store_code' => 'WEB-B001',
            'branch_number' => 1, 'status' => true,
        ]);

        $category = DB::table('categories')->insertGetId([
            'company_id' => $this->company->id, 'store_id' => $this->store->id, 'name' => 'Filters',
        ]);
        $unit = DB::table('units')->insertGetId([
            'company_id' => $this->company->id, 'store_id' => $this->store->id,
            'unit_name' => 'Pieces', 'short_name' => 'pcs',
        ]);
        $this->product = Product::create([
            'company_id' => $this->company->id, 'store_id' => $this->store->id,
            'category_id' => $category, 'unit_id' => $unit,
            'product_code' => 'OF-1', 'product_name' => 'Oil Filter',
            'purchase_price' => 180, 'selling_price' => 280, 'gst_percent' => 18,
            'minimum_stock' => 5, 'status' => true,
        ]);
        $this->cash = Account::create([
            'company_id' => $this->company->id, 'store_id' => $this->store->id,
            'account_code' => 'CASH', 'account_name' => 'Cash', 'account_type' => Account::TYPE_CASH,
            'payment_mode' => 'cash', 'opening_balance' => 5000, 'opening_balance_date' => '2026-01-01',
            'status' => true,
        ]);
        $this->supplier = Supplier::create([
            'company_id' => $this->company->id, 'supplier_code' => 'S1', 'supplier_name' => 'Filter Co', 'status' => true,
        ]);
        $this->supplier->stores()->attach($this->store->id);

        $this->user = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $this->user->stores()->attach($this->store->id);
        $permissions = [
            'purchase.create', 'sales.create', 'sales.view', 'customer.create', 'customer.edit',
            'customer-payment.create', 'expense.create', 'expense.delete', 'product.create', 'product.edit',
            'stock-adjustment.create',
        ];
        foreach ($permissions as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $this->user->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function web(): static
    {
        return $this->actingAs($this->user)->withSession([
            'active_company_id' => $this->company->id,
            'active_store_id' => $this->store->id,
        ]);
    }

    public function test_web_purchase_sale_customer_payment_flow(): void
    {
        $this->web()->post('/purchases', [
            'supplier_id' => $this->supplier->id,
            'purchase_date' => now()->toDateString(),
            'invoice_no' => 'FC-1',
            'tax_type' => 'gst',
            'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'purchase_price' => 180, 'gst_percent' => 18]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertEquals(1, Purchase::count());
        $this->assertEquals(10, (float) $this->product->fresh()->current_stock);

        $this->web()->post('/customers', [
            'customer_name' => 'Web Garage', 'mobile' => '9111111111', 'balance_type' => 'Dr', 'status' => true,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $customer = Customer::where('customer_name', 'Web Garage')->firstOrFail();

        $this->web()->post('/sales', [
            'invoice_date' => now()->toDateString(),
            'billing_type' => 'gst',
            'customer_id' => $customer->id,
            'sale_source' => 'customer',
            'product_id' => [$this->product->id],
            'godown_id' => [null],
            'qty' => [2],
            'sale_price' => [280],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $sale = Sales::firstOrFail();
        $this->assertEquals(8, (float) $this->product->fresh()->current_stock);
        $this->assertGreaterThan(0, (float) $sale->balance_amount);

        $this->web()->post('/customer-payments', [
            'customer_id' => $customer->id,
            'account_id' => $this->cash->id,
            'payment_date' => now()->toDateString(),
            'amount' => $sale->balance_amount,
            'payment_mode' => 'Cash',
            'allocations' => [['sale_id' => $sale->id, 'amount' => $sale->balance_amount]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertEquals('Paid', $sale->fresh()->payment_status);
    }

    public function test_web_payment_mode_typo_is_fixed_for_bank_transfer(): void
    {
        $bank = Account::create([
            'company_id' => $this->company->id, 'store_id' => $this->store->id,
            'account_code' => 'BANK', 'account_name' => 'HDFC', 'account_type' => Account::TYPE_BANK,
            'payment_mode' => 'bank_transfer', 'status' => true,
        ]);
        $customer = Customer::create([
            'company_id' => $this->company->id, 'customer_code' => 'CUS000009', 'customer_name' => 'Advance Payer',
            'customer_type' => 'regular', 'status' => true,
        ]);
        $customer->stores()->attach($this->store->id);

        $this->web()->post('/customer-payments', [
            'customer_id' => $customer->id,
            'account_id' => $bank->id,
            'payment_date' => now()->toDateString(),
            'amount' => 500,
            'payment_mode' => 'Bank Transfer',
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_web_expense_create_and_cancel(): void
    {
        $this->web()->post('/expenses', [
            'account_id' => $this->cash->id,
            'expense_date' => now()->toDateString(),
            'expense_category' => 'Rent',
            'amount' => 1000,
            'payment_mode' => 'cash',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $expense = Expense::firstOrFail();
        $this->assertEquals(4000, $this->cash->fresh()->balanceUntil());

        $this->web()->patch("/expenses/{$expense->id}/cancel")->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($expense->fresh()->isCancelled());
    }

    public function test_web_product_create_and_stock_adjustment(): void
    {
        $this->web()->post('/products', [
            'product_name' => 'Air Filter',
            'category_id' => $this->product->category_id,
            'unit_id' => $this->product->unit_id,
            'gst_percent' => 18,
            'purchase_price' => 420, 'selling_price' => 650, 'wholesale_price' => 600,
            'mechanic_price' => 620, 'mrp' => 700,
            'minimum_stock' => 3, 'status' => true,
            'opening_stock' => 4, 'opening_location' => 'shop',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $air = Product::where('product_name', 'Air Filter')->firstOrFail();
        $this->assertEquals(4, (float) $air->current_stock);

        $this->web()->post('/stock-adjustments', [
            'adjustment_date' => now()->toDateString(),
            'type' => 'decrease',
            'items' => [['product_id' => $air->id, 'qty' => 1, 'unit_cost' => 420]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertEquals(1, StockAdjustment::count());
        $this->assertEquals(3, (float) $air->fresh()->current_stock);
    }

    public function test_web_company_admin_creates_branch(): void
    {
        $role = Role::query()->firstOrCreate(['name' => 'Company Admin', 'guard_name' => 'web']);
        $this->user->assignRole($role);

        $this->actingAs($this->user)->post('/company/branches', ['store_name' => 'Second Branch'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $branch = Store::where('store_name', 'Second Branch')->firstOrFail();
        $this->assertSame('WEB-B002', $branch->store_code);
        $this->assertFalse((bool) $branch->status);
    }
}
