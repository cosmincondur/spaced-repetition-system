<?php

declare(strict_types=1);

namespace App\Hosted\Accounts;

use App\DeploymentMode;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

final class AccountSettings
{
    public function registration(): string
    {
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment()) {
            return 'closed';
        }

        $mode = self::value('RECALL_REGISTRATION_MODE', 'closed');
        if (!in_array($mode, ['closed', 'invite', 'public'], true)) {
            throw new \RuntimeException('RECALL_REGISTRATION_MODE must be closed, invite or public.');
        }

        return $mode;
    }

    public function recovery(): bool
    {
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment()) {
            return false;
        }

        return match (self::value('RECALL_RECOVERY_ENABLED', '0')) {
            '0' => false,
            '1' => true,
            default => throw new \RuntimeException('RECALL_RECOVERY_ENABLED must be 0 or 1.'),
        };
    }

    public function origin(): string
    {
        return self::value('RECALL_PUBLIC_ORIGIN');
    }

    public function mailDsn(): string
    {
        return self::value('RECALL_MAILER_DSN');
    }

    public function sender(): string
    {
        return self::value('RECALL_MAIL_FROM');
    }

    public function check(): void
    {
        $registration = $this->registration();
        $recovery = $this->recovery();
        if ('closed' === $registration && !$recovery && '' === self::value('RECALL_UPGRADE_EMAIL')) {
            return;
        }

        $parts = parse_url($this->origin());
        if (!filter_var($this->origin(), FILTER_VALIDATE_URL) || 'https' !== ($parts['scheme'] ?? null)
            || array_diff(array_keys($parts), ['scheme', 'host', 'port'])) {
            throw new \RuntimeException('Hosted account email requires an HTTPS RECALL_PUBLIC_ORIGIN without a path.');
        }
        if (!filter_var($this->sender(), FILTER_VALIDATE_EMAIL)
            || !preg_match('~\Asmtps?://~', $this->mailDsn())) {
            throw new \RuntimeException('Hosted account email requires RECALL_MAIL_FROM and an SMTP RECALL_MAILER_DSN.');
        }
        $this->transport();
    }

    public function mailer(): Mailer
    {
        return new Mailer($this->transport());
    }

    public function transport(): EsmtpTransport
    {
        try {
            $transport = Transport::fromDsn($this->mailDsn());
            if ($transport instanceof EsmtpTransport && $transport->getStream() instanceof SocketStream) {
                $stream = $transport->getStream();
                $options = $stream->getStreamOptions();
                if (false === ($options['ssl']['verify_peer'] ?? true) || false === ($options['ssl']['verify_peer_name'] ?? true)) {
                    throw new \RuntimeException();
                }
                $stream->setTimeout(15);
                $transport->setRequireTls(true);

                return $transport;
            }
        } catch (\Exception) {
        }

        throw new \RuntimeException('RECALL_MAILER_DSN must configure SMTP with TLS peer verification.');
    }

    #[AsEventListener(priority: 25)]
    public function gateAccountRoutes(RequestEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        if ((in_array($route, ['hosted_register', 'hosted_verify_email'], true) && 'closed' === $this->registration())
            || (in_array($route, ['hosted_forgot_password', 'hosted_reset_password'], true) && !$this->recovery())) {
            throw new NotFoundHttpException();
        }
    }

    private static function value(string $name, string $default = ''): string
    {
        $value = getenv($name, true);

        return false === $value ? $default : $value;
    }
}
