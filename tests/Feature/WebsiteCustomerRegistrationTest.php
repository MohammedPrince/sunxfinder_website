<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Website "Create customer account": the account is ready to use at once, no admin approval. */
class WebsiteCustomerRegistrationTest extends TestCase
{
    use RefreshDatabase;

    /** See CompanyOfferInvoiceTest: run with vendor/bin/phpunit -c phpunit.mysql.xml */
    protected function beforeRefreshingDatabase(): void
    {
        if (!str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
            $this->markTestSkipped('Needs the MySQL test database: vendor/bin/phpunit -c phpunit.mysql.xml');
        }

        // RefreshDatabase rolls each test back in a transaction, which MyISAM ignores.
        config(['database.connections.mysql.engine' => 'InnoDB']);
        DB::purge('mysql');
    }

    public function test_new_website_customer_is_active_and_can_log_in_to_the_app(): void
    {
        Queue::fake();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)
            ->post(route('customer.register.store'), [
                'username' => 'ahmed_sd',
                'first_name' => 'Ahmed',
                'second_name' => 'Ali',
                'third_name' => 'Hassan',
                'phone' => '0912345678',
                'email' => 'ahmed@example.test',
                'gender' => 'male',
                'city' => 'Khartoum',
                'address_details' => 'Block 4',
                'password' => 'Secret#1',
                'password_confirmation' => 'Secret#1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('customer.register'))
            // The website opens in Arabic.
            ->assertSessionHas('success', 'تم تسجيل حسابك بنجاح، وهو جاهز للاستخدام الآن.');

        $customer = Customer::query()->where('username', 'ahmed_sd')->firstOrFail();
        $this->assertSame('active', $customer->status);
        $this->assertTrue($customer->is_active);

        $this->postJson('/api/v1/customer/login', [
            'username' => 'ahmed_sd',
            'password' => 'Secret#1',
        ])->assertOk();
    }
}
