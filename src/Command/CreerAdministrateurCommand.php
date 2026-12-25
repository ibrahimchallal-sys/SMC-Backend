<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:creer-administrateur',
    description: 'Crée un compte administrateur (ou promeut/réactive un compte existant).',
)]
final class CreerAdministrateurCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UtilisateurRepository $utilisateurRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Adresse e-mail du compte administrateur')
            ->addArgument('password', InputArgument::REQUIRED, 'Mot de passe (8 caractères minimum)')
            ->addArgument('nom', InputArgument::OPTIONAL, 'Nom complet', 'Administrateur');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $email = mb_strtolower(trim((string) $input->getArgument('email')));
        $password = (string) $input->getArgument('password');
        $nom = trim((string) $input->getArgument('nom'));

        if (!filter_var($email, \FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            $io->error('Adresse e-mail invalide.');

            return Command::INVALID;
        }
        if (strlen($password) < 8) {
            $io->error('Le mot de passe doit contenir au moins 8 caractères.');

            return Command::INVALID;
        }
        if (mb_strlen($nom) < 2) {
            $io->error('Le nom complet est obligatoire.');

            return Command::INVALID;
        }

        $utilisateur = $this->utilisateurRepository->findOneBy(['email' => $email]);
        $cree = false;
        if (!$utilisateur instanceof Utilisateur) {
            $utilisateur = (new Utilisateur())
                ->setEmail($email)
                ->setNom($nom)
                ->setRole(Utilisateur::ROLE_ADMINISTRATEUR)
                ->setActif(true)
                ->setCreatedAt(new \DateTimeImmutable());
            $this->entityManager->persist($utilisateur);
            $cree = true;
        }

        $utilisateur
            ->setNom($cree ? $nom : ($utilisateur->getNom() !== '' ? $utilisateur->getNom() : $nom))
            ->setRole(Utilisateur::ROLE_ADMINISTRATEUR)
            ->setActif(true)
            ->setMotDePasseHash($this->passwordHasher->hashPassword($utilisateur, $password));

        $this->entityManager->flush();

        $io->success(sprintf(
            $cree ? 'Compte administrateur créé : %s' : 'Compte existant promu administrateur (mot de passe mis à jour) : %s',
            $email,
        ));

        return Command::SUCCESS;
    }
}
