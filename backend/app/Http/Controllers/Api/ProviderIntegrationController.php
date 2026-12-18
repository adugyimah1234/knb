<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProviderIntegration;
use App\Services\HubtelSmsService;
use App\Services\SmtpEmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProviderIntegrationController extends Controller
{
    private const DRIVERS = [
        'paystack' => ['category' => 'payment', 'credentials' => ['secret_key', 'public_key']],
        'hubtel_checkout' => ['category' => 'payment', 'credentials' => ['api_id', 'api_key']],
        'hubtel_sms' => ['category' => 'sms', 'credentials' => ['client_id', 'client_secret']],
        'smtp' => ['category' => 'email', 'credentials' => ['host', 'port', 'username', 'password', 'encryption', 'from_address', 'from_name']],
    ];

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => ProviderIntegration::query()
                ->orderBy('category')
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get()
                ->map(fn (ProviderIntegration $integration) => $this->publicData($integration)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $driver = $request->input('driver');
        if (! is_string($driver) || ! isset(self::DRIVERS[$driver])) {
            throw ValidationException::withMessages(['driver' => ['Choose a supported provider driver.']]);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', 'alpha_dash', 'unique:provider_integrations,code'],
            'name' => ['required', 'string', 'max:255'],
            'driver' => ['required', Rule::in(array_keys(self::DRIVERS))],
            'credentials' => ['required', 'array:'.implode(',', self::DRIVERS[$driver]['credentials'])],
            'credentials.*' => ['required', 'string', 'max:4096'],
            'configuration' => ['sometimes', 'array'],
            'is_test_mode' => ['sometimes', 'boolean'],
            'is_enabled' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        if (! $this->hasRequiredCredentials($driver, $data['credentials'])) {
            throw ValidationException::withMessages([
                'credentials' => ['Provide all required credentials for the selected provider.'],
            ]);
        }
        if ($driver === 'smtp') {
            $this->validateSmtpCredentials($data['credentials']);
        }

        $this->validateConfiguration($driver, $data['configuration'] ?? []);

        $integration = DB::transaction(function () use ($data, $driver) {
            if ($data['is_default'] ?? false) {
                ProviderIntegration::where('category', self::DRIVERS[$driver]['category'])
                    ->update(['is_default' => false]);
            }

            return ProviderIntegration::create([
                ...$data,
                'category' => self::DRIVERS[$driver]['category'],
                'is_enabled' => $data['is_enabled'] ?? false,
                'is_default' => $data['is_default'] ?? false,
                'connection_status' => 'not_tested',
            ]);
        });

        return response()->json(['data' => $this->publicData($integration)], 201);
    }

    public function update(Request $request, ProviderIntegration $integration): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'credentials' => ['sometimes', 'array:'.implode(',', self::DRIVERS[$integration->driver]['credentials'])],
            'credentials.*' => ['required', 'string', 'max:4096'],
            'clear_credentials' => ['sometimes', 'array'],
            'clear_credentials.*' => ['string', Rule::in(self::DRIVERS[$integration->driver]['credentials'])],
            'configuration' => ['sometimes', 'array'],
            'is_test_mode' => ['sometimes', 'boolean'],
            'is_enabled' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        $credentials = array_merge($integration->credentials ?? [], $data['credentials'] ?? []);
        foreach ($data['clear_credentials'] ?? [] as $key) {
            unset($credentials[$key]);
        }

        if ($integration->driver === 'smtp' && $this->hasRequiredCredentials('smtp', $credentials)) {
            $this->validateSmtpCredentials($credentials);
        }
        if (($data['is_enabled'] ?? $integration->is_enabled) && ! $this->hasRequiredCredentials($integration->driver, $credentials)) {
            throw ValidationException::withMessages([
                'credentials' => ['All required credentials must be configured before enabling this provider.'],
            ]);
        }

        $configuration = array_merge($integration->configuration ?? [], $data['configuration'] ?? []);
        $this->validateConfiguration($integration->driver, $configuration);

        $integration = DB::transaction(function () use ($data, $integration, $credentials, $configuration) {
            if ($data['is_default'] ?? false) {
                ProviderIntegration::where('category', $integration->category)
                    ->where('id', '!=', $integration->id)
                    ->update(['is_default' => false]);
            }

            $integration->fill([
                ...array_intersect_key($data, array_flip(['name', 'is_test_mode', 'is_enabled', 'is_default'])),
                'credentials' => $credentials,
                'configuration' => $configuration,
                'connection_status' => 'not_tested',
                'last_error' => null,
            ])->save();

            return $integration->refresh();
        });

        return response()->json(['data' => $this->publicData($integration)]);
    }

    public function sendTestSms(Request $request, ProviderIntegration $integration, HubtelSmsService $smsService): JsonResponse
    {
        $data = $request->validate([
            'recipient' => ['required', 'string', 'regex:/^\+?[1-9][0-9]{6,14}$/'],
            'content' => ['required', 'string', 'max:1600'],
        ]);

        $notification = $smsService->sendTestMessage(
            $integration,
            $request->user(),
            $data['recipient'],
            $data['content'],
        );

        return response()->json([
            'data' => [
                'id' => $notification->id,
                'provider_message_id' => $notification->provider_message_id,
                'status' => $notification->status,
                'recipient' => $notification->recipient,
            ],
        ], 202);
    }

    public function sendTestEmail(Request $request, ProviderIntegration $integration, SmtpEmailService $emailService): JsonResponse
    {
        $data = $request->validate([
            'recipient' => ['required', 'email', 'max:255'],
            'subject' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string', 'max:100000'],
        ]);

        $notification = $emailService->sendTestMessage(
            $integration,
            $request->user(),
            $data['recipient'],
            $data['subject'],
            $data['content'],
        );

        return response()->json([
            'data' => [
                'id' => $notification->id,
                'status' => $notification->status,
                'recipient' => $notification->recipient,
            ],
        ], 202);
    }

    private function validateConfiguration(string $driver, array $configuration): void
    {
        if ($driver === 'hubtel_checkout' && empty($configuration['collection_account'])) {
            throw ValidationException::withMessages([
                'configuration.collection_account' => ['A Hubtel collection account number is required.'],
            ]);
        }

        if ($driver === 'hubtel_checkout') {
            foreach (['return_url', 'cancellation_url'] as $urlField) {
                if (empty($configuration[$urlField]) || ! filter_var($configuration[$urlField], FILTER_VALIDATE_URL)) {
                    throw ValidationException::withMessages([
                        "configuration.{$urlField}" => ['A valid checkout redirect URL is required.'],
                    ]);
                }
            }
        }

        if ($driver === 'hubtel_sms' && empty($configuration['sender_id'])) {
            throw ValidationException::withMessages([
                'configuration.sender_id' => ['An approved Hubtel SMS sender ID is required.'],
            ]);
        }

        if ($driver === 'paystack' && isset($configuration['currency']) && $configuration['currency'] !== 'GHS') {
            throw ValidationException::withMessages([
                'configuration.currency' => ['This deployment currently supports GHS payments only.'],
            ]);
        }
    }

    private function hasRequiredCredentials(string $driver, array $credentials): bool
    {
        foreach (self::DRIVERS[$driver]['credentials'] as $requiredKey) {
            if (! isset($credentials[$requiredKey]) || $credentials[$requiredKey] === '') {
                return false;
            }
        }

        return true;
    }

    private function validateSmtpCredentials(array $credentials): void
    {
        if (! filter_var($credentials['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])) {
            throw ValidationException::withMessages([
                'credentials.port' => ['SMTP port must be an integer between 1 and 65535.'],
            ]);
        }

        if (! in_array($credentials['encryption'] ?? null, ['tls', 'ssl', 'none'], true)) {
            throw ValidationException::withMessages([
                'credentials.encryption' => ['Choose tls, ssl, or none for SMTP encryption.'],
            ]);
        }

        if (! filter_var($credentials['from_address'] ?? null, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'credentials.from_address' => ['Enter a valid sender email address.'],
            ]);
        }

        if (trim((string) ($credentials['host'] ?? '')) === '' || trim((string) ($credentials['from_name'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'credentials' => ['SMTP host and sender name are required.'],
            ]);
        }
    }

    private function publicData(ProviderIntegration $integration): array
    {
        return [
            'id' => $integration->id,
            'code' => $integration->code,
            'name' => $integration->name,
            'category' => $integration->category,
            'driver' => $integration->driver,
            'configuration' => $integration->configuration,
            'credential_fields' => array_keys($integration->credentials ?? []),
            'is_test_mode' => $integration->is_test_mode,
            'is_enabled' => $integration->is_enabled,
            'is_default' => $integration->is_default,
            'connection_status' => $integration->connection_status,
            'last_tested_at' => $integration->last_tested_at,
            'last_error' => $integration->last_error,
            'webhook_url' => $integration->category === 'payment'
                ? rtrim(config('app.url'), '/').'/api/webhooks/payments/'.($integration->driver === 'hubtel_checkout' ? 'hubtel_checkout' : 'paystack').'/'.$integration->code
                : null,
            'created_at' => $integration->created_at,
            'updated_at' => $integration->updated_at,
        ];
    }
}
