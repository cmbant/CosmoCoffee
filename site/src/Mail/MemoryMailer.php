<?php
declare(strict_types=1);

namespace Cosmo\Mail;

/** Collects mail in memory (unit/integration tests). */
final class MemoryMailer implements Mailer
{
    /** @var list<array{to:string,subject:string,body:string}> */
    public array $sent = [];

    public function send(string $to, string $subject, string $body, ?string $toName = null): void
    {
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    }

    public function last(): ?array
    {
        return $this->sent ? $this->sent[count($this->sent) - 1] : null;
    }
}
