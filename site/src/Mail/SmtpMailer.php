<?php
declare(strict_types=1);

namespace Cosmo\Mail;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * SMTP via PHPMailer. Production: SMTPS (implicit TLS) on 465 with AUTH LOGIN. Dev: Mailpit, no TLS/auth.
 * @phpstan-type SmtpConfig array{host:string,port:int,secure?:string,username?:string,password?:string,from:string,from_name?:string,verify_peer?:bool}
 */
final class SmtpMailer implements Mailer
{
    public function __construct(private array $cfg) {}

    public function send(string $to, string $subject, string $body, ?string $toName = null): void
    {
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = $this->cfg['host'];
        $m->Port = (int) $this->cfg['port'];
        $m->CharSet = PHPMailer::CHARSET_UTF8;
        $secure = $this->cfg['secure'] ?? '';
        if ($secure === 'ssl') {
            $m->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($secure === 'tls') {
            $m->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $m->SMTPSecure = '';
            $m->SMTPAutoTLS = false;
        }
        if (!empty($this->cfg['username'])) {
            $m->SMTPAuth = true;
            $m->AuthType = 'LOGIN';
            $m->Username = $this->cfg['username'];
            $m->Password = (string) ($this->cfg['password'] ?? '');
        }
        if (isset($this->cfg['verify_peer']) && !$this->cfg['verify_peer']) {
            $m->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
        }
        $m->Timeout = 20;
        $m->setFrom($this->cfg['from'], $this->cfg['from_name'] ?? 'CosmoCoffee');
        $m->addAddress($to, (string) $toName);
        $m->Subject = $subject;
        $m->Body = $body;
        $m->isHTML(false);
        $m->send();
    }
}
