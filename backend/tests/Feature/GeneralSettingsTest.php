<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GeneralSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    public function test_public_settings_include_branding_but_never_private_settings(): void
    {
        DB::table('settings')->insert([
            [
                'group' => 'general',
                'key' => 'internal_secret',
                'value' => 'must-not-leak',
                'type' => 'string',
                'is_public' => false,
                'is_encrypted' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'group' => 'general',
                'key' => 'business_name',
                'value' => 'Private business name',
                'type' => 'string',
                'is_public' => false,
                'is_encrypted' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->getJson('/api/general-settings/public')
            ->assertOk()
            ->assertJsonPath('data.business_name', 'KNB Marketplace')
            ->assertJsonPath('data.receipt_show_logo', true)
            ->assertJsonMissingPath('data.internal_secret');
    }

    public function test_admin_can_update_receipt_settings_and_upload_brand_assets(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $this->putJson('/api/admin/general-settings', [
            'app_name' => 'Harbour Market',
            'business_name' => 'Harbour Market',
            'legal_name' => 'Harbour Retail Ltd',
            'business_email' => 'hello@harbour.example',
            'business_phone' => '+233 20 000 0000',
            'business_website' => 'https://harbour.example',
            'business_address' => '10 Market Road',
            'business_city' => 'Accra',
            'business_region' => 'Greater Accra',
            'business_country' => 'Ghana',
            'business_tax_id' => 'C0000000000',
            'theme_preset' => 'emerald',
            'receipt_heading' => 'Customer receipt',
            'receipt_tax_notice' => '',
            'receipt_footer' => 'Come back soon.',
            'receipt_paper_width' => '58mm',
            'receipt_show_logo' => false,
            'receipt_show_business_contact' => true,
            'receipt_show_customer' => false,
            'receipt_show_cashier' => true,
            'receipt_show_tax_breakdown' => false,
            'receipt_show_payment_details' => true,
        ])->assertOk()
            ->assertJsonPath('data.business_name', 'Harbour Market')
            ->assertJsonPath('data.receipt_heading', 'Customer receipt')
            ->assertJsonPath('data.receipt_paper_width', '58mm')
            ->assertJsonPath('data.theme_preset', 'emerald')
            ->assertJsonPath('data.receipt_show_logo', false)
            ->assertJsonPath('data.receipt_show_tax_breakdown', false);

        $logo = $this->post('/api/admin/general-settings/assets/logo', [
            'file' => UploadedFile::fake()->image('logo.png'),
        ], ['Accept' => 'application/json'])->assertOk()->json('data.logo_url');
        $favicon = $this->post('/api/admin/general-settings/assets/favicon', [
            'file' => UploadedFile::fake()->image('favicon.png', 64, 64),
        ], ['Accept' => 'application/json'])->assertOk()->json('data.favicon_url');

        $this->assertNotEmpty($logo);
        $this->assertNotEmpty($favicon);
        $this->assertDatabaseHas('settings', ['group' => 'general', 'key' => 'business_name', 'value' => 'Harbour Market']);
        $this->getJson('/api/general-settings/public')
            ->assertOk()
            ->assertJsonPath('data.logo_url', $logo)
            ->assertJsonPath('data.favicon_url', $favicon);
    }

    public function test_general_settings_mutations_require_settings_permission(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'cashier']), 'sanctum')
            ->putJson('/api/admin/general-settings', [])
            ->assertForbidden();
    }
}
