<?php

namespace App\Services;

use InvalidArgumentException;

class ChannelWebhookUrlPolicy
{
    public function assertSafe(string $url, bool $resolveHost = false): void
    {
        $parts = parse_url($url);
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if (
            ! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || in_array($host, ['localhost', 'metadata.google.internal'], true)
            || preg_match('/\.(local|localhost|internal|lan)$/', $host)
        ) {
            throw new InvalidArgumentException('Webhook URLs must use HTTPS and a public host.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $this->assertPublicIp($host);

            return;
        }

        if ($resolveHost) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            $addresses = collect($records ?: [])
                ->map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null)
                ->filter()
                ->unique()
                ->values();
            if ($addresses->isEmpty()) {
                throw new InvalidArgumentException('Webhook host did not resolve to a public address.');
            }
            foreach ($addresses as $address) {
                $this->assertPublicIp($address);
            }
        }
    }

    private function assertPublicIp(string $ip): void
    {
        $public = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        );
        if ($public === false) {
            throw new InvalidArgumentException('Webhook URLs cannot target private or reserved IP addresses.');
        }
    }
}
