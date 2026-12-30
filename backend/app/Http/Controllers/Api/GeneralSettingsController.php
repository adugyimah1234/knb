<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class GeneralSettingsController extends Controller
{
    private const SETTING_GROUP = 'general';

    private const DEFAULTS = [
        'app_name' => 'RetailPro',
        'business_name' => 'KNB Marketplace',
        'theme_preset' => 'neutral',
        'theme_primary' => '#344054',
        'theme_accent' => '#edf1f6',
        'theme_heading_font' => 'geist',
        'theme_font' => 'geist',
        'theme_radius' => 'rounded',
        'legal_name' => '',
        'business_email' => '',
        'business_phone' => '',
        'business_website' => '',
        'business_address' => '',
        'business_city' => '',
        'business_region' => '',
        'business_country' => 'Ghana',
        'business_tax_id' => '',
        'receipt_heading' => 'Sales receipt',
        'receipt_tax_notice' => 'GRA E-VAT submission is manual until official integration access is provided.',
        'receipt_footer' => 'Thank you for shopping with us.',
        'receipt_paper_width' => '80mm',
        'receipt_show_logo' => true,
        'receipt_show_business_contact' => true,
        'receipt_show_customer' => true,
        'receipt_show_cashier' => true,
        'receipt_show_tax_breakdown' => true,
        'receipt_show_payment_details' => true,
    ];

    private const ASSET_KEYS = [
        'logo' => 'logo_path',
        'favicon' => 'favicon_path',
    ];

    public function publicSettings(): JsonResponse
    {
        return response()->json(['data' => $this->settingsData()]);
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->settingsData()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'app_name' => ['required', 'string', 'max:100'],
            'business_name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'business_email' => ['nullable', 'email', 'max:255'],
            'business_phone' => ['nullable', 'string', 'max:32'],
            'business_website' => ['nullable', 'url', 'max:255'],
            'business_address' => ['nullable', 'string', 'max:500'],
            'business_city' => ['nullable', 'string', 'max:120'],
            'business_region' => ['nullable', 'string', 'max:120'],
            'business_country' => ['nullable', 'string', 'max:120'],
            'business_tax_id' => ['nullable', 'string', 'max:80'],
            'theme_preset' => ['required', 'in:neutral,blue,emerald,amber,rose,violet,orange,cyan,custom'],
            'theme_primary' => ['sometimes', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'theme_accent' => ['sometimes', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'theme_heading_font' => ['sometimes', 'in:geist,inter,serif,mono'],
            'theme_font' => ['sometimes', 'in:geist,inter,serif,mono'],
            'theme_radius' => ['sometimes', 'in:sharp,rounded,pill'],
            'receipt_heading' => ['required', 'string', 'max:100'],
            'receipt_tax_notice' => ['nullable', 'string', 'max:500'],
            'receipt_footer' => ['nullable', 'string', 'max:500'],
            'receipt_paper_width' => ['required', 'in:58mm,80mm'],
            'receipt_show_logo' => ['required', 'boolean'],
            'receipt_show_business_contact' => ['required', 'boolean'],
            'receipt_show_customer' => ['required', 'boolean'],
            'receipt_show_cashier' => ['required', 'boolean'],
            'receipt_show_tax_breakdown' => ['required', 'boolean'],
            'receipt_show_payment_details' => ['required', 'boolean'],
        ]);

        foreach ($data as $key => $value) {
            $this->saveSetting($key, $value, is_bool($value) ? 'boolean' : 'string');
        }

        return response()->json(['data' => $this->settingsData()]);
    }

    public function uploadAsset(Request $request, string $asset): JsonResponse
    {
        $key = self::ASSET_KEYS[$asset] ?? null;
        if ($key === null) {
            throw ValidationException::withMessages(['asset' => ['Choose a supported branding asset.']]);
        }

        $rules = $asset === 'logo'
            ? ['file' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120']]
            : ['file' => ['required', 'file', 'mimes:png,ico', 'max:1024']];
        /** @var UploadedFile $file */
        $file = $request->validate($rules)['file'];
        $path = $file->storePublicly("branding/{$asset}", 'public');
        $previousPath = $this->storedValue($key);

        $this->saveSetting($key, $path, 'string');
        $this->deleteStoredFile($previousPath, $path);

        return response()->json(['data' => $this->settingsData()]);
    }

    public function deleteAsset(string $asset): JsonResponse
    {
        $key = self::ASSET_KEYS[$asset] ?? null;
        if ($key === null) {
            throw ValidationException::withMessages(['asset' => ['Choose a supported branding asset.']]);
        }

        $path = $this->storedValue($key);
        DB::table('settings')
            ->where('group', self::SETTING_GROUP)
            ->where('key', $key)
            ->delete();
        $this->deleteStoredFile($path);

        return response()->json(['data' => $this->settingsData()]);
    }

    private function settingsData(): array
    {
        $stored = DB::table('settings')
            ->where('group', self::SETTING_GROUP)
            ->where('is_public', true)
            ->get()
            ->keyBy('key');

        $settings = self::DEFAULTS;
        foreach (self::DEFAULTS as $key => $default) {
            $row = $stored->get($key);
            if ($row === null) {
                continue;
            }

            $settings[$key] = is_bool($default)
                ? filter_var($row->value, FILTER_VALIDATE_BOOLEAN)
                : ($row->value ?? $default);
        }

        foreach (self::ASSET_KEYS as $asset => $key) {
            $path = $stored->get($key)?->value;
            $settings["{$asset}_url"] = is_string($path) && $path !== ''
                ? Storage::disk('public')->url($path)
                : null;
        }

        return $settings;
    }

    private function storedValue(string $key): ?string
    {
        $value = DB::table('settings')
            ->where('group', self::SETTING_GROUP)
            ->where('key', $key)
            ->value('value');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function saveSetting(string $key, mixed $value, string $type): void
    {
        DB::table('settings')->updateOrInsert(
            ['group' => self::SETTING_GROUP, 'key' => $key],
            [
                'value' => is_bool($value) ? ($value ? 'true' : 'false') : $value,
                'type' => $type,
                'is_public' => true,
                'is_encrypted' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    private function deleteStoredFile(?string $path, ?string $replacementPath = null): void
    {
        if ($path !== null && $path !== $replacementPath) {
            Storage::disk('public')->delete($path);
        }
    }
}
