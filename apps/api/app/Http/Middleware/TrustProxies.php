<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies;

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;

    /**
     * Resolve trusted proxies from cached configuration without emitting empty arrays.
     *
     * @return array<int, string>|string|null
     */
    protected function proxies()
    {
        $configured = config('app.trusted_proxies');

        if ($configured === null) {
            return parent::proxies();
        }

        if (is_array($configured)) {
            $proxies = array_values(array_filter(
                array_map(static fn (mixed $item): string => trim((string) $item), $configured),
                static fn (string $item): bool => $item !== ''
            ));

            return $proxies === [] ? null : $proxies;
        }

        $value = trim((string) $configured);

        if ($value === '') {
            return null;
        }

        if ($value === '*') {
            return '*';
        }

        $proxies = array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $item): bool => $item !== ''
        ));

        return $proxies === [] ? null : $proxies;
    }
}
