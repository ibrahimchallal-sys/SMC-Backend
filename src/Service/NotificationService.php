<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Notification;
use App\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;

class NotificationService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function envoyer(Utilisateur $utilisateur, string $message): Notification
    {
        $notification = (new Notification())
            ->setUtilisateur($utilisateur)
            ->setMessage($message)
            ->setLue(false)
            ->setDateEnvoi(new \DateTimeImmutable());

        $this->entityManager->persist($notification);

        return $notification;
    }
}
