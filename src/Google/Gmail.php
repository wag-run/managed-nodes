<?php

namespace WagRun\ManagedNodes\Google;

use App\Models\WorkflowFile;
use App\Services\WorkflowFiles;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\TextPart;

/**
 * What sending email through the Gmail API takes: the recipients, and the
 * message as MIME, which Gmail sends from the connected Google account.
 * Gmail fills in From, Date, and Message-ID, and keeps Bcc out of what
 * recipients see.
 */
class Gmail
{
    public const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public const SCOPE = 'https://www.googleapis.com/auth/gmail.send';

    /**
     * The addresses in a list separated by commas or semicolons, or in an
     * array, each a bare address or a name and an address, such as
     * Ada Lovelace <ada@example.com>. A repeated address is kept once.
     *
     * @param  string  $field  the field's label, to say which one has a line break
     * @return list<Address>
     *
     * @throws RuntimeException when an address has a line break or isn't valid
     */
    public static function addresses(mixed $value, string $field): array
    {
        $parts = is_array($value) ? $value : preg_split('/[,;](?=(?:[^"]*"[^"]*")*[^"]*$)/', (string) $value);
        $addresses = [];

        foreach ($parts ?: [] as $part) {
            $text = is_scalar($part) ? trim((string) $part) : (string) json_encode($part);

            if ($text === '') {
                continue;
            }

            if (preg_match('/[\r\n]/', $text)) {
                throw new RuntimeException(__('managed-nodes::nodes.gmail.no_line_breaks', ['field' => $field]));
            }

            try {
                $address = Address::create($text);
            } catch (InvalidArgumentException) {
                $address = null;
            }

            if ($address === null || filter_var($address->getAddress(), FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException(__('managed-nodes::nodes.gmail.not_a_valid_email_address', ['address' => $text]));
            }

            $addresses[mb_strtolower($address->getAddress())] ??= $address;
        }

        return array_values($addresses);
    }

    /**
     * A subject to send: without spaces at its ends.
     *
     * @throws RuntimeException when it has a line break, which would start another header
     */
    public static function subject(mixed $value, string $field): string
    {
        $subject = trim(is_scalar($value) ? (string) $value : (string) json_encode($value));

        if (preg_match('/[\r\n]/', $subject)) {
            throw new RuntimeException(__('managed-nodes::nodes.gmail.no_line_breaks', ['field' => $field]));
        }

        return $subject;
    }

    /**
     * The message as MIME. Names and a subject that aren't plain ASCII are
     * encoded as RFC 2047 words. With files, it's a multipart message whose
     * first part is the body.
     *
     * @param  array{to: list<Address>, cc: list<Address>, bcc: list<Address>, reply_to: list<Address>}  $recipients
     * @param  list<WorkflowFile>  $files
     */
    public static function mime(array $recipients, string $subject, string $body, bool $isHtml, array $files = []): string
    {
        $headers = new Headers;
        $headers->addTextHeader('MIME-Version', '1.0');

        foreach (['To' => 'to', 'Cc' => 'cc', 'Bcc' => 'bcc', 'Reply-To' => 'reply_to'] as $name => $key) {
            if ($recipients[$key] !== []) {
                $headers->addMailboxListHeader($name, $recipients[$key]);
            }
        }

        $headers->addTextHeader('Subject', $subject);

        return $headers->toString().self::body($body, $isHtml, $files)->toString();
    }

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

    /**
     * @param  list<WorkflowFile>  $files
     */
    protected static function body(string $body, bool $isHtml, array $files): AbstractPart
    {
        $text = new TextPart($body, 'utf-8', $isHtml ? 'html' : 'plain');

        if ($files === []) {
            return $text;
        }

        $storage = app(WorkflowFiles::class);

        return new MixedPart($text, ...array_map(
            fn (WorkflowFile $file) => new DataPart($storage->readStream($file), $file->name, $file->mime),
            $files,
        ));
    }
}
