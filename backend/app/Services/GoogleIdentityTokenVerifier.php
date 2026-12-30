<?php

namespace App\Services;

use Google\Auth\AccessToken;
use App\Models\ProviderIntegration;

class GoogleIdentityTokenVerifier
{
    /**
     * @return array{sub: string, email: string, name: string, email_is_trusted: bool}|null
     */
    public function verify(string $credential): ?array
    {
        $integration = ProviderIntegration::query()
            ->where('driver', 'google')
            ->first();

        $clientId = $integration
            ? (($integration->is_enabled && $integration->is_default)
                ? ($integration->credentials['client_id'] ?? null)
                : null)
            : config('services.google.client_id');
        if (! is_string($clientId) || $clientId === '') {
            abort(503, 'Google sign-in is not configured.');
        }

        $claims = (new AccessToken)->verify($credential, [
            'audience' => $clientId,
        ]);
        if (! is_array($claims)) {
            return null;
        }

        $subject = $claims['sub'] ?? null;
        $email = $claims['email'] ?? null;
        $name = $claims['name'] ?? null;
        $emailVerified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (! is_string($subject) || $subject === '' || ! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL) || ! $emailVerified) {
            return null;
        }

        $email = mb_strtolower(trim($email));
        $hostedDomain = $claims['hd'] ?? null;

        return [
            'sub' => $subject,
            'email' => $email,
            'name' => is_string($name) && trim($name) !== '' ? trim($name) : $email,
            'email_is_trusted' => str_ends_with($email, '@gmail.com') || (is_string($hostedDomain) && $hostedDomain !== ''),
        ];
    }
}
