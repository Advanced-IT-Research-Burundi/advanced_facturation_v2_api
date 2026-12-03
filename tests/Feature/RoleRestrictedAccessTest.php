<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleRestrictedAccessTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
    }

    private function userWithRole(?string $name, array $attributes = []): User
    {
        $user = User::factory()->create(['company_id' => $this->company->id]);

        if ($name) {
            $user->roles()->attach(Role::factory()->create(array_merge(['name' => $name, 'permissions' => []], $attributes)));
        }

        return $user;
    }

    public function test_profit_report_is_reserved_to_admin_and_super_admin(): void
    {
        $this->actingAs($this->userWithRole('caissier', ['permissions' => ['journal', 'reports', 'finance']]));
        $this->getJson('/api/reports/profit')->assertForbidden();

        $this->actingAs($this->userWithRole('admin'));
        $this->getJson('/api/reports/profit')->assertOk();

        $this->actingAs($this->userWithRole('super_admin'));
        $this->getJson('/api/reports/profit')->assertOk();
    }

    public function test_admin_role_is_also_recognised_by_its_label(): void
    {
        $this->actingAs($this->userWithRole('gerant', ['label' => 'Administrateur']));
        $this->getJson('/api/reports/profit')->assertOk();
    }

    public function test_user_management_is_reserved_to_super_admin(): void
    {
        $role = Role::factory()->create(['name' => 'vendeur', 'permissions' => ['sales']]);
        $payload = [
            'name' => 'Nouveau',
            'email' => 'nouveau@example.com',
            'password' => 'Password1',
            'password_confirmation' => 'Password1',
            'roles' => [$role->id],
        ];

        $this->actingAs($this->userWithRole('admin'));
        $this->postJson('/api/users', $payload)->assertForbidden();
        $this->postJson('/api/register', $payload)->assertForbidden();
        $this->getJson('/api/get-roles/all')->assertForbidden();
        $this->getJson('/api/role-users')->assertForbidden();

        $this->actingAs($this->userWithRole('super_admin'));
        $this->postJson('/api/users', $payload)->assertCreated();
    }

    public function test_non_super_admin_cannot_change_roles_of_a_user(): void
    {
        $cashier = $this->userWithRole('caissier');
        $adminRole = Role::factory()->create(['name' => 'admin_bis', 'permissions' => []]);

        $this->actingAs($cashier);
        $this->putJson("/api/users/{$cashier->id}", ['roles' => [$adminRole->id]])->assertForbidden();
        $this->deleteJson("/api/users/{$cashier->id}")->assertForbidden();
    }

    public function test_company_users_can_still_be_listed_for_cash_and_reports_screens(): void
    {
        $this->actingAs($this->userWithRole('admin'));
        $this->getJson('/api/users')->assertOk();
    }
}
