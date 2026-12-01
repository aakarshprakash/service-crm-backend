<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** A save resent with the same Idempotency-Key (slow network, Save pressed again) is stored once. */
class IdempotentSaveTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        ['admin' => $this->admin] = $this->makeTenant();
        $this->actingAsUser($this->admin);
    }

    private function save(?string $key, string $name = 'Asha')
    {
        // withHeaders() sticks for later requests in the same test, so start clean each time.
        return $this->flushHeaders()->withHeaders($key ? ['Idempotency-Key' => $key] : [])
            ->postJson('/api/v1/customers', ['name' => $name, 'phone' => '9811100001']);
    }

    public function test_resent_save_returns_the_first_record_instead_of_a_copy(): void
    {
        $first = $this->save('k-1')->assertCreated()->json('data.id');
        $again = $this->save('k-1')->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->json('data.id');

        $this->assertSame($first, $again);
        $this->assertSame(1, Customer::count());
    }

    public function test_new_key_or_no_key_saves_again(): void
    {
        $this->save('k-1')->assertCreated();
        $this->save('k-2')->assertCreated();
        $this->save(null)->assertCreated();

        $this->assertSame(3, Customer::count());
    }

    public function test_save_still_running_is_not_started_twice(): void
    {
        $id = 'idem:'.$this->admin->id.':'.hash('sha256', "api/v1/customers\nk-1");
        $lock = Cache::lock($id.':lock', 60);
        $lock->get();

        $this->save('k-1')->assertStatus(409)->assertJsonPath('code', 'save_in_progress');
        $this->assertSame(0, Customer::count());
        $lock->release();
    }

    public function test_failed_validation_is_not_replayed(): void
    {
        $this->save('k-1', '')->assertUnprocessable();
        $this->save('k-1')->assertCreated();

        $this->assertSame(1, Customer::count());
    }
}
