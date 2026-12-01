<?php

declare(strict_types=1);

namespace App\Securite;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

#[AsEventListener(priority: 1)]
final class MotDePasseAdministrateur
{
    public function __invoke(CheckPassportEvent $evenement): void
    {
        $passeport = $evenement->getPassport();

        if ($passeport->hasBadge(PasswordCredentials::class)
            && in_array('ROLE_ADMIN', $passeport->getUser()->getRoles(), true)) {
            throw new BadCredentialsException();
        }
    }
}
