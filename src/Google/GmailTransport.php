<?php

namespace WagRun\ManagedNodes\Google;

use App\Engine\RetryPolicy;
use App\Models\Credential;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;

/**
 * Sends mail through the Gmail API as a connected Google account, for the
 * core Send email node. Gmail sends the message as it's given, from the
 * account's address, and keeps a copy in its Sent folder.
 *
 * A failure worth retrying, such as Google being down or rate limiting, is
 * a {@see TransportException}. One that isn't, such as an account that
 * isn't allowed to send, is a plain {@see RuntimeException}.
 */
class GmailTransport extends AbstractTransport
{
    public function __construct(protected Credential $credential)
    {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'gmail';
    }

    protected function doSend(SentMessage $message): void
    {
        $client = GoogleSheets::client($this->credential, Gmail::API);

        try {
            $response = $client->post('messages/send', ['raw' => Gmail::raw($this->mime($message))]);
        } catch (ConnectionException $e) {
            throw new TransportException(__('managed-nodes::nodes.google_sheets.could_not_reach_google', ['message' => $e->getMessage()]), 0, $e);
        }

        if (Gmail::lacksScope($response)) {
            throw new RuntimeException(__('managed-nodes::nodes.gmail.reconnect_to_send', ['name' => $this->credential->description]));
        }

        if (! $response->successful()) {
            $failure = GoogleSheets::failure($response);

            throw RetryPolicy::isRetryableStatus($response->status()) ? new TransportException($failure) : new RuntimeException($failure);
        }

        $message->setMessageId((string) $response->json('id'));
    }

    /**
     * The message as Gmail takes it: with its Bcc header, which Gmail sends
     * to and then leaves out of what recipients see. Symfony leaves it out
     * of the message itself, since an SMTP server gets it in the envelope.
     */
    protected function mime(SentMessage $message): string
    {
        $original = $message->getOriginalMessage();
        $bcc = $original instanceof Email ? $original->getBcc() : [];

        if ($bcc === []) {
            return $message->toString();
        }

        $headers = new Headers;
        $headers->addMailboxListHeader('Bcc', $bcc);

        return $headers->toString().$message->toString();
    }
}
