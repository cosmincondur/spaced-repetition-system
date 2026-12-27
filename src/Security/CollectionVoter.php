<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** @extends Voter<string, array{account_id: string}> */
final class CollectionVoter extends Voter
{
    public const READ = 'collection.read';
    public const EDIT = 'collection.edit';
    public const MOVE = 'collection.move';
    public const DELETE = 'collection.delete';
    public const REVIEW = 'collection.review';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::READ, self::EDIT, self::MOVE, self::DELETE, self::REVIEW], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof User && is_array($subject) && ($subject['account_id'] ?? null) === $user->getId();
    }
}
