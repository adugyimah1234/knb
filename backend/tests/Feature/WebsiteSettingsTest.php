<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebsiteSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    public function test_storefront_is_enabled_by_default_and_admin_can_pause_it(): void
    {
        $this->getJson('/api/website-settings/public')
            ->assertOk()
            ->assertJsonPath('data.storefront_enabled', true);

        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum')
            ->putJson('/api/admin/website-settings', ['storefront_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.storefront_enabled', false);

        $this->getJson('/api/website-settings/public')
            ->assertOk()
            ->assertJsonPath('data.storefront_enabled', false);
        $this->getJson('/api/marketplace/products')
            ->assertStatus(503)
            ->assertJsonPath('message', 'The online storefront is currently disabled by the store administrator.');
        $this->getJson('/api/store/v1/cart')
            ->assertStatus(503);
        $this->getJson('/api/integration/v1/openapi.json')
            ->assertOk();
    }

    public function test_staff_without_settings_permission_cannot_change_storefront_availability(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'cashier']), 'sanctum')
            ->putJson('/api/admin/website-settings', ['storefront_enabled' => false])
            ->assertForbidden();
    }

    public function test_invalid_storefront_setting_is_rejected(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum')
            ->putJson('/api/admin/website-settings', ['storefront_enabled' => 'sometimes'])
            ->assertUnprocessable();
    }
}
