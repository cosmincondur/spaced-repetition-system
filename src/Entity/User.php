<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface, BackupCodeInterface
{
    #[ORM\Id, ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(unique: true)]
    private string $email;

    #[ORM\Column]
    private string $password;

    #[ORM\Column]
    private string $encryptedSeed;

    #[ORM\Column(options: ['default' => true])]
    private bool $isOwner;

    #[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    #[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
    private ?\DateTimeImmutable $disabledAt = null;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $sessionVersion = 0;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $backupCodes = [];

    /** @var (\Closure(string): TotpConfiguration)|null */
    private ?\Closure $unlock = null;

    public function __construct(string $id, string $email, bool $isOwner = true)
    {
        $this->id = $id;
        $this->email = $email;
        $this->isOwner = $isOwner;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function changePassword(string $hash): void
    {
        $this->password = $hash;
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return $this->isOwner || '' !== $this->encryptedSeed;
    }

    public function isOwner(): bool
    {
        return $this->isOwner;
    }

    public function canUseHostedAccount(): bool
    {
        return !$this->isOwner && null !== $this->emailVerifiedAt && null === $this->disabledAt;
    }

    public function getSessionVersion(): int
    {
        return $this->sessionVersion;
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->email;
    }

    public function getTotpAuthenticationConfiguration(): ?TotpConfiguration
    {
        return $this->unlock && $this->isTotpAuthenticationEnabled() ? ($this->unlock)($this->encryptedSeed) : null;
    }

    /** @param \Closure(string): TotpConfiguration $unlock */
    public function setTotpLoader(\Closure $unlock): void
    {
        $this->unlock = $unlock;
    }

    public function enroll(string $ciphertext, array $codes): void
    {
        $this->encryptedSeed = $ciphertext;
        $this->backupCodes = array_map(static fn (string $code) => hash('sha256', $code), $codes);
    }

    public function isBackupCode(string $code): bool
    {
        return in_array(hash('sha256', $code), $this->backupCodes, true);
    }

    public function invalidateBackupCode(string $code): void
    {
        $this->backupCodes = array_values(array_diff($this->backupCodes, [hash('sha256', $code)]));
    }

    public function __serialize(): array
    {
        // Symfony refreshes the user from Doctrine and recognizes this password fingerprint.
        // Never put the TOTP configuration, recovery hashes or password hash in session storage.
        return [
            'id' => $this->id, 'email' => $this->email, 'password' => hash('crc32c', $this->password),
            'sessionVersion' => $this->sessionVersion,
        ];
    }
}
