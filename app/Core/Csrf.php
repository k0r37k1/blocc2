<?php

declare(strict_types=1);

namespace Blocc\Core;

/** Ein Token pro Session; arbeitet auf dem Session-Array, damit es ohne echte Session testbar ist. */
final class Csrf
{
    /** @param array<string, mixed> $session */
    public static function token(array &$session): string
    {
        $token = $session['csrf'] ?? null;
        if (!is_string($token) || $token === '') {
            $token = $session['csrf'] = bin2hex(random_bytes(32));
        }

        return $token;
    }

    /** @param array<string, mixed> $session */
    public static function valid(array $session, ?string $submitted): bool
    {
        $token = $session['csrf'] ?? null;

        return is_string($token) && $token !== '' && $submitted !== null && hash_equals($token, $submitted);
    }
}
