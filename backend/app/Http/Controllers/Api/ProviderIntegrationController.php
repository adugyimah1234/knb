<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProviderIntegration;
use App\Support\PaystackHttp;
use App\Services\HubtelSmsService;
use App\Services\SmtpEmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProviderIntegrationController extends Controller
{
    private const PAYSTACK_CHANNELS = ['card', 'bank', 'ussd', 'qr', 'mobile_money', 'bank_transfer', 'eft'];

    private const DRIVERS = [
        'paystack' => [
            'category' => 'payment',
            'credentials' => ['secret_key', 'public_key'],
            'required_credentials' => ['secret_key'],
            'configuration' => ['currency', 'callback_url', 'channels', 'fee_disclosure'],
        ],
        'hubtel_checkout' => [
            'category' => 'payment',
            'credentials' => ['api_id', 'api_key'],
            'configuration' => ['collection_account', 'return_url', 'cancellation_url', 'fee_disclosure'],
        ],
        'expresspay' => [
            'category' => 'payment',
            'credentials' => ['merchant_id', 'api_key'],
            'configuration' => ['account_number', 'return_url', 'fee_disclosure'],
        ],
        'hubtel_sms' => [
            'category' => 'sms',
            'credentials' => ['client_id', 'client_secret'],
            'configuration' => ['sender_id'],
        ],
        'smtp' => [
            'category' => 'email',
            'credentials' => ['host', 'port', 'username', 'password', 'encryption', 'from_address', 'from_name'],
            'configuration' => [],
        ],
        'gemini' => [
            'category' => 'ai',
            'credentials' => ['api_key'],
            'configuration' => ['text_model', 'image_model'],
        ],
        'google' => [
            'category' => 'auth',
            'credentials' => ['client_id'],
            'configuration' => [],
        ],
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

    public function publicGoogleSignIn(): JsonResponse
    {
        $integration = ProviderIntegration::query()
            ->where('driver', 'google')
            ->first();

        $managedClientId = is_string($integration?->credentials['client_id'] ?? null)
            ? trim($integration->credentials['client_id'])
            : '';
        $clientId = $managedClientId !== '' ? $managedClientId : config('services.google.client_id');

        $clientId = is_string($clientId) ? trim($clientId) : '';
        $enabled = $integration
            ? ($integration->is_enabled && $integration->is_default && $managedClientId !== '')
            : $clientId !== '';

        return response()->json([
            'data' => [
                'enabled' => $enabled,
                'client_id' => $clientId,
            ],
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
            'configuration' => ['sometimes', 'array:'.implode(',', self::DRIVERS[$driver]['configuration'])],
            'is_test_mode' => ['sometimes', 'boolean'],
            'is_enabled' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        if (! $this->hasRequiredCredentials($driver, $data['credentials'])) {
            throw ValidationException::withMessages([
                'credentials' => ['Provide all required credentials for the selected provider.'],
            ]);
        }
        $this->validatePaystackKeyMode($driver, $data['credentials'], $data['is_test_mode'] ?? true);
        if (($data['is_default'] ?? false) && ! ($data['is_enabled'] ?? false)) {
            throw ValidationException::withMessages([
                'is_default' => ['Enable a provider before making it the default.'],
            ]);
        }
        $this->validateFeeDisclosure($driver, $data['configuration'] ?? [], $data['is_enabled'] ?? false);
        if ($driver === 'smtp') {
            $this->validateSmtpCredentials($data['credentials']);
        }
        if ($driver === 'google') {
            $this->validateGoogleCredentials($data['credentials']);
        }

        $this->validateConfiguration($driver, $data['configuration'] ?? [], $data['is_enabled'] ?? false);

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
            'configuration' => ['sometimes', 'array:'.implode(',', self::DRIVERS[$integration->driver]['configuration'])],
            'is_test_mode' => ['sometimes', 'boolean'],
            'is_enabled' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        $credentials = array_merge($integration->credentials ?? [], $data['credentials'] ?? []);
        foreach ($data['clear_credentials'] ?? [] as $key) {
            unset($credentials[$key]);
        }

        $this->validatePaystackKeyMode(
            $integration->driver,
            $credentials,
            $data['is_test_mode'] ?? $integration->is_test_mode,
        );
        if ($integration->driver === 'smtp' && $this->hasRequiredCredentials('smtp', $credentials)) {
            $this->validateSmtpCredentials($credentials);
        }
        if ($integration->driver === 'google' && $this->hasRequiredCredentials('google', $credentials)) {
            $this->validateGoogleCredentials($credentials);
        }
        if (($data['is_enabled'] ?? $integration->is_enabled) && ! $this->hasRequiredCredentials($integration->driver, $credentials)) {
            throw ValidationException::withMessages([
                'credentials' => ['All required credentials must be configured before enabling this provider.'],
            ]);
        }
        $this->validateFeeDisclosure(
            $integration->driver,
            array_merge($integration->configuration ?? [], $data['configuration'] ?? []),
            $data['is_enabled'] ?? $integration->is_enabled,
        );
        if (($data['is_default'] ?? false) && ! ($data['is_enabled'] ?? $integration->is_enabled)) {
            throw ValidationException::withMessages([
                'is_default' => ['Enable a provider before making it the default.'],
            ]);
        }

        $configuration = array_merge($integration->configuration ?? [], $data['configuration'] ?? []);
        $this->validateConfiguration(
            $integration->driver,
            $configuration,
            $data['is_enabled'] ?? $integration->is_enabled,
        );

        $integration = DB::transaction(function () use ($data, $integration, $credentials, $configuration) {
            if ($data['is_default'] ?? false) {
                ProviderIntegration::where('category', $integration->category)
                    ->where('id', '!=', $integration->id)
                    ->update(['is_default' => false]);
            }

            $fields = array_intersect_key($data, array_flip(['name', 'is_test_mode', 'is_enabled', 'is_default']));
            if (array_key_exists('is_enabled', $fields) && ! $fields['is_enabled']) {
                $fields['is_default'] = false;
            }

            $integration->fill([
                ...$fields,
                'credentials' => $credentials,
                'configuration' => $configuration,
                'connection_status' => 'not_tested',
                'last_error' => null,
            ])->save();

            return $integration->refresh();
        });

        return response()->json(['data' => $this->publicData($integration)]);
    }

    public function testPaystack(ProviderIntegration $integration): JsonResponse
    {
        if ($integration->driver !== 'paystack') {
            throw ValidationException::withMessages([
                'integration' => ['Only Paystack integrations can be tested with this endpoint.'],
            ]);
        }

        $secretKey = $integration->credentials['secret_key'] ?? null;
        if (! is_string($secretKey) || $secretKey === '') {
            throw ValidationException::withMessages([
                'credentials.secret_key' => ['Configure a Paystack secret key before testing the connection.'],
            ]);
        }

        try {
            $response = PaystackHttp::client()
                ->withToken($secretKey)
                ->acceptJson()
                ->timeout(15)
                ->get('https://api.paystack.co/integration/payment_session_timeout');
        } catch (ConnectionException) {
            $integration->update([
                'connection_status' => 'failed',
                'last_tested_at' => now(),
                'last_error' => 'Paystack connection could not be reached.',
            ]);

            return response()->json(['message' => 'Could not reach Paystack. Check the server connection and try again.'], 502);
        }

        $body = $response->json();
        if (! $response->successful() || ($body['status'] ?? false) !== true) {
            $integration->update([
                'connection_status' => 'failed',
                'last_tested_at' => now(),
                'last_error' => 'Paystack rejected the credentials or connection test.',
            ]);

            return response()->json(['message' => 'Paystack rejected the credentials. Check the secret key and mode.'], 422);
        }

        $integration->update([
            'connection_status' => 'connected',
            'last_tested_at' => now(),
            'last_error' => null,
        ]);

        return response()->json([
            'data' => [
                'connection_status' => 'connected',
                'last_tested_at' => $integration->last_tested_at,
            ],
        ]);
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
        $integration->update([
            'connection_status' => 'connected',
            'last_tested_at' => now(),
            'last_error' => null,
        ]);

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

        try {
            $notification = $emailService->sendTestMessage(
                $integration,
                $request->user(),
                $data['recipient'],
                $data['subject'],
                $data['content'],
            );
        } catch (Throwable $exception) {
            Log::warning('SMTP integration test email failed.', [
                'integration_id' => $integration->id,
                'exception' => $exception,
            ]);
            $integration->update([
                'connection_status' => 'failed',
                'last_tested_at' => now(),
                'last_error' => str_contains(strtolower($exception->getMessage()), 'auth')
                    ? 'Gmail authentication failed. Use a 16-character Gmail app password and verify 2-Step Verification.'
                    : 'SMTP test failed. Check the hostname, port, encryption, and credentials.',
            ]);

            return response()->json([
                'message' => 'SMTP test failed. Check the hostname, port, encryption, and credentials, then try again.',
            ], 502);
        }
        $integration->update([
            'connection_status' => 'connected',
            'last_tested_at' => now(),
            'last_error' => null,
        ]);

        return response()->json([
            'data' => [
                'id' => $notification->id,
                'status' => $notification->status,
                'recipient' => $notification->recipient,
            ],
        ], 202);
    }

    private function validateConfiguration(string $driver, array $configuration, bool $isEnabled): void
    {
        if ($driver === 'paystack') {
            if (isset($configuration['currency']) && $configuration['currency'] !== 'GHS') {
                throw ValidationException::withMessages([
                    'configuration.currency' => ['This deployment currently supports GHS payments only.'],
                ]);
            }

            if (isset($configuration['callback_url']) && $configuration['callback_url'] !== null && $configuration['callback_url'] !== '') {
                if (! is_string($configuration['callback_url'])) {
                    throw ValidationException::withMessages([
                        'configuration.callback_url' => ['Enter a valid callback URL.'],
                    ]);
                }
                $parts = parse_url($configuration['callback_url']);
                $isLocalHttp = ($parts['scheme'] ?? null) === 'http'
                    && in_array($parts['host'] ?? null, ['localhost', '127.0.0.1'], true);
                if (! filter_var($configuration['callback_url'], FILTER_VALIDATE_URL)
                    || (($parts['scheme'] ?? null) !== 'https' && ! $isLocalHttp)) {
                    throw ValidationException::withMessages([
                        'configuration.callback_url' => ['Use an HTTPS callback URL (HTTP is allowed for localhost development).'],
                    ]);
                }
            }

            if (isset($configuration['channels'])) {
                $channels = $configuration['channels'];
                if (! is_array($channels) || $channels === []) {
                    throw ValidationException::withMessages([
                        'configuration.channels' => ['Choose at least one supported Paystack payment channel.'],
                    ]);
                }
                foreach ($channels as $channel) {
                    if (! is_string($channel) || ! in_array($channel, self::PAYSTACK_CHANNELS, true)) {
                        throw ValidationException::withMessages([
                            'configuration.channels' => ['Choose at least one supported Paystack payment channel.'],
                        ]);
                    }
                }
            }
        }

        if ($driver === 'hubtel_checkout' && empty($configuration['collection_account'])) {
            throw ValidationException::withMessages([
                'configuration.collection_account' => ['A Hubtel collection account number is required.'],
            ]);
        }

        if ($driver === 'hubtel_checkout') {
            foreach (['return_url', 'cancellation_url'] as $urlField) {
                if ($isEnabled && (empty($configuration[$urlField]) || ! filter_var($configuration[$urlField], FILTER_VALIDATE_URL))) {
                    throw ValidationException::withMessages([
                        "configuration.{$urlField}" => ['A valid checkout redirect URL is required.'],
                    ]);
                }
            }
        }

        if ($driver === 'expresspay' && $isEnabled) {
            if (empty($configuration['account_number'])) {
                throw ValidationException::withMessages([
                    'configuration.account_number' => ['An ExpressPay account number is required.'],
                ]);
            }

            $returnUrl = $configuration['return_url'] ?? null;
            $parts = is_string($returnUrl) ? parse_url($returnUrl) : false;
            $isLocalHttp = is_array($parts)
                && ($parts['scheme'] ?? null) === 'http'
                && in_array($parts['host'] ?? null, ['localhost', '127.0.0.1'], true);
            if (! is_string($returnUrl)
                || ! filter_var($returnUrl, FILTER_VALIDATE_URL)
                || (($parts['scheme'] ?? null) !== 'https' && ! $isLocalHttp)) {
                throw ValidationException::withMessages([
                    'configuration.return_url' => ['Use an HTTPS storefront return URL (HTTP is allowed for localhost development).'],
                ]);
            }
        }

        if ($driver === 'hubtel_sms' && empty($configuration['sender_id'])) {
            throw ValidationException::withMessages([
                'configuration.sender_id' => ['An approved Hubtel SMS sender ID is required.'],
            ]);
        }

        if ($driver === 'gemini') {
            foreach (['text_model', 'image_model'] as $modelField) {
                if (isset($configuration[$modelField])
                    && (! is_string($configuration[$modelField])
                        || preg_match('/\A[a-zA-Z0-9._-]{1,100}\z/', $configuration[$modelField]) !== 1)) {
                    throw ValidationException::withMessages([
                        "configuration.{$modelField}" => ['Enter a valid Gemini model name.'],
                    ]);
                }
            }
        }
    }

    private function validateFeeDisclosure(string $driver, array $configuration, bool $isEnabled): void
    {
        if (($isEnabled || $driver === 'expresspay') && self::DRIVERS[$driver]['category'] === 'payment') {
            $disclosure = $configuration['fee_disclosure'] ?? null;
            if (! is_string($disclosure) || trim($disclosure) === '' || mb_strlen($disclosure) > 500) {
                throw ValidationException::withMessages([
                    'configuration.fee_disclosure' => [
                        'Enter a clear payment fee disclosure (up to 500 characters) before enabling this provider.',
                    ],
                ]);
            }
        }
    }

    private function hasRequiredCredentials(string $driver, array $credentials): bool
    {
        $requiredCredentials = self::DRIVERS[$driver]['required_credentials'] ?? self::DRIVERS[$driver]['credentials'];
        foreach ($requiredCredentials as $requiredKey) {
            if (! isset($credentials[$requiredKey]) || $credentials[$requiredKey] === '') {
                return false;
            }
        }

        return true;
    }

    private function validatePaystackKeyMode(string $driver, array $credentials, bool $isTestMode): void
    {
        if ($driver !== 'paystack' || empty($credentials['secret_key'])) {
            return;
        }

        $secretKey = $credentials['secret_key'];
        $matchesMode = ($isTestMode && str_starts_with($secretKey, 'sk_test_'))
            || (! $isTestMode && str_starts_with($secretKey, 'sk_live_'));

        if (! $matchesMode) {
            throw ValidationException::withMessages([
                'credentials.secret_key' => [
                    $isTestMode
                        ? 'Test mode requires a Paystack test secret key (sk_test_...).'
                        : 'Live mode requires a Paystack live secret key (sk_live_...).',
                ],
            ]);
        }
    }

    private function validateGoogleCredentials(array $credentials): void
    {
        $clientId = $credentials['client_id'] ?? null;
        if (! is_string($clientId)
            || ! preg_match('/\A\d+-[a-z0-9]+\.apps\.googleusercontent\.com\z/i', trim($clientId))) {
            throw ValidationException::withMessages([
                'credentials.client_id' => ['Enter a valid Google OAuth web client ID ending in .apps.googleusercontent.com.'],
            ]);
        }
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

        $host = strtolower(trim((string) ($credentials['host'] ?? '')));
        $port = (int) $credentials['port'];
        $encryption = $credentials['encryption'];
        if ($host === 'smtp.gmail.com' && $encryption === 'tls' && $port !== 587) {
            throw ValidationException::withMessages([
                'credentials.port' => ['Gmail TLS / STARTTLS requires port 587.'],
            ]);
        }
        if ($host === 'smtp.gmail.com' && $encryption === 'ssl' && $port !== 465) {
            throw ValidationException::withMessages([
                'credentials.port' => ['Gmail SSL / SMTPS requires port 465.'],
            ]);
        }

        if (! filter_var($credentials['from_address'] ?? null, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'credentials.from_address' => ['Enter a valid sender email address.'],
            ]);
        }

        $host = $credentials['host'] ?? null;
        $isValidHostname = is_string($host)
            && $host === trim($host)
            && (
                filter_var($host, FILTER_VALIDATE_IP) !== false
                || preg_match(
                    '/\A(?=.{1,253}\z)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*\.?\z/D',
                    $host,
                ) === 1
            );
        if (! $isValidHostname) {
            throw ValidationException::withMessages([
                'credentials.host' => ['Enter a bare SMTP hostname (for example, smtp.example.com), not a website URL.'],
            ]);
        }

        if (trim((string) ($credentials['from_name'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'credentials.from_name' => ['An SMTP sender name is required.'],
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
            'credentials_configured' => $this->hasRequiredCredentials($integration->driver, $integration->credentials ?? []),
            'is_test_mode' => $integration->is_test_mode,
            'is_enabled' => $integration->is_enabled,
            'is_default' => $integration->is_default,
            'connection_status' => $integration->connection_status,
            'last_tested_at' => $integration->last_tested_at,
            'last_error' => $integration->last_error,
            'webhook_url' => in_array($integration->driver, ['paystack', 'hubtel_checkout'], true)
                ? rtrim(config('app.url'), '/').'/api/webhooks/payments/'.($integration->driver === 'hubtel_checkout' ? 'hubtel_checkout' : 'paystack').'/'.$integration->code
                : null,
            'created_at' => $integration->created_at,
            'updated_at' => $integration->updated_at,
        ];
    }
}
