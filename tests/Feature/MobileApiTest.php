<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * End-to-end tests for the mobile API (/api/v1).
 */
class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    private const ALL_PERMISSIONS = [
        'dashboard.view', 'reports.view',
        'product.view', 'product.create', 'product.edit', 'stock.view', 'stock.adjust',
        'stock-adjustment.view', 'stock-adjustment.create',
        'purchase.view', 'purchase.create',
        'sales.view', 'sales.create', 'sales.print',
        'customer.view', 'customer.show', 'customer.create', 'customer.edit',
        'customer-payment.view', 'customer-payment.show', 'customer-payment.create',
        'expense.view', 'expense.show', 'expense.create', 'expense.delete',
    ];

    private Company $company;
    private Store $store;
    private Product $product;
    private Account $cash;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['company_name' => 'RR Motors', 'company_code' => 'RRM', 'status' => true]);
        $this->store = $this->makeBranch($this->company, 'RRM-B001', 1);

        $category = DB::table('categories')->insertGetId([
            'company_id' => $this->company->id, 'store_id' => $this->store->id, 'name' => 'Brakes',
        ]);
        $unit = DB::table('units')->insertGetId([
            'company_id' => $this->company->id, 'store_id' => $this->store->id,
            'unit_name' => 'Pieces', 'short_name' => 'pcs',
        ]);

        $this->product = Product::create([
            'company_id' => $this->company->id, 'store_id' => $this->store->id,
            'category_id' => $category, 'unit_id' => $unit,
            'product_code' => 'BP-108', 'product_name' => 'Front Brake Pads',
            'purchase_price' => 800, 'selling_price' => 1200, 'gst_percent' => 18,
            'minimum_stock' => 5, 'status' => true,
        ]);

        $this->cash = Account::create([
            'company_id' => $this->company->id, 'store_id' => $this->store->id,
            'account_code' => 'CASH', 'account_name' => 'Cash in Hand',
            'account_type' => Account::TYPE_CASH, 'payment_mode' => 'cash',
            'opening_balance' => 10000, 'opening_balance_date' => '2026-01-01', 'status' => true,
        ]);

        $this->supplier = Supplier::create([
            'company_id' => $this->company->id, 'supplier_code' => 'SUP-1',
            'supplier_name' => 'Bosch Distributor', 'status' => true,
        ]);
        $this->supplier->stores()->attach($this->store->id);
    }

    // ------------------------------------------------------------ helpers

    private function makeBranch(Company $company, string $code, int $number, bool $active = true): Store
    {
        return Store::create([
            'company_id' => $company->id, 'store_name' => "Branch {$code}",
            'store_code' => $code, 'branch_number' => $number, 'status' => $active,
        ]);
    }

    private function staff(array $permissions = self::ALL_PERMISSIONS, ?Store $store = null): User
    {
        $user = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => ($store ?? $this->store)->id,
        ]);
        $user->stores()->attach(($store ?? $this->store)->id);

        foreach ($permissions as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $user->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function companyAdmin(): User
    {
        $user = $this->staff();
        $role = Role::query()->firstOrCreate(['name' => 'Company Admin', 'guard_name' => 'web']);
        $user->assignRole($role);

        return $user;
    }

    private function api(User $user, ?Store $store = null): static
    {
        Sanctum::actingAs($user);

        return $this->withHeaders([
            'Accept' => 'application/json',
            'X-Branch-Id' => (string) ($store ?? $this->store)->id,
        ]);
    }

    private function stockIn(User $user, int $qty = 20): array
    {
        return $this->api($user)->postJson('/api/v1/purchases', [
            'supplier_id' => $this->supplier->id,
            'purchase_date' => now()->toDateString(),
            'invoice_no' => 'BOS-' . uniqid(),
            'tax_type' => 'gst',
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => $qty,
                'purchase_price' => 800,
                'gst_percent' => 18,
            ]],
        ])->assertCreated()->json('data');
    }

    // ------------------------------------------------------------- auth

    public function test_login_with_email_or_mobile_returns_token_and_branches(): void
    {
        $user = $this->staff();
        $user->forceFill(['mobile' => '9845012345'])->save();

        $this->postJson('/api/v1/auth/login', [
            'login' => $user->email, 'password' => 'password', 'device_name' => 'Pixel',
        ])->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.branches.0.id', $this->store->id)
            ->assertJsonStructure(['data' => ['token', 'user' => ['permissions'], 'company']]);

        $this->postJson('/api/v1/auth/login', [
            'login' => '98450 12345', 'password' => 'password', 'device_name' => 'Pixel',
        ])->assertOk();

        $this->postJson('/api/v1/auth/login', [
            'login' => $user->email, 'password' => 'wrong', 'device_name' => 'Pixel',
        ])->assertStatus(422)->assertJsonValidationErrors('login');
    }

    public function test_inactive_user_and_super_admin_cannot_log_in(): void
    {
        $inactive = $this->staff();
        $inactive->forceFill(['status' => false])->save();

        $this->postJson('/api/v1/auth/login', [
            'login' => $inactive->email, 'password' => 'password', 'device_name' => 'x',
        ])->assertStatus(422);

        $super = User::factory()->create(['is_super_user' => true]);
        $this->postJson('/api/v1/auth/login', [
            'login' => $super->email, 'password' => 'password', 'device_name' => 'x',
        ])->assertForbidden();
    }

    public function test_logout_revokes_the_token(): void
    {
        $user = $this->staff();
        $token = $user->createToken('phone')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    // ---------------------------------------------------- branch access

    public function test_branch_header_is_required_and_checked(): void
    {
        $user = $this->staff();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/dashboard')->assertStatus(400);

        $otherBranch = $this->makeBranch($this->company, 'RRM-B002', 2);
        $this->api($user, $otherBranch)->getJson('/api/v1/dashboard')->assertForbidden();

        $otherCompany = Company::create(['company_name' => 'Other', 'company_code' => 'OTH', 'status' => true]);
        $foreign = $this->makeBranch($otherCompany, 'OTH-B001', 1);
        $this->api($user, $foreign)->getJson('/api/v1/products')->assertForbidden();

        $this->api($user)->getJson('/api/v1/dashboard')->assertOk();
    }

    public function test_company_admin_can_use_every_active_branch(): void
    {
        $admin = $this->companyAdmin();
        $second = $this->makeBranch($this->company, 'RRM-B002', 2);

        $this->api($admin, $second)->getJson('/api/v1/dashboard')->assertOk();
        $this->api($admin)->getJson('/api/v1/branches')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_missing_permission_is_forbidden(): void
    {
        $user = $this->staff(['product.view']);

        $this->api($user)->getJson('/api/v1/products')->assertOk();
        $this->api($user)->getJson('/api/v1/sales')->assertForbidden();
        $this->api($user)->postJson('/api/v1/expenses', [])->assertForbidden();
    }

    public function test_records_of_another_branch_are_not_found(): void
    {
        $admin = $this->companyAdmin();
        $second = $this->makeBranch($this->company, 'RRM-B002', 2);

        $this->api($admin, $second)
            ->getJson("/api/v1/products/{$this->product->id}")
            ->assertNotFound();
    }

    // ---------------------------------------------------------- inventory

    public function test_stock_in_raises_stock_and_supplier_dues(): void
    {
        $user = $this->staff();
        $purchase = $this->stockIn($user, 20);

        $this->assertEquals(20, (float) $this->product->fresh()->current_stock);

        $this->api($user)->getJson("/api/v1/products/{$this->product->id}")
            ->assertOk()
            ->assertJsonPath('data.current_stock', 20)
            ->assertJsonPath('data.stock_status', 'in_stock')
            ->assertJsonPath('data.last_purchase.supplier', 'Bosch Distributor');

        $this->api($user)->getJson('/api/v1/suppliers')
            ->assertOk()
            ->assertJsonPath('data.0.payable', $purchase['grand_total']);

        $this->api($user)->getJson("/api/v1/purchases/{$purchase['id']}")
            ->assertOk()->assertJsonPath('data.items.0.quantity', 20);
    }

    public function test_paying_at_purchase_is_rejected_like_the_web(): void
    {
        $user = $this->staff();

        $this->api($user)->postJson('/api/v1/purchases', [
            'supplier_id' => $this->supplier->id,
            'purchase_date' => now()->toDateString(),
            'tax_type' => 'gst',
            'paid_amount' => 100,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'purchase_price' => 800]],
        ])->assertStatus(422)->assertJsonValidationErrors('paid_amount');
    }

    public function test_restock_list_shows_low_and_out_of_stock_items(): void
    {
        $user = $this->staff();
        $this->stockIn($user, 3); // below minimum 5

        $this->api($user)->getJson('/api/v1/stock/restock')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->product->id)
            ->assertJsonPath('data.0.stock_status', 'low_stock')
            ->assertJsonPath('data.0.suggested_order_qty', 7)
            ->assertJsonPath('data.0.last_supplier', 'Bosch Distributor');

        $this->api($user)->getJson('/api/v1/products?stock_status=low_stock')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_product_create_and_update(): void
    {
        $user = $this->staff();
        $payload = [
            'product_name' => 'Clutch Plate',
            'category_id' => $this->product->category_id,
            'unit_id' => $this->product->unit_id,
            'gst_percent' => 18,
            'purchase_price' => 1300,
            'selling_price' => 1850,
            'wholesale_price' => 1700,
            'mechanic_price' => 1750,
            'mrp' => 2000,
            'minimum_stock' => 4,
            'status' => true,
        ];

        $id = $this->api($user)->postJson('/api/v1/products', $payload)
            ->assertCreated()->assertJsonPath('data.name', 'Clutch Plate')->json('data.id');

        $this->api($user)->putJson("/api/v1/products/{$id}", array_merge($payload, ['selling_price' => 1900]))
            ->assertOk()->assertJsonPath('data.selling_price', 1900);
    }

    // ------------------------------------------- sales, customers, dues

    public function test_credit_sale_then_collect_due_settles_the_invoice(): void
    {
        $user = $this->staff();
        $this->stockIn($user, 20);

        $customerId = $this->api($user)->postJson('/api/v1/customers', [
            'customer_name' => 'Raj Auto Works',
            'mobile' => '9845122334',
            'city' => 'Bengaluru',
        ])->assertCreated()->json('data.id');

        $sale = $this->api($user)->postJson('/api/v1/sales', [
            'customer_id' => $customerId,
            'items' => [['product_id' => $this->product->id, 'quantity' => 3]],
            'payments' => [['account_id' => $this->cash->id, 'payment_mode' => 'cash', 'amount' => 1000]],
        ])->assertCreated()->json('data');

        $this->assertEquals(17, (float) $this->product->fresh()->current_stock);
        $this->assertEquals('Partially Paid', $sale['payment_status']);
        $due = $sale['balance_amount'];
        $this->assertEqualsWithDelta($sale['grand_total'] - 1000, $due, 0.01);

        // Customer outstanding equals the unpaid invoice amount.
        $this->api($user)->getJson("/api/v1/customers/{$customerId}")
            ->assertOk()
            ->assertJsonPath('data.outstanding', $due)
            ->assertJsonPath('data.unpaid_invoices.0.id', $sale['id']);

        $this->api($user)->getJson('/api/v1/customers?has_due=1')
            ->assertOk()->assertJsonCount(1, 'data');

        // Collect the due without allocations -> oldest invoice settled.
        $this->api($user)->postJson('/api/v1/customer-payments', [
            'customer_id' => $customerId,
            'account_id' => $this->cash->id,
            'payment_mode' => 'Cash',
            'amount' => $due,
        ])->assertCreated()
            ->assertJsonPath('data.allocations.0.sale_id', $sale['id'])
            ->assertJsonPath('data.unallocated_advance', 0);

        $this->api($user)->getJson("/api/v1/sales/{$sale['id']}")
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'Paid')
            ->assertJsonPath('data.balance_amount', 0);

        $this->api($user)->getJson("/api/v1/customers/{$customerId}")
            ->assertJsonPath('data.outstanding', 0);

        // Ledger shows sale (debit) and receipts (credit), ending at zero.
        $this->api($user)->getJson("/api/v1/customers/{$customerId}/ledger")
            ->assertOk()->assertJsonPath('data.closing_balance', 0);

        // Dashboard reflects today's sale.
        $this->api($user)->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.sales.bills', 1)
            ->assertJsonPath('data.sales.total', $sale['grand_total'])
            ->assertJsonPath('data.receivable', 0);
    }

    public function test_walk_in_sale_must_be_fully_paid(): void
    {
        $user = $this->staff();
        $this->stockIn($user, 5);

        $this->api($user)->postJson('/api/v1/sales', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('payments');

        $this->assertEquals(5, (float) $this->product->fresh()->current_stock, 'rejected sale must not move stock');
    }

    public function test_sale_errors_point_at_the_item(): void
    {
        $user = $this->staff();

        $this->api($user)->postJson('/api/v1/sales', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 0]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.quantity');
    }

    public function test_invoice_list_filters_and_pdf(): void
    {
        $user = $this->staff();
        $this->stockIn($user, 5);
        $customerId = $this->api($user)->postJson('/api/v1/customers', ['customer_name' => 'Apex Motors'])
            ->json('data.id');
        $sale = $this->api($user)->postJson('/api/v1/sales', [
            'customer_id' => $customerId,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->assertCreated()->json('data');

        $this->api($user)->getJson('/api/v1/sales?payment_status=Unpaid&search=Apex')
            ->assertOk()
            ->assertJsonPath('data.0.invoice_no', $sale['invoice_no'])
            ->assertJsonPath('meta.totals.bills', 1);

        $this->api($user)->get("/api/v1/sales/{$sale['id']}/pdf")
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_duplicate_customer_returns_existing_record(): void
    {
        $user = $this->staff();
        $this->api($user)->postJson('/api/v1/customers', ['customer_name' => 'Raj', 'mobile' => '9000000001'])
            ->assertCreated();

        $this->api($user)->postJson('/api/v1/customers', ['customer_name' => 'Raj Again', 'mobile' => '9000000001'])
            ->assertStatus(409)
            ->assertJsonPath('existing_customer.in_this_branch', true);
    }

    // ------------------------------------------------------------ expenses

    public function test_expense_is_paid_from_account_and_can_be_cancelled(): void
    {
        $user = $this->staff();

        $id = $this->api($user)->postJson('/api/v1/expenses', [
            'account_id' => $this->cash->id,
            'expense_category' => 'Rent',
            'amount' => 4000,
            'payment_mode' => 'cash',
        ])->assertCreated()->assertJsonPath('data.status', 'Completed')->json('data.id');

        $this->assertEquals(6000, $this->cash->fresh()->balanceUntil());

        $this->api($user)->getJson('/api/v1/expenses')
            ->assertOk()
            ->assertJsonPath('meta.totals.completed_total', 4000)
            ->assertJsonPath('meta.totals.by_category.0.category', 'Rent');

        $this->api($user)->postJson('/api/v1/expenses', [
            'account_id' => $this->cash->id,
            'expense_category' => 'Salary and Wages',
            'amount' => 999999,
            'payment_mode' => 'cash',
        ])->assertStatus(422);

        $this->api($user)->postJson("/api/v1/expenses/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'Cancelled');
        $this->assertEquals(10000, $this->cash->fresh()->balanceUntil());
    }

    // ------------------------------------------------------------ branches

    public function test_company_admin_creates_branch_pending_approval(): void
    {
        $admin = $this->companyAdmin();
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/branches', ['store_name' => 'Peenya Hub', 'city' => 'Bengaluru'])
            ->assertCreated()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.code', 'RRM-B002');

        $staff = $this->staff();
        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/branches', ['store_name' => 'Another'])->assertForbidden();
    }

    public function test_branch_overview_has_figures(): void
    {
        $admin = $this->companyAdmin();
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/branches/{$this->store->id}")
            ->assertOk()
            ->assertJsonStructure(['data' => ['figures' => ['today', 'this_month', 'receivable', 'payable', 'stock']]]);
    }

    // ---------------------------------------------------- own profile

    public function test_user_can_edit_own_profile(): void
    {
        $user = $this->staff();
        $other = $this->staff();
        $other->update(['mobile' => '9000000001']);
        $token = $user->createToken('phone')->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/me', [
            'name' => 'New Name', 'email' => 'NEW@Example.com', 'mobile' => '98450 11111',
        ])->assertOk()
            ->assertJsonPath('data.user.name', 'New Name')
            ->assertJsonPath('data.user.email', 'new@example.com')
            ->assertJsonPath('data.user.mobile', '9845011111');

        // Mobile and email are login ids: no duplicates.
        $this->withToken($token)->putJson('/api/v1/me', [
            'name' => 'New Name', 'email' => $other->email, 'mobile' => '9000000001',
        ])->assertStatus(422)->assertJsonValidationErrors(['email', 'mobile']);
    }

    public function test_change_password_checks_current_and_signs_out_other_devices(): void
    {
        $user = $this->staff();
        $user->createToken('old-phone');
        $token = $user->createToken('phone')->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/me/password', [
            'current_password' => 'wrong', 'password' => 'NewPass@123', 'password_confirmation' => 'NewPass@123',
        ])->assertStatus(422)->assertJsonValidationErrors(['current_password']);

        $this->withToken($token)->putJson('/api/v1/me/password', [
            'current_password' => 'password', 'password' => 'NewPass@123', 'password_confirmation' => 'NewPass@123',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewPass@123', $user->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}
