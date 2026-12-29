<?php

declare(strict_types=1);

namespace App\Support\Pfa;

// Virtual Vacation. See DOCUMENTS/VACATION-CREDITS.txt for contributors.

use Closure;
use DateTimeImmutable;
use Throwable;

final class VacationTransport
{
    /** @param Closure():VacationRepository $openRepository */
    public function __construct(
        private readonly Closure $openRepository,
    ) {}

    /**
     * Callers provide an inspected envelope and trusted transport configuration.
     * Delivery must throw on failure so a retry can claim the notification again.
     *
     * @param  callable(string,string,string):void  $deliver
     * @param  callable(string,string):void  $log
     */
    public function process(VacationMessageInspectionResult $incoming, array $configuration, callable $deliver, callable $log): void
    {
        if (! $incoming->eligible) {
            $log('debug', 'Message ignored: '.$incoming->reason);

            return;
        }

        $repository = ($this->openRepository)();
        $recipient = $incoming->envelopeRecipient;
        $sender = $incoming->envelopeSender;
        $vacation = $repository->findActiveVacation($recipient, (string) $configuration['vacation_domain']);
        if ($vacation === null) {
            $log('debug', "No active Vacation record for {$recipient}");

            return;
        }

        $address = strtolower((string) $vacation['email']);
        if (! $repository->claimNotification($vacation, $sender)) {
            $log('debug', "Notification interval has not elapsed for {$address} and {$sender}");

            return;
        }

        try {
            $name = ! empty($configuration['reply_account_name']) ? $repository->accountName($address) : '';
            $message = $this->compose($vacation, $incoming, $configuration, $name);
            $deliver($address, $sender, $message);
        } catch (Throwable $error) {
            try {
                $repository->forgetNotification($address, $sender);
            } catch (Throwable) {
                // Keep the original failure available to the transport.
            }
            throw $error;
        }

        $log('info', "Vacation response sent from {$address} to {$sender}");
    }

    /** @param array<string, mixed> $vacation @param array<string, mixed> $configuration */
    private function compose(
        array $vacation,
        VacationMessageInspectionResult $incoming,
        array $configuration,
        string $accountName = '',
    ): string {
        $email = strtolower((string) $vacation['email']);
        $subject = str_replace('$SUBJECT', $this->decodeHeader($incoming->subject), (string) $vacation['subject']);
        $body = $this->replaceDates((string) $vacation['body'], $vacation, $configuration);
        $friendly = trim((string) ($configuration['reply_friendly_from'] ?? ''));
        if ($accountName !== '') {
            $friendly = $accountName;
        }
        $from = $friendly === '' ? $email : $this->encodeHeader($friendly)." <{$email}>";
        $headers = [
            'To: '.$incoming->envelopeSender,
            'From: '.$from,
            'Subject: '.$this->encodeHeader($subject),
            'Precedence: junk',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            'MIME-Version: 1.0',
            'X-Loop: Postfix Admin Virtual Vacation',
            'Auto-Submitted: auto-replied',
        ];

        return implode("\r\n", $headers)."\r\n\r\n".quoted_printable_encode($this->normalizeBody($body))."\r\n";
    }

    /** @param array<string, mixed> $vacation @param array<string, mixed> $configuration */
    private function replaceDates(string $body, array $vacation, array $configuration): string
    {
        $format = (string) ($configuration['reply_date_format'] ?? 'Y-m-d');
        $from = new DateTimeImmutable((string) $vacation['activefrom']);
        $until = new DateTimeImmutable((string) $vacation['activeuntil']);

        return str_ireplace(
            [
                (string) ($configuration['reply_replace_from'] ?? '<%From_Date>'),
                (string) ($configuration['reply_replace_until'] ?? '<%Until_Date>'),
            ],
            [$from->format($format), $until->format($format)],
            $body,
        );
    }

    private function decodeHeader(string $value): string
    {
        $decoded = mb_decode_mimeheader($value);

        return $decoded !== '' ? $decoded : $value;
    }

    private function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], '', $value);

        return mb_encode_mimeheader($value, 'UTF-8', 'Q', "\r\n");
    }

    private function normalizeBody(string $body): string
    {
        return str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $body));
    }
}
