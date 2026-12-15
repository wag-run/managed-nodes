<?php

namespace WagRun\ManagedNodes\Google;

use Illuminate\Http\Client\Response;

/**
 * What sending email through the Gmail API takes, for {@see GmailTransport}.
 */
class Gmail
{
    public const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public const SCOPE = 'https://www.googleapis.com/auth/gmail.send';

    /**
     * $mime as the Gmail API's raw field takes it: base64url.
     */
    public static function raw(string $mime): string
    {
        return strtr(base64_encode($mime), '+/', '-_');
    }

    /**
     * Whether Google refused because the connection wasn't allowed to send
     * email: an account connected before the Gmail scope was asked for.
     */
    public static function lacksScope(Response $response): bool
    {
        if ($response->status() !== 403) {
            return false;
        }

        $reasons = [
            ...array_column((array) ($response->json('error.details') ?? []), 'reason'),
            ...array_column((array) ($response->json('error.errors') ?? []), 'reason'),
        ];

        return in_array('ACCESS_TOKEN_SCOPE_INSUFFICIENT', $reasons, true)
            || in_array('insufficientPermissions', $reasons, true)
            || str_contains($response->header('WWW-Authenticate'), 'insufficient_scope');
    }
}
