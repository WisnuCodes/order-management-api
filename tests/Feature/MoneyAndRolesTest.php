<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MoneyAndRolesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, int $balance = 0): User
    {
        return User::create([
            'name' => $role,
            'email' => uniqid().'@example.com',
            'password' => 'secret123',
            'role' => $role,
            'balance' => $balance,
        ]);
    }

    private function form(array $extra = []): array
    {
        return ['name' => 'Budi', 'email' => 'budi@example.com', 'password' => 'secret123', ...$extra];
    }

    public function test_nobody_signs_up_as_admin(): void
    {
        $this->postJson('/api/register', $this->form(['role' => 'admin']))->assertStatus(422);
        $this->assertDatabaseCount('User', 0);
    }

    public function test_sign_up_decides_the_balance_itself(): void
    {
        $this->postJson('/api/register', $this->form(['role' => 'seller', 'balance' => 9000000]))->assertCreated();

        $user = User::firstOrFail();
        $this->assertSame('seller', $user->role);
        $this->assertEquals(0, $user->balance);
    }

    public function test_only_admins_see_all_users(): void
    {
        $buyer = $this->user('buyer');

        Sanctum::actingAs($buyer);
        $this->getJson('/api/users')->assertForbidden();
        $this->getJson('/api/users/'.$buyer->user_id)->assertForbidden();

        Sanctum::actingAs($this->user('admin'));
        $this->getJson('/api/users')->assertOk();
    }

    public function test_checkout_moves_the_money_once(): void
    {
        $buyer = $this->user('buyer', 500000);
        $seller = $this->user('seller');
        $category = ProductCategory::create(['name' => 'UI kits']);

        // Two products of one seller: both have to be paid.
        foreach ([100000, 200000] as $price) {
            $product = Product::create([
                'seller_id' => $seller->user_id,
                'category_id' => $category->category_id,
                'title' => "Kit $price",
                'price' => $price,
                'file_path' => 'kit.zip',
            ]);
            Cart::create(['buyer_id' => $buyer->user_id, 'product_id' => $product->product_id, 'quantity' => 1]);
        }

        Sanctum::actingAs($buyer);
        $this->postJson('/api/cart/checkout')->assertOk();
        $this->postJson('/api/cart/checkout')->assertStatus(400);

        $this->assertEquals(200000, $buyer->fresh()->balance);
        $this->assertEquals(300000, $seller->fresh()->balance);
        $this->assertSame(2, Order::count());
    }

    public function test_checkout_refuses_a_low_balance_and_keeps_the_cart(): void
    {
        $buyer = $this->user('buyer', 1000);
        $product = Product::create([
            'seller_id' => $this->user('seller')->user_id,
            'category_id' => ProductCategory::create(['name' => 'UI kits'])->category_id,
            'title' => 'Kit',
            'price' => 300000,
            'file_path' => 'kit.zip',
        ]);
        Cart::create(['buyer_id' => $buyer->user_id, 'product_id' => $product->product_id, 'quantity' => 1]);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/cart/checkout')->assertStatus(400);

        $this->assertEquals(1000, $buyer->fresh()->balance);
        $this->assertSame(1, Cart::count());
    }
}
