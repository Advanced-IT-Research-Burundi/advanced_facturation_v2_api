<?php

namespace Tests\Feature;

use App\Models\BankTransfer;
use App\Models\BankWithdrawal;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $cashier;

    protected User $admin;

    protected User $finance;

    protected CashRegister $register;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $this->cashier = User::factory()->create(['company_id' => $this->company->id]);
        $this->admin = User::factory()->create(['company_id' => $this->company->id]);
        $this->admin->roles()->attach(Role::factory()->create(['name' => 'admin', 'permissions' => []]));
        $this->finance = User::factory()->create(['company_id' => $this->company->id]);
        $this->finance->roles()->attach(Role::factory()->create(['name' => 'comptable', 'permissions' => ['finance']]));

        $this->register = CashRegister::create([
            'company_id' => $this->company->id,
            'opened_by' => $this->admin->id,
            'opening_balance' => 0,
            'opened_at' => now(),
            'status' => 'open',
        ]);

        BankTransfer::create([
            'company_id' => $this->company->id,
            'source' => 'main_register',
            'created_by' => $this->admin->id,
            'amount' => 1000,
            'transfer_date' => now(),
            'status' => 'accepted',
        ]);
    }

    public function test_bank_withdrawal_reduces_balance_only_after_admin_validation(): void
    {
        $this->actingAs($this->finance);
        $withdrawalId = $this->postJson('/api/bank-withdrawals', [
            'destination' => 'bank',
            'amount' => 400,
            'bank_name' => 'BANCOBU',
            'reference' => 'BRD-9',
        ])->assertStatus(201)->json('data.id');

        $this->getJson('/api/bank-withdrawals')->assertOk()->assertJsonPath('data.available', 600);
        $this->getJson('/api/bank-transfers')->assertOk()->assertJsonPath('data.summary.balance', 1000);

        $this->postJson("/api/bank-withdrawals/{$withdrawalId}/accept")->assertStatus(403);

        $this->actingAs($this->admin);
        $this->postJson("/api/bank-withdrawals/{$withdrawalId}/accept")->assertOk();

        $this->assertSame(0, CashMovement::count());
        $this->getJson('/api/bank-transfers')
            ->assertOk()
            ->assertJsonPath('data.summary.balance', 600)
            ->assertJsonPath('data.summary.withdrawn', 400);
    }

    public function test_user_cash_withdrawal_is_added_to_recipient_cash_after_recipient_validation(): void
    {
        $this->actingAs($this->admin);
        $withdrawalId = $this->postJson('/api/bank-withdrawals', [
            'destination' => 'user_cash',
            'to_user_id' => $this->cashier->id,
            'amount' => 300,
        ])->assertStatus(201)->json('data.id');

        $this->postJson("/api/bank-withdrawals/{$withdrawalId}/accept")->assertStatus(403);

        $this->actingAs($this->cashier);
        $this->getJson('/api/bank-withdrawals')
            ->assertOk()
            ->assertJsonPath('data.incoming_pending.count', 1)
            ->assertJsonPath('data.withdrawals.total', 1)
            ->assertJsonPath('data.available', null);

        $this->postJson("/api/bank-withdrawals/{$withdrawalId}/accept")->assertOk();

        $movement = CashMovement::where('reference', 'BNK-OUT-'.$withdrawalId)->firstOrFail();
        $this->assertEquals(300, $movement->amount);
        $this->assertSame($this->cashier->id, $movement->created_by);
        $this->assertSame(300.0, CashMovement::userDailyBalance($this->company->id, $this->cashier->id));
        $this->assertSame(700.0, BankWithdrawal::bankBalance($this->company->id));
    }

    public function test_withdrawal_requires_full_cash_access(): void
    {
        $this->actingAs($this->cashier);
        $this->postJson('/api/bank-withdrawals', ['destination' => 'bank', 'amount' => 100])->assertStatus(403);
        $this->postJson('/api/bank-withdrawals', [
            'destination' => 'user_cash',
            'to_user_id' => $this->cashier->id,
            'amount' => 100,
        ])->assertStatus(403);
    }

    public function test_withdrawals_cannot_exceed_available_bank_balance(): void
    {
        $this->actingAs($this->admin);
        $this->postJson('/api/bank-withdrawals', ['destination' => 'bank', 'amount' => 1200])->assertStatus(422);
        $this->postJson('/api/bank-withdrawals', ['destination' => 'bank', 'amount' => 700])->assertStatus(201);
        $this->postJson('/api/bank-withdrawals', [
            'destination' => 'user_cash',
            'to_user_id' => $this->cashier->id,
            'amount' => 400,
        ])->assertStatus(422);
    }

    public function test_finance_user_cannot_send_bank_money_to_own_cash(): void
    {
        $this->actingAs($this->finance);
        $this->postJson('/api/bank-withdrawals', [
            'destination' => 'user_cash',
            'to_user_id' => $this->finance->id,
            'amount' => 100,
        ])->assertStatus(403);
    }

    public function test_recipient_must_belong_to_same_company(): void
    {
        $otherUser = User::factory()->create(['company_id' => Company::factory()->create()->id]);

        $this->actingAs($this->admin);
        $this->postJson('/api/bank-withdrawals', [
            'destination' => 'user_cash',
            'to_user_id' => $otherUser->id,
            'amount' => 100,
        ])->assertStatus(404);
    }

    public function test_rejected_and_cancelled_withdrawals_do_not_move_money(): void
    {
        $this->actingAs($this->admin);
        $first = $this->postJson('/api/bank-withdrawals', [
            'destination' => 'user_cash',
            'to_user_id' => $this->cashier->id,
            'amount' => 300,
        ])->json('data.id');
        $second = $this->postJson('/api/bank-withdrawals', ['destination' => 'bank', 'amount' => 200])->json('data.id');

        $this->postJson("/api/bank-withdrawals/{$second}/cancel")->assertOk();

        $this->actingAs($this->cashier);
        $this->postJson("/api/bank-withdrawals/{$first}/reject")->assertOk();
        $this->postJson("/api/bank-withdrawals/{$first}/accept")->assertStatus(422);

        $this->assertSame(0, CashMovement::count());
        $this->assertSame(1000.0, BankWithdrawal::bankBalance($this->company->id));
        $this->assertSame(['rejected', 'cancelled'], BankWithdrawal::orderBy('id')->pluck('status')->all());
    }

    public function test_user_cash_withdrawal_needs_an_open_register_to_be_accepted(): void
    {
        $this->actingAs($this->admin);
        $withdrawalId = $this->postJson('/api/bank-withdrawals', [
            'destination' => 'user_cash',
            'to_user_id' => $this->cashier->id,
            'amount' => 100,
        ])->json('data.id');

        $this->register->update(['status' => 'closed']);

        $this->actingAs($this->cashier);
        $this->postJson("/api/bank-withdrawals/{$withdrawalId}/accept")->assertStatus(422);
        $this->assertSame('pending', BankWithdrawal::find($withdrawalId)->status);
    }
}
