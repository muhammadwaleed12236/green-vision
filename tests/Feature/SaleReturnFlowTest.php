<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountCategory;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\JournalVoucher;
use App\Models\LocalSale;
use App\Models\Product;
use App\Models\Role;
use App\Models\SaleReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SaleReturnFlowTest extends TestCase
{
    use RefreshDatabase;

    private function createAdminUser(): User
    {
        $role = Role::updateOrCreate(
            ['slug' => 'super-admin'],
            ['name' => 'Super Admin']
        );

        return User::factory()->create([
            'role_id' => $role->id,
            'usertype' => 'admin',
        ]);
    }

    private function createCashAccount(): Account
    {
        $category = AccountCategory::create([
            'name' => 'Cash In Hand',
            'status' => true,
        ]);

        return Account::create([
            'account_category_id' => $category->id,
            'name' => 'Cash Drawer',
            'opening_balance' => 1000,
            'balance_type' => 'debit',
            'status' => true,
        ]);
    }

    public function test_walkin_sale_return_with_cash_refund_creates_payment_jv_and_updates_stock(): void
    {
        $user = $this->createAdminUser();
        $cashAccount = $this->createCashAccount();

        $product = Product::create([
            'admin_or_user_id' => $user->id,
            'item_name' => 'Clear Float Glass 4mm',
            'initial_stock' => 10,
            'item_code' => 'CFG-4',
        ]);

        $sale = LocalSale::create([
            'admin_or_user_id' => $user->id,
            'party_type' => 'walkin',
            'customer_id' => null,
            'vendor_id' => null,
            'customer_shopname' => 'Ali Walk-in',
            'customer_phone' => '03001234567',
            'customer_address' => 'Lahore',
            'sale_type' => 'sale',
            'invoice_number' => 'JOb-no-101',
            'sale_date' => '2026-12-03',
            'item' => json_encode(['Clear Float Glass 4mm']),
            'rate' => json_encode([180]),
            'qty' => json_encode([2]),
            'unit' => json_encode(['pcs']),
            'amount' => json_encode([360]),
            'grand_total' => 360,
            'net_amount' => 360,
            'advance_amount' => 360,
            'remaining_amount' => 0,
            'job_status' => 'paid',
        ]);

        // 1. Invoice list & sale details recognize walk-in party properly
        $invRes = $this->actingAs($user)
            ->getJson(route('get-sale-invoices', ['sale_type' => 'customer']))
            ->assertOk();

        $invRes->assertJsonFragment([
            'invoice_number' => 'JOb-no-101',
            'party_id' => null,
            'party_type' => 'walkin',
            'party_name' => 'Ali Walk-in',
        ]);

        $detailRes = $this->actingAs($user)
            ->getJson(route('fetch-sale-details', [
                'sale_type' => 'customer',
                'invoice_number' => 'JOb-no-101',
            ]))
            ->assertOk();

        $detailRes->assertJson([
            'success' => true,
            'party_id' => null,
            'party_type' => 'walkin',
            'party_name' => 'Ali Walk-in',
        ]);

        // 2. Submit walk-in return of 1 pc (180) with cash refund via Cash Drawer
        $storeRes = $this->actingAs($user)->postJson(route('sale-return.store'), [
            'sale_type' => 'customer',
            'invoice_number' => 'JOb-no-101',
            'party_id' => null,
            'refund_amount' => 180,
            'refund_account_id' => $cashAccount->id,
            'return_date' => '2026-12-03',
            'return_items' => [
                [
                    'item_id' => $product->id,
                    'item_name' => 'Clear Float Glass 4mm',
                    'pcs_per_carton' => null,
                    'carton_qty' => 0,
                    'pcs_qty' => 1,
                    'rate' => 180,
                    'discount' => 0,
                    'total' => 180,
                ],
            ],
        ]);

        $storeRes->assertOk()->assertJson(['success' => true]);

        $saleReturn = SaleReturn::first();
        $this->assertNotNull($saleReturn);
        $this->assertSame('walkin', $saleReturn->party_type);
        $this->assertNull($saleReturn->party_id);
        $this->assertEquals(180, $saleReturn->total_return_amount);
        $this->assertEquals(180, $saleReturn->return_amount);

        $this->assertEquals(1, $sale->fresh()->return_status);
        $this->assertEquals(11, $product->fresh()->initial_stock);
        $this->assertSame(0, CustomerLedger::count());

        $jv = JournalVoucher::where('reference_type', 'sale_return')
            ->where('reference_id', $saleReturn->id)
            ->first();

        $this->assertNotNull($jv);
        $this->assertSame('payment', $jv->voucher_type);
        $this->assertSame('other', $jv->party_type);
        $this->assertNull($jv->party_id);
        $this->assertSame('Ali Walk-in', $jv->party_name);
        $this->assertSame('Sale Return', $jv->account_head);
        $this->assertEquals($cashAccount->id, $jv->account_id);
        $this->assertEquals(180, $jv->debit_amount);
        $this->assertEquals(0, $jv->credit_amount);
        $this->assertSame('cash', $jv->payment_method);

        // Cash account balance should drop from 1000 to 820
        $this->assertEquals(820, $cashAccount->fresh()->calculated_balance);

        // All sale returns page renders walk-in party and voucher badge cleanly
        $this->actingAs($user)
            ->get(route('all-sale-return'))
            ->assertOk()
            ->assertSee('Ali Walk-in')
            ->assertSee($jv->voucher_no);
    }

    public function test_walkin_sale_return_with_zero_refund_does_not_require_account_or_create_jv(): void
    {
        $user = $this->createAdminUser();

        $product = Product::create([
            'admin_or_user_id' => $user->id,
            'item_name' => 'Clear Float Glass 6mm',
            'initial_stock' => 5,
            'item_code' => 'CFG-6',
        ]);

        LocalSale::create([
            'admin_or_user_id' => $user->id,
            'party_type' => 'walkin',
            'customer_id' => null,
            'vendor_id' => null,
            'customer_shopname' => 'Unpaid Walk-in',
            'sale_type' => 'estimate',
            'invoice_number' => 'JOb-no-102',
            'sale_date' => '2026-12-03',
            'item' => json_encode(['Clear Float Glass 6mm']),
            'rate' => json_encode([240]),
            'qty' => json_encode([1]),
            'unit' => json_encode(['pcs']),
            'amount' => json_encode([240]),
            'grand_total' => 240,
            'net_amount' => 240,
            'advance_amount' => 0,
            'remaining_amount' => 240,
            'job_status' => 'pending',
        ]);

        $res = $this->actingAs($user)->postJson(route('sale-return.store'), [
            'sale_type' => 'customer',
            'invoice_number' => 'JOb-no-102',
            'party_id' => null,
            'refund_amount' => 0,
            'refund_account_id' => null,
            'return_items' => [
                [
                    'item_id' => $product->id,
                    'item_name' => 'Clear Float Glass 6mm',
                    'pcs_per_carton' => null,
                    'carton_qty' => 0,
                    'pcs_qty' => 1,
                    'rate' => 240,
                    'discount' => 0,
                    'total' => 240,
                ],
            ],
        ]);

        $res->assertOk()->assertJson(['success' => true]);
        $this->assertSame(0, JournalVoucher::count());
        $this->assertEquals(6, $product->fresh()->initial_stock);
    }

    public function test_walkin_sale_return_with_refund_requires_refund_account(): void
    {
        $user = $this->createAdminUser();

        LocalSale::create([
            'admin_or_user_id' => $user->id,
            'party_type' => 'walkin',
            'customer_shopname' => 'Cash Walk-in',
            'sale_type' => 'sale',
            'invoice_number' => 'JOb-no-103',
            'sale_date' => '2026-12-03',
            'item' => json_encode(['Glass']),
            'rate' => json_encode([100]),
            'qty' => json_encode([1]),
            'unit' => json_encode(['pcs']),
            'amount' => json_encode([100]),
            'grand_total' => 100,
            'net_amount' => 100,
            'advance_amount' => 100,
            'remaining_amount' => 0,
            'job_status' => 'paid',
        ]);

        $res = $this->actingAs($user)->postJson(route('sale-return.store'), [
            'sale_type' => 'customer',
            'invoice_number' => 'JOb-no-103',
            'party_id' => null,
            'refund_amount' => 100,
            'refund_account_id' => null,
            'return_items' => [
                [
                    'item_id' => null,
                    'item_name' => 'Glass',
                    'pcs_per_carton' => null,
                    'carton_qty' => 0,
                    'pcs_qty' => 1,
                    'rate' => 100,
                    'discount' => 0,
                    'total' => 100,
                ],
            ],
        ]);

        $res->assertStatus(422);
        $this->assertSame(0, SaleReturn::count());
        $this->assertSame(0, JournalVoucher::count());
    }

    public function test_registered_customer_sale_return_preserves_existing_ledger_behavior(): void
    {
        $user = $this->createAdminUser();

        $customer = Customer::create([
            'customer_name' => 'Registered Buyer',
            'shop_name' => 'Buyer Shop',
            'phone_number' => '03009999999',
            'address' => 'Karachi',
            'admin_or_user_id' => $user->id,
        ]);

        $ledger = CustomerLedger::create([
            'admin_or_user_id' => $user->id,
            'customer_id' => $customer->id,
            'opening_balance' => 0,
            'previous_balance' => 0,
            'closing_balance' => 500,
        ]);

        $product = Product::create([
            'admin_or_user_id' => $user->id,
            'item_name' => 'Tempered Glass',
            'initial_stock' => 20,
            'item_code' => 'TG-1',
        ]);

        $sale = LocalSale::create([
            'admin_or_user_id' => $user->id,
            'party_type' => 'customer',
            'customer_id' => $customer->id,
            'sale_type' => 'sale',
            'invoice_number' => 'JOb-no-104',
            'sale_date' => '2026-12-03',
            'item' => json_encode(['Tempered Glass']),
            'rate' => json_encode([250]),
            'qty' => json_encode([2]),
            'unit' => json_encode(['pcs']),
            'amount' => json_encode([500]),
            'grand_total' => 500,
            'net_amount' => 500,
            'advance_amount' => 0,
            'remaining_amount' => 500,
            'job_status' => 'unpaid',
        ]);

        $res = $this->actingAs($user)->postJson(route('sale-return.store'), [
            'sale_type' => 'customer',
            'invoice_number' => 'JOb-no-104',
            'party_id' => $customer->id,
            'return_items' => [
                [
                    'item_id' => $product->id,
                    'item_name' => 'Tempered Glass',
                    'pcs_per_carton' => null,
                    'carton_qty' => 0,
                    'pcs_qty' => 1,
                    'rate' => 250,
                    'discount' => 0,
                    'total' => 250,
                ],
            ],
        ]);

        $res->assertOk()->assertJson(['success' => true]);
        $this->assertEquals(250, $ledger->fresh()->closing_balance);
        $this->assertEquals(21, $product->fresh()->initial_stock);
        $this->assertEquals(1, $sale->fresh()->return_status);
        $this->assertSame(0, JournalVoucher::count());

        $this->actingAs($user)
            ->get(route('add-sale-return'))
            ->assertOk()
            ->assertSee('Party / Customer');
    }

    public function test_registered_customer_sale_return_with_cash_refund_balances_ledger_report_and_account(): void
    {
        $user = $this->createAdminUser();
        $cashAccount = $this->createCashAccount();

        $customer = Customer::create([
            'customer_name' => 'Paid Buyer',
            'shop_name' => 'Paid Shop',
            'phone_number' => '03008888888',
            'address' => 'Lahore',
            'admin_or_user_id' => $user->id,
        ]);

        $product = Product::create([
            'admin_or_user_id' => $user->id,
            'item_name' => 'Mirror Glass 4mm',
            'initial_stock' => 15,
            'item_code' => 'MG-4',
        ]);

        // Paid in full (500 net, 500 advance, 0 remaining) -> no CustomerLedger row yet
        $sale = LocalSale::create([
            'admin_or_user_id' => $user->id,
            'party_type' => 'customer',
            'customer_id' => $customer->id,
            'sale_type' => 'sale',
            'invoice_number' => 'JOb-no-105',
            'sale_date' => '2026-12-03',
            'item' => json_encode(['Mirror Glass 4mm']),
            'rate' => json_encode([250]),
            'qty' => json_encode([2]),
            'unit' => json_encode(['pcs']),
            'amount' => json_encode([500]),
            'grand_total' => 500,
            'net_amount' => 500,
            'advance_amount' => 500,
            'remaining_amount' => 0,
            'job_status' => 'paid',
        ]);

        $res = $this->actingAs($user)->postJson(route('sale-return.store'), [
            'sale_type' => 'customer',
            'invoice_number' => 'JOb-no-105',
            'party_id' => $customer->id,
            'refund_amount' => 250,
            'refund_account_id' => $cashAccount->id,
            'return_items' => [
                [
                    'item_id' => $product->id,
                    'item_name' => 'Mirror Glass 4mm',
                    'pcs_per_carton' => null,
                    'carton_qty' => 0,
                    'pcs_qty' => 1,
                    'rate' => 250,
                    'discount' => 0,
                    'total' => 250,
                ],
            ],
        ]);

        $res->assertOk()->assertJson(['success' => true]);

        // CustomerLedger stays balanced at 0 (0 - 250 return + 250 cash refund)
        $ledger = CustomerLedger::where('customer_id', $customer->id)->first();
        $this->assertNotNull($ledger);
        $this->assertEquals(0, $ledger->closing_balance);

        // Cash account drops from 1000 to 750
        $this->assertEquals(750, $cashAccount->fresh()->calculated_balance);
        $this->assertEquals(16, $product->fresh()->initial_stock);

        $jv = JournalVoucher::where('reference_type', 'sale_return')->first();
        $this->assertNotNull($jv);
        $this->assertSame('customer', $jv->party_type);
        $this->assertEquals($customer->id, $jv->party_id);
        $this->assertEquals(250, $jv->debit_amount);

        // Customer Ledger Report closing balance must also equal 0
        $reportRes = $this->actingAs($user)->getJson(route('fetch-Customer-ledger', [
            'Customer_id' => $customer->id,
            'start_date' => now()->format('Y-m-d'),
            'end_date' => now()->format('Y-m-d'),
        ]))->assertOk();

        $this->assertEquals(0, $reportRes->json('closing_balance'));
        $this->assertCount(1, $reportRes->json('payments'));
    }
}
