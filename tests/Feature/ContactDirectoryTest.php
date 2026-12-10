<?php

namespace Tests\Feature;

use App\BranchAccess;
use App\Models\Contact;
use App\Models\Product;
use App\Models\User;
use App\Permission;
use App\Services\CashBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_due_collection_reduces_the_balance_without_creating_an_invoice(): void
    {
        $owner = User::factory()->admin()->create();
        $branch = app(BranchAccess::class)->activeBranch($owner, $owner->organization_id);
        $customer = Contact::create([
            'organization_id' => $owner->organization_id, 'name' => 'Opening due customer',
            'type' => 'customer', 'opening_due' => 100,
        ]);
        $url = "/api/customers/{$customer->id}/opening-due-payments";
        $payment = ['branch_id' => $branch->id, 'amount' => 40, 'payment_date' => '2026-12-01', 'payment_method' => 'cash'];

        $this->actingAs($owner)->postJson($url, $payment)->assertCreated();
        $this->getJson('/api/customers')->assertJsonPath('0.opening_due_remaining', '60.00')
            ->assertJsonPath('0.balance_total', '60.00');
        $this->postJson($url, [...$payment, 'amount' => 61])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson($url, [...$payment, 'amount' => 60])->assertCreated();
        $this->getJson('/api/customers')->assertJsonPath('0.balance_total', '0.00');
        $this->assertSame('100.00', $customer->fresh()->opening_due);
        $this->assertDatabaseCount('documents', 0);
        $this->assertSame('100.00', app(CashBalanceService::class)->overview($owner->organization_id, $branch->id, $owner)['cash_received']);
    }

    public function test_customer_and_supplier_directories_show_profile_and_financial_totals(): void
    {
        $user = User::factory()->admin()->create();
        $user->organization->update(['customer_points_enabled' => true, 'system_settings' => ['sales' => ['customer_point_rate' => 50, 'customer_points_per_threshold' => 3]]]);
        $supplier = Contact::create([
            'organization_id' => $user->organization_id, 'name' => 'North Supplier', 'company' => 'North Trading',
            'type' => 'supplier', 'phone' => '01710000000', 'address' => 'Uttara, Dhaka', 'opening_payable' => 40, 'active' => true,
        ]);
        $customer = Contact::create([
            'organization_id' => $user->organization_id, 'name' => 'Retail Customer', 'company' => 'Retail Co.',
            'type' => 'customer', 'phone' => '01720000000', 'address' => 'Dhanmondi, Dhaka', 'area' => 'Dhanmondi',
            'category' => 'Retail', 'credit_limit' => 5000, 'opening_due' => 250, 'active' => true,
        ]);
        $product = Product::create([
            'organization_id' => $user->organization_id, 'name' => 'Directory item', 'unit' => 'pc',
            'quantity_on_hand' => 0, 'reorder_level' => 0, 'active' => true,
        ]);

        $this->actingAs($user)->postJson('/api/documents', [
            'type' => 'purchase', 'contact_id' => $supplier->id, 'document_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_price' => 20]],
        ])->assertCreated();
        $this->actingAs($user)->postJson('/api/documents', [
            'type' => 'sale', 'sale_channel' => 'pos', 'contact_id' => $customer->id, 'document_date' => now('Asia/Dhaka')->subDays(28)->toDateString(),
            'payment_method' => 'cash', 'amount_paid' => 60,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 50]],
        ])->assertCreated();

        $this->actingAs($user)->getJson('/api/customers')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Retail Customer')
            ->assertJsonPath('0.area', 'Dhanmondi')
            ->assertJsonPath('0.category', 'Retail')
            ->assertJsonPath('0.credit_limit', '5000.00')
            ->assertJsonPath('0.customer_points', 6)
            ->assertJsonPath('0.last_purchase_days', 28)
            ->assertJsonPath('0.sales_total', '100.00')
            ->assertJsonPath('0.paid_total', '60.00')
            ->assertJsonPath('0.balance_total', '290.00');

        $this->actingAs($user)->getJson('/api/suppliers')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.company', 'North Trading')
            ->assertJsonPath('0.purchases_total', '100.00')
            ->assertJsonPath('0.paid_total', '0.00')
            ->assertJsonPath('0.balance_total', '140.00');
    }

    public function test_contact_directory_is_scoped_to_the_company_and_requires_contacts_permission(): void
    {
        $user = User::factory()->admin()->create();
        $foreignUser = User::factory()->admin()->create();
        Contact::create(['organization_id' => $foreignUser->organization_id, 'name' => 'Foreign customer', 'type' => 'customer']);

        $this->actingAs($user)->getJson('/api/customers')->assertOk()->assertJsonCount(0);

        $staff = User::factory()->staff()->for($user->organization)->create(['permissions' => []]);
        $this->actingAs($staff)->getJson('/api/customers')->assertForbidden();

        $staff->update(['permissions' => [Permission::Contacts->value]]);
        $this->actingAs($staff->fresh())->getJson('/api/customers')->assertOk();
        $this->actingAs($staff->fresh())->getJson('/api/suppliers')->assertOk();
    }

    public function test_contact_profile_fields_can_be_saved(): void
    {
        $user = User::factory()->admin()->create();

        $this->actingAs($user)->postJson('/api/contacts', [
            'name' => 'New customer', 'type' => 'customer', 'company' => 'Customer Company', 'phone' => '01900000000',
            'area' => 'Mirpur', 'category' => 'Wholesale', 'credit_limit' => 12000, 'opening_due' => 750.50, 'active' => false,
        ])->assertCreated()
            ->assertJsonPath('company', 'Customer Company')
            ->assertJsonPath('credit_limit', '12000.00')
            ->assertJsonPath('opening_due', '750.50')
            ->assertJsonPath('active', false);

        $this->actingAs($user)->postJson('/api/contacts', [
            'name' => 'New supplier', 'type' => 'supplier', 'opening_payable' => 175.25,
        ])->assertCreated()
            ->assertJsonPath('opening_payable', '175.25');

        $this->actingAs($user)->getJson('/api/suppliers')
            ->assertOk()
            ->assertJsonPath('0.balance_total', '175.25');
    }

    public function test_missed_customer_opening_due_can_be_entered_once_without_creating_a_sale(): void
    {
        $user = User::factory()->admin()->create();
        $customer = Contact::create(['organization_id' => $user->organization_id, 'name' => 'Existing customer', 'type' => 'customer']);
        $payload = ['name' => $customer->name, 'type' => 'customer', 'opening_due' => 750.50];

        $this->actingAs($user)->putJson("/api/contacts/{$customer->id}", $payload)
            ->assertOk()->assertJsonPath('opening_due', '750.50');
        $this->assertSame('750.50', $customer->fresh()->opening_due);
        $this->assertDatabaseCount('documents', 0);
        $this->getJson('/api/customers')->assertOk()->assertJsonPath('0.balance_total', '750.50');

        $this->putJson("/api/contacts/{$customer->id}", $payload)->assertOk();
        $this->putJson("/api/contacts/{$customer->id}", [...$payload, 'opening_due' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('opening_due');
        $this->assertSame('750.50', $customer->fresh()->opening_due);
    }

    public function test_missed_due_cannot_be_entered_for_another_company_or_without_contacts_permission(): void
    {
        $user = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $customer = Contact::create(['organization_id' => $other->organization_id, 'name' => 'Other customer', 'type' => 'customer']);
        $payload = ['name' => $customer->name, 'type' => 'customer', 'opening_due' => 100];

        $this->actingAs($user)->putJson("/api/contacts/{$customer->id}", $payload)->assertNotFound();
        $staff = User::factory()->staff()->for($other->organization)->create(['permissions' => []]);
        $this->actingAs($staff)->putJson("/api/contacts/{$customer->id}", $payload)->assertForbidden();
        $this->assertSame('0.00', $customer->fresh()->opening_due);
    }
}
