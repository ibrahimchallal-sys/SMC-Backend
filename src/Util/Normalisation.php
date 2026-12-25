<?php

declare(strict_types=1);

namespace App\Util;

use App\Entity\Caution;
use App\Entity\Penalite;
use App\Entity\Reservation;
use App\Entity\Utilisateur;

/**
 * Normalisation des valeurs envoyées par les écrans React (libellés français,
 * codes compacts sans underscore, dates ISO avec heure, etc.) vers les codes
 * canoniques stockés en base.
 */
final class Normalisation
{
    private const ACCENTS = [
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'í' => 'i',
        'ô' => 'o', 'ö' => 'o', 'ó' => 'o',
        'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
        'ç' => 'c', 'ñ' => 'n', 'œ' => 'oe',
    ];

    public static function sansAccents(string $valeur): string
    {
        return strtr(mb_strtolower(trim($valeur)), self::ACCENTS);
    }

    public static function statutReservation(?string $valeur): ?string
    {
        $cle = str_replace([' ', '-'], '_', self::sansAccents((string) $valeur));

        return match ($cle) {
            'en_attente', 'enattente', 'attente' => Reservation::STATUT_EN_ATTENTE,
            'confirmee', 'confirme', 'confirmees' => Reservation::STATUT_CONFIRMEE,
            'en_cours', 'encours', 'en_location', 'location' => Reservation::STATUT_EN_COURS,
            'terminee', 'termine', 'terminees' => Reservation::STATUT_TERMINEE,
            'annulee', 'annule', 'refusee', 'refuse', 'refusees' => Reservation::STATUT_ANNULEE,
            default => null,
        };
    }

    public static function statutReservationCompact(string $statut): string
    {
        return match ($statut) {
            Reservation::STATUT_EN_ATTENTE => 'enattente',
            Reservation::STATUT_CONFIRMEE => 'confirmee',
            Reservation::STATUT_EN_COURS => 'encours',
            Reservation::STATUT_TERMINEE => 'terminee',
            Reservation::STATUT_ANNULEE => 'annulee',
            default => $statut,
        };
    }

    public static function statutReservationLabel(string $statut): string
    {
        return match ($statut) {
            Reservation::STATUT_EN_ATTENTE => 'En attente',
            Reservation::STATUT_CONFIRMEE => 'Confirmée',
            Reservation::STATUT_EN_COURS => 'En location',
            Reservation::STATUT_TERMINEE => 'Terminée',
            Reservation::STATUT_ANNULEE => 'Annulée',
            default => ucfirst($statut),
        };
    }

    public static function etatVehicule(?string $valeur): ?string
    {
        $cle = str_replace([' ', '-'], '_', self::sansAccents((string) $valeur));

        return match ($cle) {
            'disponible', 'dispo' => 'disponible',
            'loue', 'louee', 'en_location' => 'loue',
            'maintenance', 'en_maintenance' => 'maintenance',
            default => null,
        };
    }

    public static function etatVehiculeLabel(string $etat): string
    {
        return match (strtolower($etat)) {
            'disponible' => 'Disponible',
            'loue' => 'Loué',
            'maintenance' => 'Maintenance',
            default => ucfirst($etat),
        };
    }

    public static function role(?string $valeur): ?string
    {
        $cle = self::sansAccents((string) $valeur);

        return match ($cle) {
            'administrateur', 'admin', 'administrateurs' => Utilisateur::ROLE_ADMINISTRATEUR,
            'employe', 'employes', 'agent' => Utilisateur::ROLE_EMPLOYE,
            'client', 'clients' => Utilisateur::ROLE_CLIENT,
            default => null,
        };
    }

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            Utilisateur::ROLE_ADMINISTRATEUR => 'Administrateur',
            Utilisateur::ROLE_EMPLOYE => 'Employé',
            default => 'Client',
        };
    }

    public static function statutCaution(?string $valeur): ?string
    {
        $cle = str_replace([' ', '-'], '_', self::sansAccents((string) $valeur));

        return match ($cle) {
            'encaissee', 'encaisse', 'encaissement', 'payee' => Caution::STATUT_ENCAISSEE,
            'en_attente', 'attente' => Caution::STATUT_EN_ATTENTE,
            'restituee', 'restitue', 'rendue' => Caution::STATUT_RESTITUEE,
            'retenue', 'retenu' => Caution::STATUT_RETENUE,
            default => null,
        };
    }

    public static function statutCautionLabel(string $statut): string
    {
        return match ($statut) {
            Caution::STATUT_ENCAISSEE => 'Encaissée',
            Caution::STATUT_RESTITUEE => 'Restituée',
            Caution::STATUT_RETENUE => 'Retenue',
            default => 'En attente',
        };
    }

    public static function statutPenalite(?string $valeur): ?string
    {
        $cle = str_replace([' ', '-'], '_', self::sansAccents((string) $valeur));

        return match ($cle) {
            'payee', 'paye', 'reglee', 'regle' => Penalite::STATUT_PAYEE,
            'a_payer', 'apayer', 'impayee', 'non_payee', 'attente' => Penalite::STATUT_A_PAYER,
            default => null,
        };
    }

    public static function statutPenaliteLabel(string $statut): string
    {
        return $statut === Penalite::STATUT_PAYEE ? 'Payée' : 'À payer';
    }

    public static function carburant(?string $valeur): ?string
    {
        $cle = self::sansAccents((string) $valeur);

        return match ($cle) {
            'diesel', 'gasoil' => 'diesel',
            'essence', 'essence_sans_plomb' => 'essence',
            'hybride', 'hybrid' => 'hybride',
            'electrique', 'electrique_', 'electric' => 'electrique',
            'gpl' => 'gpl',
            default => null,
        };
    }

    public static function boite(?string $valeur): ?string
    {
        $cle = self::sansAccents((string) $valeur);

        return match ($cle) {
            'manuelle', 'manuel', 'man' => 'manuel',
            'automatique', 'auto', 'automatique_' => 'auto',
            default => null,
        };
    }

    public static function date(?string $valeur): ?\DateTimeImmutable
    {
        $valeur = trim((string) $valeur);
        if ($valeur === '') {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $valeur, $m)) {
            $candidate = sprintf('%s-%s-%s', $m[1], $m[2], $m[3]);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $candidate);

            return $date !== false && $date->format('Y-m-d') === $candidate ? $date : null;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function listeTextes(mixed $valeur): array
    {
        if (is_string($valeur)) {
            $valeur = preg_split('/\s*,\s*/', $valeur) ?: [];
        }
        if (!is_array($valeur)) {
            return [];
        }

        $resultat = [];
        foreach ($valeur as $item) {
            if (is_scalar($item)) {
                $texte = trim((string) $item);
                if ($texte !== '' && !in_array($texte, $resultat, true)) {
                    $resultat[] = $texte;
                }
            }
        }

        return $resultat;
    }
}
