<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class StorefrontAvailability
{
    public function isEnabled(): bool
    {
        $value = DB::table('settings')
            ->where('group', 'website')
            ->where('key', 'storefront_enabled')
            ->where('is_public', true)
            ->value('value');

        return $value === null || filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function setEnabled(bool $enabled): void
    {
        DB::table('settings')->updateOrInsert(
            ['group' => 'website', 'key' => 'storefront_enabled'],
            [
                'value' => $enabled ? 'true' : 'false',
                'type' => 'boolean',
                'is_public' => true,
                'is_encrypted' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }
}
