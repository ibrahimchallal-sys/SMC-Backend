<?php

namespace App\Controller\Api;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api', name: 'api_auth_')]
class AuthController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UtilisateurRepository $utilisateurRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    /**
     * Création d'un compte client (rôle toujours `client`).
     * Body JSON : { nom, email, password, telephone? }
     */
    #[Route('/register', name: 'register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        $nom = trim((string) ($data['nom'] ?? ''));
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $telephone = trim((string) ($data['telephone'] ?? ''));
        $password = (string) ($data['password'] ?? '');

        $erreurs = [];
        if (mb_strlen($nom) < 3) {
            $erreurs['nom'] = 'Le nom complet doit contenir au moins 3 caractères.';
        } elseif (mb_strlen($nom) > 100) {
            $erreurs['nom'] = 'Le nom complet ne doit pas dépasser 100 caractères.';
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            $erreurs['email'] = 'Saisissez une adresse e-mail valide.';
        }

        if (mb_strlen($telephone) > 20) {
            $erreurs['telephone'] = 'Le numéro de téléphone ne doit pas dépasser 20 caractères.';
        }

        if (strlen($password) < 8) {
            $erreurs['password'] = 'Le mot de passe doit contenir au moins 8 caractères.';
        } elseif (strlen($password) > 4096) {
            $erreurs['password'] = 'Le mot de passe est trop long.';
        }

        if ($erreurs !== []) {
            return $this->json(
                ['error' => 'Données invalides.', 'errors' => $erreurs],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($this->utilisateurRepository->findOneBy(['email' => $email]) !== null) {
            return $this->json(
                [
                    'error' => 'Un compte existe déjà avec cette adresse e-mail.',
                    'errors' => ['email' => 'Cette adresse e-mail est déjà utilisée.'],
                ],
                Response::HTTP_CONFLICT,
            );
        }

        $utilisateur = (new Utilisateur())
            ->setNom($nom)
            ->setEmail($email)
            ->setTelephone($telephone !== '' ? $telephone : null)
            ->setRole(Utilisateur::ROLE_CLIENT)
            ->setCreatedAt(new \DateTimeImmutable());

        $utilisateur->setMotDePasseHash($this->passwordHasher->hashPassword($utilisateur, $password));

        try {
            $this->entityManager->persist($utilisateur);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            return $this->json(
                [
                    'error' => 'Un compte existe déjà avec cette adresse e-mail.',
                    'errors' => ['email' => 'Cette adresse e-mail est déjà utilisée.'],
                ],
                Response::HTTP_CONFLICT,
            );
        }

        return $this->json(
            [
                'message' => 'Compte créé avec succès.',
                'utilisateur' => $this->serialiserUtilisateur($utilisateur),
            ],
            Response::HTTP_CREATED,
        );
    }

    /**
     * Intercepté par le firewall `api_login` (json_login) + Lexik JWT.
     * Cette méthode n'est atteinte que si la requête n'a pas été traitée par l'authentificateur.
     */
    #[Route('/login', name: 'login', methods: ['POST'])]
    public function login(): JsonResponse
    {
        return $this->json(['error' => 'E-mail ou mot de passe incorrect.'], Response::HTTP_UNAUTHORIZED);
    }

    /**
     * Utilisateur connecté (JWT Bearer valide requis).
     */
    #[Route('/me', name: 'me', methods: ['GET'])]
    public function me(#[CurrentUser] ?Utilisateur $utilisateur): JsonResponse
    {
        if (!$utilisateur instanceof Utilisateur) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json(['utilisateur' => $this->serialiserUtilisateur($utilisateur)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialiserUtilisateur(Utilisateur $utilisateur): array
    {
        return [
            'id' => $utilisateur->getId()?->toRfc4122(),
            'nom' => $utilisateur->getNom(),
            'email' => $utilisateur->getEmail(),
            'telephone' => $utilisateur->getTelephone(),
            'role' => $utilisateur->getRole(),
            'roles' => $utilisateur->getRoles(),
            'created_at' => $utilisateur->getCreatedAt()?->format(\DATE_ATOM),
        ];
    }
}
