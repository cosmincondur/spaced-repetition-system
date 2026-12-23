<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;

#[AsDoctrineListener(event: Events::postLoad)]
final class TotpVault
{
    private readonly string $key;

    public function __construct(#[\SensitiveParameter] string $key)
    {
        if (!preg_match('/^[0-9a-f]{64}$/iD', $key)) {
            throw new \LogicException('TOTP_KEY must be 32 random bytes encoded in hex.');
        }
        $this->key = hex2bin($key);
    }

    public function encrypt(#[\SensitiveParameter] string $seed): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($seed, $nonce, $this->key));
    }

    public function postLoad(PostLoadEventArgs $event): void
    {
        $user = $event->getObject();
        if ($user instanceof User) {
            // Credential recovery must be able to replace a seed encrypted under a lost key.
            $user->setTotpLoader($this->unlock(...));
        }
    }

    private function unlock(#[\SensitiveParameter] string $ciphertext): TotpConfiguration
    {
        $bytes = base64_decode($ciphertext, true);
        $nonce = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $seed = sodium_crypto_secretbox_open(substr($bytes, strlen($nonce)), $nonce, $this->key);
        if (false === $seed) {
            throw new \LogicException('Unable to unlock the authenticator.');
        }

        return new TotpConfiguration($seed, 'sha1', 30, 6);
    }
}
