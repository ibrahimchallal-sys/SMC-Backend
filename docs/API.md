# AutoLoc (SMC CAR) Backend API Documentation for Frontend Developers

> **Project handoff & remaining work:** [`../../PROGRESS.md`](../../PROGRESS.md)  
> This file is the complete request/response reference for every backend route (62 routes).

**Base URL (dev):** `http://127.0.0.1:8012` (or `http://127.0.0.1:8000` with `symfony server:start`)  
**Base URL (prod):** set to your deployed Symfony origin  
**API prefix:** `/api` (not versioned)  
**Content-Type:** `application/json` for all request bodies and responses

### Critical updates & frontend gotchas

1. **No `{ success, data }` envelope.** Routes return the payload directly (array or object). Errors are `{ "error": "..." }` or, for field validation, `{ "error": "...", "errors": { "field": "..." } }`.
2. **Login returns `{ "token": "..." }`** (Lexik JWT). Send `Authorization: Bearer <token>` on protected routes.
3. **Client routes include the client UUID in the URL** (`/api/client/{id}/...`). `{id}` **must equal the JWT user's id**, otherwise **403**. Identity always comes from the token.
4. **Two vehicle contracts:**
   - Public/client (`Vehicule`): `etat`, `type_carburant`, `boite_vitesse` are **codes** (`disponible`, `diesel`, `manuel`); labels are in `*_libelle`.
   - Admin/employee (`VehiculeGestion`): `etat`, `type_carburant`, `boite_vitesse` are **French labels** (`Disponible`, `Diesel`, `Manuel`), codes are in `etat_code`, `type_carburant_code`, `boite_vitesse_code`; aliases `nom`, `plaque`, `km`, `vidange`, `tech` are also returned.
5. **Two reservation contracts:**
   - Client: `statut` is canonical (`en_attente`, `confirmee`, `en_cours`, `terminee`, `annulee`).
   - Admin/employee: `statut` is compact (`enattente`, `confirmee`, `encours`, `terminee`, `annulee`), canonical value is in `statut_code`; aliases `debut`/`fin`, `vehiculeId`, `frais` are included.
6. **User role naming:** `UtilisateurAuth` (`/api/login` token payload, `/api/me`, client dashboard) uses canonical `role` (`client` | `employe` | `administrateur`) and `roles` (`ROLE_*`). Management objects (`UtilisateurGestion`) use label `role` (`Client`, `Employé`, `Administrateur`) plus canonical `role_code`.
7. **Cautions and penalties are 1:1 with reservations.** Creation accepts either `reservation_id` (UUID) or `dossier` (`R-XXXXXXXX`). The `/statut` action routes require the **exact key `statut`** (not only `statut_code`).
8. **Penalty amount is never sent by the client.** Server computes `jours_retard × prix_jour × taux` (default rate from settings, `1.50`).
9. **Client can modify/cancel only before start:** status must be `en_attente` or `confirmee` **and** `date_debut > today` (strictly; a reservation starting today can no longer be modified/cancelled by the client → 409).
10. **Overlap protection:** active statuses (`en_attente`, `confirmee`, `en_cours`) cannot overlap for the same vehicle. Enforced with a transaction + `SELECT ... FOR UPDATE` + DB exclusion constraint; conflicts return **409**.
11. **Dates:** requests accept `YYYY-MM-DD` or ISO datetime starting with `YYYY-MM-DD`; responses use `YYYY-MM-DD` for business dates and ISO-8601 (`created_at`, `date_envoi`).
12. **No pagination:** list endpoints currently return full arrays (no `page`/`limit` except public vehicle search `limit` 1–100).
13. **Admin bootstrap:** registration always creates a `client`. Create an admin from CLI:
    ```bash
    cd backend
    php bin/console app:creer-administrateur admin@smc.tn "MotDePasse123" "Admin SMC"
    ```
14. **Inactive accounts are blocked** on login and on every authenticated request.
15. **No file upload routes.** Images are stored as URLs (`image_url` string).

---

## Table of Contents

1. [Authentication](#1-authentication)
2. [Public Vehicles](#2-public-vehicles)
3. [Client Space](#3-client-space)
4. [Employee Space](#4-employee-space)
5. [Admin Space](#5-admin-space)
6. [Shared Response Objects](#6-shared-response-objects)
7. [Response Formats & Error Handling](#7-response-formats--error-handling)
8. [Business Rules & Status Flows](#8-business-rules--status-flows)
9. [Quick Route Index](#9-quick-route-index)
10. [Frontend Integration Notes](#10-frontend-integration-notes)

---

## 1. Authentication

### Register User
**POST** `/api/register`

**Auth:** Public. Always creates a `client` account (`actif = true`).

**Request Body:**
```json
{
  "nom": "Youssef El Amrani",
  "email": "youssef@example.com",
  "password": "Secret123",
  "telephone": "+212600112233"
}
```

| Field | Required | Rules |
|---|---|---|
| `nom` | yes | 3–100 characters |
| `email` | yes | valid email, ≤ 180 chars, unique (stored lowercase) |
| `password` | yes | 8–4096 characters |
| `telephone` | no | ≤ 20 characters |

**Response (201):**
```json
{
  "message": "Compte créé avec succès.",
  "utilisateur": {
    "id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
    "nom": "Youssef El Amrani",
    "email": "youssef@example.com",
    "telephone": "+212600112233",
    "role": "client",
    "roles": ["ROLE_CLIENT"],
    "actif": true,
    "created_at": "2026-12-22T10:00:00+00:00"
  }
}
```

**Errors:**
- `400` `{ "error": "Corps de requête JSON invalide." }`
- `409` `{ "error": "Un compte existe déjà avec cette adresse e-mail.", "errors": { "email": "Cette adresse e-mail est déjà utilisée." } }`
- `422`:
```json
{
  "error": "Données invalides.",
  "errors": {
    "nom": "Le nom complet doit contenir au moins 3 caractères.",
    "email": "Saisissez une adresse e-mail valide.",
    "password": "Le mot de passe doit contenir au moins 8 caractères."
  }
}
```

---

### Login
**POST** `/api/login`

**Auth:** Public. Handled by `json_login` + Lexik JWT. Inactive accounts are rejected.

**Request Body:**
```json
{
  "email": "youssef@example.com",
  "password": "Secret123"
}
```

**Response (200):**
```json
{
  "token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9..."
}
```

**Errors:**
- `401` invalid credentials (Lexik failure payload, e.g. `{ "code": 401, "message": "Invalid credentials." }`)
- `401` / `403` account deactivated

**Note:** Store the token and send it as `Authorization: Bearer <token>` on every protected call.

---

### Get Current User
**GET** `/api/me`

**Headers:** `Authorization: Bearer <token>`

**Response (200):**
```json
{
  "utilisateur": {
    "id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
    "nom": "Youssef El Amrani",
    "email": "youssef@example.com",
    "telephone": "+212600112233",
    "role": "client",
    "roles": ["ROLE_CLIENT"],
    "actif": true,
    "created_at": "2026-12-22T10:00:00+00:00"
  }
}
```

**Errors:**
- `401` missing/invalid token or `{ "error": "Authentification requise." }`

**Role values used for redirects:** `"client"`, `"employe"`, `"administrateur"`. Role hierarchy: admin inherits employee inherits client.

---

## 2. Public Vehicles

Both routes are public (no token required).

### Search / List Vehicles
**GET** `/api/vehicules`

**Query Parameters (all optional):**

| Param | Type | Description |
|---|---|---|
| `q` | string | Free-text search across model, plate, brand, category name/description, type, fuel/gearbox labels, description |
| `marque` | string | Brand UUID **or** exact brand name (case-insensitive) |
| `categorie` | string | Category UUID **or** exact name/description (case-insensitive) |
| `carburant` | string | Fuel code or label (`diesel`, `essence`, `hybride`, `electrique`, `gpl`, `Diesel`, …) |
| `boite` | string | Gearbox code or label (`manuel`, `auto`, `Manuelle`, `Automatique`) |
| `etat` | string | Vehicle state code: `disponible`, `loue`, `maintenance` |
| `tri` | string | `defaut` (default: plate/model), `prix-asc`, `prix-desc`, `km` |
| `limit` | integer | Clamped to 1–100 |
| `debut` + `fin` | `YYYY-MM-DD` | Availability window. Both required together; `fin > debut`. Excludes vehicles with an overlapping active reservation (`en_attente`, `confirmee`, `en_cours`). |

**Example:** `GET /api/vehicules?q=clio&carburant=diesel&debut=2026-12-25&fin=2026-12-28&tri=prix-asc&limit=20`

**Response (200):**
```json
[
  {
    "id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "matricule": "12345-A-6",
    "modele": "Clio 5",
    "prix_jour": 350.0,
    "caution": 3000.0,
    "etat": "disponible",
    "image_url": "https://example.com/clio.jpg",
    "description": "Citadine économique, 5 places.",
    "marque_id": "b2c3d4e5-2222-4bbb-8ccc-1234567890ab",
    "marque": "Renault",
    "categorie_id": "c3d4e5f6-3333-4ccc-8ddd-1234567890ab",
    "categorie": "Citadine",
    "created_at": "2026-12-20T09:00:00+00:00",
    "kilometrage": 45000,
    "type_carburant": "diesel",
    "type_carburant_id": "d4e5f6a7-4444-4ddd-8eee-1234567890ab",
    "type_carburant_libelle": "Diesel",
    "boite_vitesse": "manuel",
    "boite_vitesse_id": "e5f6a7b8-5555-4eee-8fff-1234567890ab",
    "boite_vitesse_libelle": "Manuel",
    "type_voiture": "Berline"
  }
]
```

**Errors:**
- `400` only one of `debut`/`fin` provided → `{ "error": "Les paramètres debut et fin doivent être fournis ensemble." }`
- `400` invalid date format → `{ "error": "Les dates debut et fin doivent être au format YYYY-MM-DD." }`
- `400` `fin <= debut` → `{ "error": "La date de fin doit être postérieure à la date de début." }`

**Note:** Without filters this returns all vehicles (including `loue`/`maintenance`); filter `etat=disponible` if you only want bookable cars.

---

### Get Vehicle by ID
**GET** `/api/vehicules/{id}`

**Response (200):** one `Vehicule` object (same shape as an item above).

**Errors:**
- `404` `{ "error": "Véhicule introuvable." }` (invalid UUID or unknown id)

---

## 3. Client Space

Prefix: `/api/client/{id}` where `{id}` is the authenticated client's UUID.

**Authorization:** `ROLE_CLIENT` (or higher role, but `{id}` must still match the JWT user id).

If `{id}` does not match the JWT user:
```json
{ "error": "Accès refusé : vous ne pouvez consulter que votre propre espace client." }
```
→ **403**. Missing token → **401** `{ "error": "Authentification requise." }`.

---

### Get Client Dashboard
**GET** `/api/client/{id}/dashboard`

**Headers:** `Authorization: Bearer <token>`

**Response (200):**
```json
{
  "utilisateur": {
    "id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
    "nom": "Youssef El Amrani",
    "email": "youssef@example.com",
    "telephone": "+212600112233",
    "role": "client",
    "roles": ["ROLE_CLIENT"],
    "actif": true,
    "created_at": "2026-12-22T10:00:00+00:00"
  },
  "taux_penalite": 1.5,
  "aujourd_hui": "2026-12-22",
  "reservations": [
    {
      "id": "11111111-aaaa-4bbb-8ccc-222222222222",
      "dossier": "R-11111111",
      "date_debut": "2026-12-25",
      "date_fin_prevue": "2026-12-28",
      "date_retour": null,
      "statut": "en_attente",
      "statut_compact": "enattente",
      "statut_label": "En attente",
      "prix_jour": 350.0,
      "montant": 1050.0,
      "nombre_jours": 3,
      "frais_supplementaires": 0.0,
      "lieu": "Casablanca Centre",
      "options": ["GPS"],
      "note": null,
      "motif_refus": null,
      "created_at": "2026-12-22T10:00:00+00:00",
      "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
      "vehicule": {
        "id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
        "matricule": "12345-A-6",
        "modele": "Clio 5",
        "prix_jour": 350.0,
        "caution": 3000.0,
        "etat": "disponible",
        "image_url": "https://example.com/clio.jpg",
        "description": "Citadine économique, 5 places.",
        "marque_id": "b2c3d4e5-2222-4bbb-8ccc-1234567890ab",
        "marque": "Renault",
        "categorie_id": "c3d4e5f6-3333-4ccc-8ddd-1234567890ab",
        "categorie": "Citadine",
        "created_at": "2026-12-20T09:00:00+00:00",
        "kilometrage": 45000,
        "type_carburant": "diesel",
        "type_carburant_id": "d4e5f6a7-4444-4ddd-8eee-1234567890ab",
        "type_carburant_libelle": "Diesel",
        "boite_vitesse": "manuel",
        "boite_vitesse_id": "e5f6a7b8-5555-4eee-8fff-1234567890ab",
        "boite_vitesse_libelle": "Manuel",
        "type_voiture": "Berline"
      },
      "penalite": null,
      "caution": null
    }
  ],
  "notifications": [
    {
      "id": "22222222-bbbb-4ccc-8ddd-333333333333",
      "message": "Votre réservation pour Clio 5 du 25/12/2026 au 28/12/2026 est en attente de confirmation.",
      "lue": false,
      "date_envoi": "2026-12-22T10:00:00+00:00"
    }
  ],
  "vehicules": [
    {
      "id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
      "matricule": "12345-A-6",
      "modele": "Clio 5",
      "prix_jour": 350.0,
      "caution": 3000.0,
      "etat": "disponible",
      "image_url": "https://example.com/clio.jpg",
      "description": "Citadine économique, 5 places.",
      "marque_id": "b2c3d4e5-2222-4bbb-8ccc-1234567890ab",
      "marque": "Renault",
      "categorie_id": "c3d4e5f6-3333-4ccc-8ddd-1234567890ab",
      "categorie": "Citadine",
      "created_at": "2026-12-20T09:00:00+00:00",
      "kilometrage": 45000,
      "type_carburant": "diesel",
      "type_carburant_id": "d4e5f6a7-4444-4ddd-8eee-1234567890ab",
      "type_carburant_libelle": "Diesel",
      "boite_vitesse": "manuel",
      "boite_vitesse_id": "e5f6a7b8-5555-4eee-8fff-1234567890ab",
      "boite_vitesse_libelle": "Manuel",
      "type_voiture": "Berline"
    }
  ],
  "kpis": {
    "en_cours": 0,
    "a_venir": 1,
    "total_depense": 0.0,
    "points_fidelite": 0,
    "non_lues": 1
  }
}
```

**Notes:**
- `vehicules` only contains vehicles with state `disponible`.
- `reservations` includes all client reservations with vehicle/penalty/caution loaded.
- Penalty examples:
  - For an `en_cours` reservation past its due date with no persisted penalty yet, `penalite` is an **estimated** object: `{ "jours_retard": 2, "retard": 2, "montant": 1050, "taux": 1.5, "estimee": true, "statut": "À payer", "statut_code": "a_payer", "date": "2026-12-22" }`.
  - A persisted penalty has the same keys plus `id` and `"estimee": false`.
  - `caution` when present: `{ "id": "uuid", "montant": 3000, "statut": "Encaissée", "statut_code": "encaissee", "note": null }`.
- `total_depense` = sum of `montant` for `en_cours` + `terminee` reservations + penalties of `terminee` reservations.
- `points_fidelite = floor(total_depense / 10)`.
- `a_venir` counts `en_attente`/`confirmee` reservations with `date_debut >= aujourd_hui`.
- `non_lues` counts notifications with `lue === false`.

---

### Create Reservation
**POST** `/api/client/{id}/reservations`

**Headers:** `Authorization: Bearer <token>`

**Request Body:**
```json
{
  "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
  "date_debut": "2026-12-25",
  "date_fin_prevue": "2026-12-28",
  "lieu": "Casablanca Centre",
  "options": ["GPS", "Siège bébé"]
}
```

| Field | Required | Rules |
|---|---|---|
| `vehicule_id` | yes | valid UUID of an existing vehicle with state `disponible` |
| `date_debut` | yes | `YYYY-MM-DD` or ISO datetime prefix; must be ≥ today |
| `date_fin_prevue` | yes | strictly after `date_debut` |
| `lieu` | no | free text (stored `null` when empty) |
| `options` | no | string array or comma-separated string; trimmed, deduplicated |

**Response (201):**
```json
{
  "message": "Réservation créée. Elle est en attente de confirmation.",
  "reservation": {
    "id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "dossier": "R-11111111",
    "date_debut": "2026-12-25",
    "date_fin_prevue": "2026-12-28",
    "date_retour": null,
    "statut": "en_attente",
    "statut_compact": "enattente",
    "statut_label": "En attente",
    "prix_jour": 350.0,
    "montant": 1050.0,
    "nombre_jours": 3,
    "frais_supplementaires": 0.0,
    "lieu": "Casablanca Centre",
    "options": ["GPS", "Siège bébé"],
    "note": null,
    "motif_refus": null,
    "created_at": "2026-12-22T10:00:00+00:00",
    "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "vehicule": { "...": "full Vehicule object" },
    "penalite": null,
    "caution": null
  }
}
```

**Errors:**
- `400` invalid JSON
- `422`:
```json
{
  "error": "Données invalides.",
  "errors": {
    "vehicule_id": "Véhicule invalide.",
    "date_debut": "La date de début ne peut pas être dans le passé.",
    "date_fin_prevue": "La date de fin doit être postérieure à la date de début."
  }
}
```
- `404` `{ "error": "Véhicule introuvable." }`
- `409` `{ "error": "Ce véhicule n’est pas disponible à la réservation." }`
- `409` `{ "error": "Ce véhicule est déjà réservé sur cette période." }`

**Side effects:** `prix_jour` copied from vehicle; `montant` computed by PostgreSQL; in-app notification sent to the client.

---

### Modify Reservation Dates
**PATCH** `/api/client/{id}/reservations/{reservationId}`

**Headers:** `Authorization: Bearer <token>`

Allowed only for the client's own reservation, status `en_attente` or `confirmee`, with `date_debut > today`. Overlap re-check excludes the reservation itself.

**Request Body:**
```json
{
  "date_debut": "2026-12-26",
  "date_fin_prevue": "2026-12-29"
}
```

**Response (200):**
```json
{
  "message": "Réservation modifiée.",
  "reservation": { "...": "ReservationClient with updated dates and amounts" }
}
```

**Errors:**
- `400` invalid JSON
- `422` same field validation as create
- `404` `{ "error": "Réservation introuvable." }`
- `409` `{ "error": "Seules les réservations en attente ou confirmées peuvent être modifiées." }`
- `409` `{ "error": "Une réservation ne peut être modifiée qu’avant sa date de début." }`
- `409` `{ "error": "Ce véhicule est déjà réservé sur cette période." }`

**Side effects:** sends a "réservation modifiée" notification; `montant` recalculated by the DB.

---

### Cancel Reservation
**POST** `/api/client/{id}/reservations/{reservationId}/annuler`

**Headers:** `Authorization: Bearer <token>`  
**Body:** none

Allowed only for the client's own reservation, status `en_attente` or `confirmee`, with `date_debut > today`.

**Response (200):**
```json
{
  "message": "Réservation annulée.",
  "reservation": {
    "id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "dossier": "R-11111111",
    "statut": "annulee",
    "statut_compact": "annulee",
    "statut_label": "Annulée",
    "...": "full ReservationClient object"
  }
}
```

**Errors:**
- `404` `{ "error": "Réservation introuvable." }`
- `409` `{ "error": "Cette réservation ne peut plus être annulée." }`
- `409` `{ "error": "Une réservation ne peut être annulée qu’avant sa date de début." }`

**Side effects:** status set to `annulee`; notification sent.

---

### Mark My Notifications as Read
**POST** `/api/client/{id}/notifications/lire`

**Headers:** `Authorization: Bearer <token>`  
**Body:** none

**Response (200):**
```json
{
  "message": "Notifications marquées comme lues.",
  "mises_a_jour": 2
}
```

---

## 4. Employee Space

Prefix: `/api/employe`  
**Authorization:** `ROLE_EMPLOYE` or `ROLE_ADMIN` (a `client` token gets **403**).

---

### Get Employee Dashboard
**GET** `/api/employe/dashboard`

**Response (200):**
```json
{
  "aujourd_hui": "2026-12-22",
  "reservations": [
    {
      "id": "11111111-aaaa-4bbb-8ccc-222222222222",
      "dossier": "R-11111111",
      "client": "Youssef El Amrani",
      "client_id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
      "client_email": "youssef@example.com",
      "tel": "+212600112233",
      "telephone": "+212600112233",
      "vehicule": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
      "vehiculeId": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
      "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
      "vehicule_modele": "Clio 5",
      "vehicule_matricule": "12345-A-6",
      "vehicule_plaque": "12345-A-6",
      "vehicule_details": { "...": "full Vehicule object" },
      "debut": "2026-12-22",
      "fin": "2026-12-24",
      "date_debut": "2026-12-22",
      "date_fin_prevue": "2026-12-24",
      "date_retour": null,
      "options": ["GPS"],
      "montant": 700.0,
      "prix_jour": 350.0,
      "nombre_jours": 2,
      "statut": "confirmee",
      "statut_code": "confirmee",
      "statut_label": "Confirmée",
      "lieu": "Aéroport",
      "motif": null,
      "motif_refus": null,
      "note": null,
      "depart": null,
      "retour": null,
      "frais": 0.0,
      "frais_supplementaires": 0.0,
      "penalite": null,
      "caution": null,
      "created_at": "2026-12-20T10:00:00+00:00"
    }
  ],
  "vehicules": [
    {
      "id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
      "modele": "Clio 5",
      "matricule": "12345-A-6",
      "nom": "Clio 5",
      "plaque": "12345-A-6",
      "marque_id": "b2c3d4e5-2222-4bbb-8ccc-1234567890ab",
      "marque": "Renault",
      "categorie_id": "c3d4e5f6-3333-4ccc-8ddd-1234567890ab",
      "categorie": "Citadine",
      "prix_jour": 350.0,
      "caution": 3000.0,
      "etat": "Loué",
      "etat_code": "loue",
      "kilometrage": 45200,
      "km": 45200,
      "type_carburant": "Diesel",
      "type_carburant_code": "diesel",
      "type_carburant_id": "d4e5f6a7-4444-4ddd-8eee-1234567890ab",
      "type_carburant_libelle": "Diesel",
      "boite_vitesse": "Manuel",
      "boite_vitesse_code": "manuel",
      "boite_vitesse_id": "e5f6a7b8-5555-4eee-8fff-1234567890ab",
      "boite_vitesse_libelle": "Manuel",
      "type_voiture": "Berline",
      "image_url": "https://example.com/clio.jpg",
      "description": "Citadine économique, 5 places.",
      "created_at": "2026-12-20T09:00:00+00:00",
      "prochaine_vidange": 55000,
      "vidange": 55000,
      "besoins_techniques": [],
      "tech": [],
      "alertes": [],
      "locations": 4
    }
  ],
  "clients": [
    {
      "id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
      "nom": "Youssef El Amrani",
      "email": "youssef@example.com",
      "tel": "+212600112233",
      "telephone": "+212600112233",
      "role": "Client",
      "role_code": "client",
      "statut": "Actif",
      "actif": true,
      "cree": "2026-12-20",
      "created_at": "2026-12-20T09:00:00+00:00",
      "roles": ["ROLE_CLIENT"]
    }
  ],
  "alertes": [
    {
      "vehicule_id": "c1c2c3c4-1111-4aaa-8bbb-1234567890ab",
      "vehicule": "Duster",
      "plaque": "54321-B-6",
      "alertes": [
        { "type": "vidange", "texte": "Vidange à prévoir : dans 400 km" },
        { "type": "tech", "texte": "Plaquettes à vérifier" }
      ]
    }
  ],
  "kpis": {
    "a_confirmer": 2,
    "sorties_aujourdhui": 1,
    "departs_a_enregistrer": 1,
    "retours_aujourdhui": 0,
    "retours_a_enregistrer": 0,
    "alertes_entretien": 1
  }
}
```

**KPI definitions:**
- `a_confirmer`: status `en_attente`
- `sorties_aujourdhui`: `date_debut = today` and status `confirmee` / `en_cours` / `terminee`
- `departs_a_enregistrer`: `date_debut = today` and status `confirmee`
- `retours_aujourdhui`: `date_fin_prevue = today` and status `en_cours` / `terminee`
- `retours_a_enregistrer`: `date_fin_prevue = today` and status `en_cours`
- `alertes_entretien`: number of vehicles with at least one alert (same entries as `alertes`)

---

### List All Reservations (Employee)
**GET** `/api/employe/reservations`

**Response (200):** array of `ReservationGestion` objects (same shape as `reservations[]` above).

---

### List All Vehicles (Employee)
**GET** `/api/employe/vehicules`

**Response (200):** array of `VehiculeGestion` objects (same shape as `vehicules[]` above).

---

### Confirm Reservation
**POST** or **PATCH** `/api/employe/reservations/{id}/confirmer`

**Body:** none

Requires current status `en_attente`.

**Response (200):**
```json
{
  "message": "Réservation confirmée.",
  "reservation": {
    "id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "statut": "confirmee",
    "statut_code": "confirmee",
    "statut_label": "Confirmée",
    "...": "full ReservationGestion"
  }
}
```

**Errors:**
- `404` `{ "error": "Réservation introuvable." }`
- `409` `{ "error": "Seule une réservation en attente peut être confirmée." }`

**Side effects:** notifies client: `"Votre réservation {dossier} a été confirmée."`

---

### Refuse Reservation
**POST** or **PATCH** `/api/employe/reservations/{id}/refuser`

Requires current status `en_attente` and a non-empty reason.

**Request Body:**
```json
{
  "motif": "Permis non valide"
}
```

`motif_refus` is accepted as an alias for `motif`.

**Response (200):**
```json
{
  "message": "Réservation refusée.",
  "reservation": {
    "id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "statut": "annulee",
    "statut_code": "annulee",
    "statut_label": "Annulée",
    "motif": "Permis non valide",
    "motif_refus": "Permis non valide",
    "...": "full ReservationGestion"
  }
}
```

**Errors:**
- `400` invalid JSON
- `404` not found
- `409` `{ "error": "Seule une réservation en attente peut être refusée." }`
- `422` `{ "error": "Le motif du refus est obligatoire." }`

**Side effects:** status → `annulee`; notification includes the reason.

---

### Record Departure (Check-out)
**POST** or **PATCH** `/api/employe/reservations/{id}/depart`

Requires current status `confirmee`.

**Request Body:**
```json
{
  "km": 45200,
  "carburant": "Plein",
  "controles": ["Pneus", "Freins", "Documents"],
  "remarques": "Rayure aile arrière droite"
}
```

| Field | Required | Rules |
|---|---|---|
| `km` | yes | integer ≥ 0 and ≥ current vehicle `kilometrage` |
| `carburant` | no | truncated to 20 chars |
| `controles` | no | array or comma string; deduplicated |
| `remarques` | no | free text |

**Response (200):**
```json
{
  "message": "Départ enregistré.",
  "reservation": {
    "id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "statut": "encours",
    "statut_code": "en_cours",
    "statut_label": "En location",
    "depart": {
      "km": 45200,
      "carburant": "Plein",
      "controles": ["Pneus", "Freins", "Documents"],
      "remarques": "Rayure aile arrière droite"
    },
    "caution": {
      "id": "33333333-cccc-4ddd-8eee-444444444444",
      "montant": 3000.0,
      "statut": "Encaissée",
      "statut_code": "encaissee",
      "...": "full CautionGestion"
    },
    "...": "full ReservationGestion"
  }
}
```

**Errors:**
- `400` invalid JSON
- `404` not found
- `409` `{ "error": "Le départ ne peut être enregistré que pour une réservation confirmée." }`
- `422` `{ "error": "Le kilométrage de départ est obligatoire." }`
- `422` `{ "error": "Le kilométrage de départ ne peut pas être inférieur au kilométrage actuel du véhicule." }`

**Side effects:**
- status → `en_cours`
- vehicle `kilometrage = km`, `etat = loue`
- caution: if none exists, created with default amount (vehicle caution → category caution → `3000`) in status `encaissee`; if it exists, forced to `encaissee`
- client notification: `"Votre location {dossier} ({modele}) a démarré."`

---

### Record Return (Check-in)
**POST** or **PATCH** `/api/employe/reservations/{id}/retour`

Requires current status `en_cours`. `date_retour` is set to today.

**Request Body:**
```json
{
  "km": 45500,
  "carburant": "Moitié",
  "etat": "Bon état général",
  "frais": 50,
  "tech": true,
  "note": "Plaquettes à vérifier"
}
```

| Field | Required | Rules |
|---|---|---|
| `km` | yes | integer ≥ 0 and ≥ `depart.km` (when recorded) |
| `frais` | no | number ≥ 0 (default `0`) |
| `carburant` | no | truncated to 20 chars |
| `etat` | no | truncated to 30 chars |
| `tech` | no | boolean; `true` adds a technical need |
| `note` | no | technical need text (default `"Besoin technique signalé au retour"`) |

**Response (200):**
```json
{
  "message": "Retour enregistré. Contrat clôturé.",
  "reservation": {
    "id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "statut": "terminee",
    "statut_code": "terminee",
    "statut_label": "Terminée",
    "date_retour": "2026-12-22",
    "depart": { "km": 45200, "carburant": "Plein", "controles": [], "remarques": null },
    "retour": { "km": 45500, "carburant": "Moitié", "etat": "Bon état général", "frais": 50.0 },
    "frais": 50.0,
    "frais_supplementaires": 50.0,
    "penalite": null,
    "...": "full ReservationGestion"
  }
}
```

If returned late, `penalite` is populated with a `PenaliteGestion` object and the client notification includes the late days and amount.

**Errors:**
- `400` invalid JSON
- `404` not found
- `409` `{ "error": "Le retour ne peut être enregistré que pour une location en cours." }`
- `422` `{ "error": "Le kilométrage de retour est obligatoire." }`
- `422` `{ "error": "Le kilométrage de retour ne peut pas être inférieur au kilométrage de départ." }`
- `422` `{ "error": "Les frais supplémentaires doivent être un nombre positif." }`

**Side effects:**
- status → `terminee`, return fields stored, `frais_supplementaires = frais`
- vehicle mileage = max(current, km), state `loue` → `disponible`
- if `tech=true`, adds technical need to vehicle
- late penalty applied/upserted for this reservation
- client notified (with penalty details if late)

---

### Get Calendar Events
**GET** `/api/employe/calendrier`

**Query Parameters:**
- `debut` (`YYYY-MM-DD`, optional) — excludes reservations ending before this date
- `fin` (`YYYY-MM-DD`, optional) — excludes reservations starting after this date

Includes reservations with status `confirmee`, `en_cours`, `terminee`. Each reservation produces **two events**: `sortie` (on `date_debut`) and `retour` (on `date_fin_prevue`). Events sorted by date.

**Example:** `GET /api/employe/calendrier?debut=2026-12-01&fin=2026-12-31`

**Response (200):**
```json
{
  "debut": "2026-12-01",
  "fin": "2026-12-31",
  "evenements": [
    {
      "reservation_id": "11111111-aaaa-4bbb-8ccc-222222222222",
      "dossier": "R-11111111",
      "client": "Youssef El Amrani",
      "statut": "confirmee",
      "reservation": { "...": "full ReservationGestion" },
      "id": "11111111-aaaa-4bbb-8ccc-222222222222-sortie",
      "type": "sortie",
      "date": "2026-12-22"
    },
    {
      "reservation_id": "11111111-aaaa-4bbb-8ccc-222222222222",
      "dossier": "R-11111111",
      "client": "Youssef El Amrani",
      "statut": "confirmee",
      "reservation": { "...": "full ReservationGestion" },
      "id": "11111111-aaaa-4bbb-8ccc-222222222222-retour",
      "type": "retour",
      "date": "2026-12-24"
    }
  ]
}
```

**Note:** missing or invalid date filters are ignored (`debut`/`fin` returned as `null`).

---

### List Clients
**GET** `/api/employe/clients`

**Query Parameters:**
- `statut` (`actif` | `inactif`, accent-insensitive)
- `q` or `recherche` — accent-insensitive substring over name, email, phone

**Response (200):** array of `UtilisateurGestion` (client accounts only):
```json
[
  {
    "id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
    "nom": "Youssef El Amrani",
    "email": "youssef@example.com",
    "tel": "+212600112233",
    "telephone": "+212600112233",
    "role": "Client",
    "role_code": "client",
    "statut": "Actif",
    "actif": true,
    "cree": "2026-12-20",
    "created_at": "2026-12-20T09:00:00+00:00",
    "roles": ["ROLE_CLIENT"]
  }
]
```

---

### Create Client
**POST** `/api/employe/clients`

**Request Body:**
```json
{
  "nom": "Salma Bennani",
  "email": "salma@example.com",
  "mdp": "Secret123",
  "tel": "+212600445566",
  "actif": true
}
```

| Field | Required | Rules |
|---|---|---|
| `nom` | yes | 2–100 chars |
| `email` | yes | valid unique email |
| `mdp` or `password` | yes | 8–4096 chars |
| `tel` or `telephone` | no | ≤ 20 chars |
| `actif` | no | default `true` |
| `statut` | no | alias fallback for `actif`; `inactif`, `inactive`, `desactive`, `false`, `0` → inactive |

**Response (201):**
```json
{
  "message": "Compte client créé.",
  "client": {
    "id": "d9e8f7a6-5555-4bbb-8ccc-777777777777",
    "nom": "Salma Bennani",
    "email": "salma@example.com",
    "tel": "+212600445566",
    "telephone": "+212600445566",
    "role": "Client",
    "role_code": "client",
    "statut": "Actif",
    "actif": true,
    "cree": "2026-12-22",
    "created_at": "2026-12-22T10:00:00+00:00",
    "roles": ["ROLE_CLIENT"]
  }
}
```

**Errors:**
- `400` invalid JSON
- `422` validation messages (`"Le nom complet est obligatoire."`, `"Saisissez une adresse e-mail valide."`, `"Le mot de passe doit contenir au moins 8 caractères."`, `"Le numéro de téléphone ne doit pas dépasser 20 caractères."`)
- `409` `{ "error": "Un compte utilise déjà cette adresse e-mail." }`

---

### Update Client
**PATCH** or **PUT** `/api/employe/clients/{id}`

Only targets accounts with role `client` (other roles → 404). All fields optional; `mdp`/`password` only changed if non-empty string.

**Request Body:**
```json
{
  "nom": "Salma Bennani Alaoui",
  "tel": "+212600778899",
  "statut": "inactif",
  "mdp": "NewSecret123"
}
```

**Response (200):**
```json
{
  "message": "Compte client mis à jour.",
  "client": {
    "id": "d9e8f7a6-5555-4bbb-8ccc-777777777777",
    "nom": "Salma Bennani Alaoui",
    "email": "salma@example.com",
    "tel": "+212600778899",
    "telephone": "+212600778899",
    "role": "Client",
    "role_code": "client",
    "statut": "Inactif",
    "actif": false,
    "cree": "2026-12-22",
    "created_at": "2026-12-22T10:00:00+00:00",
    "roles": ["ROLE_CLIENT"]
  }
}
```

**Errors:**
- `404` `{ "error": "Compte client introuvable." }`
- `400`, `422`, `409` (same rules as create)

---

### Toggle Client Active Status
**POST** or **PATCH** `/api/employe/clients/{id}/basculer`

**Body:** none

**Response (200):**
```json
{
  "message": "Compte client réactivé.",
  "client": { "...": "UtilisateurGestion with actif: true" }
}
```
(`message` is `"Compte client désactivé."` when toggled off.)

**Errors:**
- `404` `{ "error": "Compte client introuvable." }`

---

### Delete Client
**DELETE** `/api/employe/clients/{id}`

**Response (200):**
```json
{ "message": "Compte client supprimé." }
```

**Errors:**
- `404` `{ "error": "Compte client introuvable." }`
- `409` `{ "error": "Impossible de supprimer ce compte : des réservations y sont rattachées." }`
- `409` `{ "error": "Impossible de supprimer ce compte : des données y sont rattachées." }`

---

### Mark Vehicle as Maintained
**POST** or **PATCH** `/api/employe/vehicules/{id}/entretenir`

**Body:** none

Sets `prochaine_vidange = kilometrage + 10000` and clears `besoins_techniques`.

**Response (200):**
```json
{
  "message": "Clio 5 marqué comme entretenu.",
  "vehicule": {
    "id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "prochaine_vidange": 55500,
    "vidange": 55500,
    "besoins_techniques": [],
    "tech": [],
    "alertes": [],
    "...": "full VehiculeGestion"
  }
}
```

**Errors:**
- `404` `{ "error": "Véhicule introuvable." }`

---

### Report Technical Need
**POST** `/api/employe/vehicules/{id}/signaler`

**Request Body:**
```json
{
  "note": "Plaquettes à vérifier"
}
```

`besoin` is accepted as an alias for `note`. Required non-empty, truncated to 255 chars.

**Response (200):**
```json
{
  "message": "Besoin technique signalé.",
  "vehicule": {
    "id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "besoins_techniques": ["Plaquettes à vérifier"],
    "tech": ["Plaquettes à vérifier"],
    "alertes": [
      { "type": "tech", "texte": "Plaquettes à vérifier" }
    ],
    "...": "full VehiculeGestion"
  }
}
```

**Errors:**
- `400` invalid JSON
- `404` vehicle not found
- `422` `{ "error": "Le besoin technique à signaler est obligatoire." }`

---

## 5. Admin Space

Prefix: `/api/admin`  
**Authorization:** `ROLE_ADMIN` only.

---

### Get Admin Dashboard
**GET** `/api/admin/dashboard`

**Response (200):**
```json
{
  "aujourd_hui": "2026-12-22",
  "taux_penalite": 1.5,
  "parametres": { "taux_penalite": 1.5 },
  "finances": [
    { "mois": "Jan", "mois_cle": "2026-01", "locations": 2, "revenus": 1800.0, "penalites": 0.0 },
    { "mois": "Fév", "mois_cle": "2026-02", "locations": 3, "revenus": 2500.0, "penalites": 150.0 },
    { "mois": "Mar", "mois_cle": "2026-03", "locations": 0, "revenus": 0.0, "penalites": 0.0 }
  ],
  "top_vehicules": [
    {
      "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
      "modele": "Clio 5",
      "matricule": "12345-A-6",
      "marque": "Renault",
      "locations": 6
    }
  ],
  "vehicules": [ { "...": "VehiculeGestion with locations count" } ],
  "utilisateurs": [ { "...": "UtilisateurGestion (all roles)" } ],
  "categories": [ { "id": "c3d4e5f6-3333-4ccc-8ddd-1234567890ab", "nom": "Citadine", "description": "", "caution": 3000.0, "nb_vehicules": 4 } ],
  "marques": [ { "id": "b2c3d4e5-2222-4bbb-8ccc-1234567890ab", "nom": "Renault", "pays": "France", "nb_vehicules": 5 } ],
  "reservations": [ { "...": "ReservationGestion" } ],
  "cautions": [ { "...": "CautionGestion" } ],
  "penalites": [ { "...": "PenaliteGestion" } ],
  "alertes": {
    "cautions_a_restituer": [ { "...": "CautionGestion with statut_code = encaissee" } ],
    "penalites_a_payer": [ { "...": "PenaliteGestion with statut_code != payee" } ],
    "vehicules_maintenance": [ { "...": "VehiculeGestion with etat_code = maintenance" } ]
  },
  "kpis": {
    "revenus_annee": 12500.0,
    "locations_annee": 38,
    "penalites_payees": 450.0,
    "finance_totale": 12950.0,
    "meilleur_mois": { "mois": "Juil", "mois_cle": "2026-07", "locations": 7, "revenus": 2800.0, "penalites": 0.0 },
    "panier_moyen": 328.95,
    "disponibles": 10,
    "total_vehicules": 13,
    "employes": 2,
    "clients": 15,
    "en_attente_reservations": 1,
    "cautions_detenues": 9000.0,
    "penalites_attente_total": 300.0,
    "nb_alertes": 3
  }
}
```

**Notes:**
- `finances` always has the **12 last months** (current month included). `revenus`/`locations` include non-cancelled reservations grouped by `date_debut`; `penalites` groups all penalties by creation month.
- `top_vehicules` = top 5 by non-cancelled reservation count.
- `nb_alertes` = number of cautions still held + unpaid penalties + maintenance vehicles.

---

### Vehicles (Admin)

#### List Vehicles
**GET** `/api/admin/vehicules`

**Response (200):** array of `VehiculeGestion` (includes `locations` count per vehicle).

#### Get Vehicle by ID
**GET** `/api/admin/vehicules/{id}`

**Response (200):** one `VehiculeGestion`.
**Errors:** `404` `{ "error": "Véhicule introuvable." }`

#### Create Vehicle
**POST** `/api/admin/vehicules`

**Request Body:**
```json
{
  "modele": "Clio 5",
  "matricule": "12345-A-6",
  "prix_jour": 350,
  "etat": "disponible",
  "kilometrage": 45000,
  "marque_id": "b2c3d4e5-2222-4bbb-8ccc-1234567890ab",
  "categorie_id": "c3d4e5f6-3333-4ccc-8ddd-1234567890ab",
  "caution": 3000,
  "type_carburant": "diesel",
  "boite_vitesse": "manuel",
  "type_voiture": "Berline",
  "image_url": "https://example.com/clio.jpg",
  "description": "Citadine économique, 5 places.",
  "prochaine_vidange": 55000
}
```

| Field | Required | Rules / defaults |
|---|---|---|
| `modele` | yes | non-empty, ≤ 100 chars |
| `matricule` or `plaque` | yes | non-empty, ≤ 30 chars, uppercased, unique |
| `prix_jour` | yes | number > 0 |
| `etat` or `etat_code` | no | default `disponible`; accepts `Disponible`, `Loué`, `En maintenance`, … |
| `kilometrage` or `km` | no | integer ≥ 0, default `0` |
| `marque_id` | no | existing brand UUID |
| `marque` | no | existing brand name (case-insensitive), used if no id |
| `categorie_id` | no | existing category UUID |
| `categorie` | no | existing category name (case-insensitive), used if no id |
| `caution` | no | number ≥ 0; default = category caution if category given |
| `type_carburant` or `type_carburant_code` | no | default `diesel`; missing reference row auto-created |
| `boite_vitesse` or `boite_vitesse_code` | no | default `manuel`; missing reference row auto-created |
| `type_voiture` | no | string or null |
| `image_url` | no | string or null |
| `description` | no | string or null |
| `prochaine_vidange` or `vidange` | no | integer ≥ 0; default `kilometrage + 10000` |

**Response (201):**
```json
{
  "message": "Véhicule ajouté à la flotte.",
  "vehicule": {
    "id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "modele": "Clio 5",
    "matricule": "12345-A-6",
    "nom": "Clio 5",
    "plaque": "12345-A-6",
    "marque_id": "b2c3d4e5-2222-4bbb-8ccc-1234567890ab",
    "marque": "Renault",
    "categorie_id": "c3d4e5f6-3333-4ccc-8ddd-1234567890ab",
    "categorie": "Citadine",
    "prix_jour": 350.0,
    "caution": 3000.0,
    "etat": "Disponible",
    "etat_code": "disponible",
    "kilometrage": 45000,
    "km": 45000,
    "type_carburant": "Diesel",
    "type_carburant_code": "diesel",
    "type_carburant_id": "d4e5f6a7-4444-4ddd-8eee-1234567890ab",
    "type_carburant_libelle": "Diesel",
    "boite_vitesse": "Manuel",
    "boite_vitesse_code": "manuel",
    "boite_vitesse_id": "e5f6a7b8-5555-4eee-8fff-1234567890ab",
    "boite_vitesse_libelle": "Manuel",
    "type_voiture": "Berline",
    "image_url": "https://example.com/clio.jpg",
    "description": "Citadine économique, 5 places.",
    "created_at": "2026-12-22T10:00:00+00:00",
    "prochaine_vidange": 55000,
    "vidange": 55000,
    "besoins_techniques": [],
    "tech": [],
    "alertes": [],
    "locations": 0
  }
}
```

**Errors:**
- `400` invalid JSON
- `409` `{ "error": "Cette matricule est déjà utilisée par un autre véhicule." }`
- `422` e.g. `{ "error": "Le modèle est obligatoire." }`, `{ "error": "Le prix journalier doit être supérieur à 0." }`, `{ "error": "Marque inconnue." }`, `{ "error": "Catégorie inconnue." }`, `{ "error": "État de véhicule invalide." }`, `{ "error": "Type de carburant invalide." }`, `{ "error": "Boîte de vitesse invalide." }`

#### Update Vehicle
**PATCH** or **PUT** `/api/admin/vehicules/{id}`

Partial update; same fields/rules as create (all optional). Plate uniqueness excludes the current vehicle.

**Request Body (example):**
```json
{
  "prix_jour": 400,
  "etat": "En maintenance",
  "km": 46000
}
```

**Response (200):**
```json
{
  "message": "Véhicule mis à jour.",
  "vehicule": { "...": "full VehiculeGestion" }
}
```

**Errors:** `404`, `400`, `409` duplicate plate, `422`

#### Delete Vehicle
**DELETE** `/api/admin/vehicules/{id}`

**Response (200):**
```json
{ "message": "Véhicule supprimé." }
```

**Errors:**
- `404` not found
- `409` `{ "error": "Impossible de supprimer ce véhicule : des réservations y sont rattachées." }`

---

### Users (Admin)

#### List Users
**GET** `/api/admin/utilisateurs`

**Query Parameters:**
- `role` (optional): `administrateur` | `employe` | `client` (aliases like `admin`, `employé`, `agent` accepted)

**Response (200):** array of `UtilisateurGestion` (all accounts sorted, or filtered by role).
```json
[
  {
    "id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
    "nom": "Youssef El Amrani",
    "email": "youssef@example.com",
    "tel": "+212600112233",
    "telephone": "+212600112233",
    "role": "Client",
    "role_code": "client",
    "statut": "Actif",
    "actif": true,
    "cree": "2026-12-20",
    "created_at": "2026-12-20T09:00:00+00:00",
    "roles": ["ROLE_CLIENT"]
  }
]
```

**Errors:** `422` `{ "error": "Rôle invalide." }`

#### Create User (Employee / Admin / Client)
**POST** `/api/admin/utilisateurs`

**Request Body:**
```json
{
  "nom": "Karim Agent",
  "email": "karim@smc.tn",
  "mdp": "Secret123",
  "role": "employe",
  "tel": "+212600334455",
  "actif": true
}
```

| Field | Required | Rules / defaults |
|---|---|---|
| `nom` | yes | 2–100 chars |
| `email` | yes | valid unique email |
| `mdp` or `password` | yes | 8–4096 chars |
| `role` or `role_code` | no | default `employe`; normalized |
| `tel` or `telephone` | no | ≤ 20 chars |
| `actif` | no | default `true` |
| `statut` | no | fallback for `actif` (`inactif`/`desactive`/`false`/`0` → inactive) |

**Response (201):**
```json
{
  "message": "Compte créé.",
  "utilisateur": {
    "id": "e7e7e7e7-6666-4ccc-8ddd-888888888888",
    "nom": "Karim Agent",
    "email": "karim@smc.tn",
    "tel": "+212600334455",
    "telephone": "+212600334455",
    "role": "Employé",
    "role_code": "employe",
    "statut": "Actif",
    "actif": true,
    "cree": "2026-12-22",
    "created_at": "2026-12-22T10:00:00+00:00",
    "roles": ["ROLE_EMPLOYE"]
  }
}
```

**Errors:** `400`, `409` email in use, `422` validation.

#### Update User
**PATCH** or **PUT** `/api/admin/utilisateurs/{id}`

Partial update. Password only changed if non-empty. **Cannot demote or deactivate the last active administrator** → 409.

**Request Body (example):**
```json
{
  "nom": "Karim Agent Senior",
  "role": "administrateur",
  "actif": false,
  "mdp": "NewSecret123"
}
```

**Response (200):**
```json
{
  "message": "Compte mis à jour.",
  "utilisateur": {
    "id": "e7e7e7e7-6666-4ccc-8ddd-888888888888",
    "nom": "Karim Agent Senior",
    "email": "karim@smc.tn",
    "tel": "+212600334455",
    "telephone": "+212600334455",
    "role": "Administrateur",
    "role_code": "administrateur",
    "statut": "Inactif",
    "actif": false,
    "cree": "2026-12-22",
    "created_at": "2026-12-22T10:00:00+00:00",
    "roles": ["ROLE_ADMIN"]
  }
}
```

**Errors:**
- `404` `{ "error": "Compte introuvable." }`
- `409` `{ "error": "Un compte utilise déjà cette adresse e-mail." }`
- `409` `{ "error": "Impossible de désactiver le dernier administrateur actif." }`
- `422`

#### Toggle User Active Status
**POST** or **PATCH** `/api/admin/utilisateurs/{id}/basculer`

**Body:** none

**Response (200):**
```json
{
  "message": "Compte désactivé.",
  "utilisateur": { "...": "UtilisateurGestion with actif: false" }
}
```
(`message` = `"Compte réactivé."` when enabling.)

**Errors:**
- `404` not found
- `409` `{ "error": "Impossible de désactiver le dernier administrateur actif." }`

#### Delete User
**DELETE** `/api/admin/utilisateurs/{id}`

**Response (200):**
```json
{ "message": "Compte supprimé." }
```

**Errors:**
- `404` not found
- `409` `{ "error": "Impossible de supprimer le dernier administrateur." }`
- `409` `{ "error": "Impossible de supprimer ce compte : des réservations y sont rattachées." }`
- `409` `{ "error": "Impossible de supprimer ce compte : des données y sont rattachées." }`

---

### Categories (Admin)

#### List Categories
**GET** `/api/admin/categories`

**Response (200):**
```json
[
  {
    "id": "c3d4e5f6-3333-4ccc-8ddd-1234567890ab",
    "nom": "Citadine",
    "description": "Petites voitures urbaines",
    "caution": 3000.0,
    "nb_vehicules": 4
  }
]
```

#### Create Category
**POST** `/api/admin/categories`

**Request Body:**
```json
{
  "nom": "SUV",
  "description": "Véhicules familiaux",
  "caution": 4500
}
```

| Field | Required | Rules / defaults |
|---|---|---|
| `nom` | yes | non-empty, ≤ 100 chars, unique |
| `description` | no | string or null |
| `caution` | no | number ≥ 0, default `3000` |

**Response (201):**
```json
{
  "message": "Catégorie ajoutée.",
  "categorie": {
    "id": "c3d4e5f6-3333-4ccc-8ddd-1234567890ab",
    "nom": "SUV",
    "description": "Véhicules familiaux",
    "caution": 4500.0,
    "nb_vehicules": 0
  }
}
```

**Errors:** `400`, `409` duplicate name, `422` (`"Le nom de la catégorie est obligatoire."`, `"La caution doit être un montant positif."`)

#### Update Category
**PATCH** or **PUT** `/api/admin/categories/{id}`

**Request Body (partial):**
```json
{
  "description": "SUV et 4x4",
  "caution": 5000
}
```

**Response (200):**
```json
{
  "message": "Catégorie mise à jour.",
  "categorie": { "...": "CategorieGestion + nb_vehicules" }
}
```

**Errors:** `404` `{ "error": "Catégorie introuvable." }`, `400`, `409`, `422`

#### Delete Category
**DELETE** `/api/admin/categories/{id}`

**Response (200):**
```json
{ "message": "Catégorie supprimée." }
```

**Errors:**
- `404` not found
- `409` `{ "error": "Impossible de supprimer « SUV » : des véhicules l’utilisent encore." }`

---

### Brands (Admin)

#### List Brands
**GET** `/api/admin/marques`

**Response (200):**
```json
[
  {
    "id": "b2c3d4e5-2222-4bbb-8ccc-1234567890ab",
    "nom": "Renault",
    "pays": "France",
    "nb_vehicules": 5
  }
]
```

#### Create Brand
**POST** `/api/admin/marques`

**Request Body:**
```json
{
  "nom": "Dacia",
  "pays": "Roumanie"
}
```

**Response (201):**
```json
{
  "message": "Marque ajoutée.",
  "marque": {
    "id": "b2c3d4e5-2222-4bbb-8ccc-1234567890ab",
    "nom": "Dacia",
    "pays": "Roumanie",
    "nb_vehicules": 0
  }
}
```

**Errors:** `400`, `409` `{ "error": "Cette marque existe déjà." }`, `422`

#### Update Brand
**PATCH** or **PUT** `/api/admin/marques/{id}`

**Request Body (partial):**
```json
{
  "pays": "Roumanie (UE)"
}
```

**Response (200):**
```json
{
  "message": "Marque mise à jour.",
  "marque": { "...": "MarqueGestion + nb_vehicules" }
}
```

**Errors:** `404` `{ "error": "Marque introuvable." }`, `400`, `409`, `422`

#### Delete Brand
**DELETE** `/api/admin/marques/{id}`

**Response (200):**
```json
{ "message": "Marque supprimée." }
```

**Errors:** `404`, `409` `{ "error": "Impossible de supprimer « Dacia » : des véhicules l’utilisent encore." }`

---

### Cautions (Admin)

Cautions are 1:1 with reservations. To target a reservation, send `reservation_id` (UUID) or `dossier` (`R-XXXXXXXX` — first 8 chars of the reservation UUID, uppercased). If neither is provided → 422. If no reservation matches → 404.

#### List Cautions
**GET** `/api/admin/cautions`

**Response (200):**
```json
[
  {
    "id": "33333333-cccc-4ddd-8eee-444444444444",
    "dossier": "R-11111111",
    "reservation_id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "client": "Youssef El Amrani",
    "client_id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
    "vehiculeId": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "vehicule_modele": "Clio 5",
    "montant": 3000.0,
    "statut": "Encaissée",
    "statut_code": "encaissee",
    "date": "2026-12-22",
    "note": null,
    "created_at": "2026-12-22T10:00:00+00:00"
  }
]
```

Status values: `en_attente` (En attente), `encaissee` (Encaissée), `retenue` (Retenue), `restituee` (Restituée).

#### Create Caution
**POST** `/api/admin/cautions`

**Request Body:**
```json
{
  "reservation_id": "11111111-aaaa-4bbb-8ccc-222222222222",
  "montant": 3000,
  "statut": "encaissee",
  "note": "Caution remise en espèces"
}
```
`dossier` can replace `reservation_id`. `montant` defaults to the vehicle/category caution (fallback 3000). `statut` defaults to `encaissee`; `date` defaults to today.

**Response (201):**
```json
{
  "message": "Caution enregistrée.",
  "caution": {
    "id": "33333333-cccc-4ddd-8eee-444444444444",
    "dossier": "R-11111111",
    "reservation_id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "client": "Youssef El Amrani",
    "client_id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
    "vehiculeId": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "vehicule_modele": "Clio 5",
    "montant": 3000.0,
    "statut": "Encaissée",
    "statut_code": "encaissee",
    "date": "2026-12-22",
    "note": "Caution remise en espèces",
    "created_at": "2026-12-22T10:00:00+00:00"
  }
}
```

**Errors:**
- `400` invalid JSON
- `404` `{ "error": "Réservation introuvable." }` or `{ "error": "Aucune réservation trouvée pour le dossier « R-XXXXXXXX »." }`
- `409` `{ "error": "Une caution existe déjà pour cette réservation." }`
- `422` missing reservation ref, amount ≤ 0, invalid status/date

**Side effect:** client notified.

#### Update Caution
**PATCH** or **PUT** `/api/admin/cautions/{id}`

**Request Body (partial):**
```json
{
  "montant": 3500,
  "statut": "restituee",
  "note": "Caution rendue",
  "date": "2026-12-23"
}
```

**Response (200):**
```json
{
  "message": "Caution mise à jour.",
  "caution": { "...": "CautionGestion with updated values" }
}
```

**Errors:** `404` `{ "error": "Caution introuvable." }`, `400`, `422`. Status change notifies the client.

#### Change Caution Status
**POST** or **PATCH** `/api/admin/cautions/{id}/statut`

**Request Body (exact key `statut` required):**
```json
{
  "statut": "restituee"
}
```

**Response (200):**
```json
{
  "message": "Statut de la caution mis à jour.",
  "caution": { "...": "CautionGestion" }
}
```

**Errors:**
- `404` not found
- `422` `{ "error": "Le statut est obligatoire." }` (when `statut` key missing)
- `422` `{ "error": "Statut de caution invalide." }`

#### Delete Caution
**DELETE** `/api/admin/cautions/{id}`

**Response (200):**
```json
{ "message": "Caution supprimée." }
```

**Errors:** `404` not found

---

### Penalties (Admin)

Penalties are 1:1 with reservations, resolved via `reservation_id` or `dossier`. Amount = `jours_retard × reservation.prix_jour × taux` (computed server-side).

#### List Penalties
**GET** `/api/admin/penalites`

**Response (200):**
```json
[
  {
    "id": "44444444-dddd-4eee-8fff-555555555555",
    "dossier": "R-11111111",
    "reservation_id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "client": "Youssef El Amrani",
    "client_id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
    "vehiculeId": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "vehicule_modele": "Clio 5",
    "joursRetard": 2,
    "jours_retard": 2,
    "taux": 1.5,
    "montant": 1050.0,
    "statut": "À payer",
    "statut_code": "a_payer",
    "date": "2026-12-22",
    "note": null,
    "created_at": "2026-12-22T10:00:00+00:00"
  }
]
```

Status values: `a_payer` (À payer), `payee` (Payée).

#### Create Penalty
**POST** `/api/admin/penalites`

**Request Body:**
```json
{
  "reservation_id": "11111111-aaaa-4bbb-8ccc-222222222222",
  "joursRetard": 2,
  "statut": "a_payer",
  "note": "Retour tardif constaté"
}
```
`dossier` can replace `reservation_id`. `jours_retard` is accepted as alias of `joursRetard`. `taux` defaults to the current global `taux_penalite`. `statut` defaults to `a_payer`; `date` defaults to today.

**Response (201):**
```json
{
  "message": "Pénalité enregistrée.",
  "penalite": {
    "id": "44444444-dddd-4eee-8fff-555555555555",
    "dossier": "R-11111111",
    "reservation_id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "client": "Youssef El Amrani",
    "client_id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
    "vehiculeId": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
    "vehicule_modele": "Clio 5",
    "joursRetard": 2,
    "jours_retard": 2,
    "taux": 1.5,
    "montant": 1050.0,
    "statut": "À payer",
    "statut_code": "a_payer",
    "date": "2026-12-22",
    "note": "Retour tardif constaté",
    "created_at": "2026-12-22T10:00:00+00:00"
  }
}
```

**Errors:**
- `400` invalid JSON
- `404` reservation not found / unknown dossier
- `409` `{ "error": "Une pénalité existe déjà pour cette réservation." }`
- `422` missing reservation ref, days ≤ 0, negative rate, invalid status/date

**Side effect:** client notified.

#### Update Penalty
**PATCH** or **PUT** `/api/admin/penalites/{id}`

**Request Body (partial):**
```json
{
  "joursRetard": 3,
  "taux": 1.75,
  "statut": "payee",
  "note": "Réglée en espèces"
}
```

Changing `joursRetard`/`jours_retard` and/or `taux` recomputes `montant`.

**Response (200):**
```json
{
  "message": "Pénalité mise à jour.",
  "penalite": {
    "id": "44444444-dddd-4eee-8fff-555555555555",
    "joursRetard": 3,
    "jours_retard": 3,
    "taux": 1.75,
    "montant": 1837.5,
    "statut": "Payée",
    "statut_code": "payee",
    "...": "full PenaliteGestion"
  }
}
```

**Errors:** `404` `{ "error": "Pénalité introuvable." }`, `400`, `422`. Status change notifies the client.

#### Change Penalty Status
**POST** or **PATCH** `/api/admin/penalites/{id}/statut`

**Request Body (exact key `statut` required):**
```json
{
  "statut": "payee"
}
```

**Response (200):**
```json
{
  "message": "Statut de la pénalité mis à jour.",
  "penalite": { "...": "PenaliteGestion" }
}
```

**Errors:**
- `404` not found
- `422` `{ "error": "Le statut est obligatoire." }` (when `statut` key missing)
- `422` `{ "error": "Statut de pénalité invalide." }`

#### Delete Penalty
**DELETE** `/api/admin/penalites/{id}`

**Response (200):**
```json
{ "message": "Pénalité supprimée." }
```

**Errors:** `404` not found

---

### Settings (Admin)

#### Get Settings
**GET** `/api/admin/parametres`

**Response (200):**
```json
{
  "taux_penalite": 1.5
}
```

#### Update Settings
**PATCH**, **PUT**, or **POST** `/api/admin/parametres`

**Request Body:**
```json
{
  "taux_penalite": 1.75
}
```
`taux` is accepted as an alias. Numeric value between `0` and `1000` inclusive.

**Response (200):**
```json
{
  "message": "Taux de pénalité fixé à 1.75.",
  "parametres": { "taux_penalite": 1.75 },
  "taux_penalite": 1.75
}
```

**Errors:**
- `400` invalid JSON
- `422` `{ "error": "Le taux de pénalité doit être un nombre positif." }`

#### Update Penalty Rate (Alias)
**POST**, **PATCH**, or **PUT** `/api/admin/parametres/taux`

Same body, validation, and response as `PATCH /api/admin/parametres`.

---

### Reservations (Admin)

#### List Reservations
**GET** `/api/admin/reservations`

**Response (200):** array of `ReservationGestion` (all reservations with relations).

#### Create Reservation (Admin / On Behalf of Client)
**POST** `/api/admin/reservations`

**Request Body (existing client):**
```json
{
  "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
  "date_debut": "2026-12-25",
  "date_fin_prevue": "2026-12-28",
  "statut": "en_attente",
  "client_id": "f1c2b3a4-1111-4aaa-8bbb-1234567890ab",
  "lieu": "Casablanca Centre",
  "options": ["GPS"]
}
```

**Request Body (new client created on the fly):**
```json
{
  "vehicule_id": "a1b2c3d4-1111-4aaa-8bbb-1234567890ab",
  "date_debut": "2026-12-25",
  "date_fin_prevue": "2026-12-28",
  "client": "Nouveau Client",
  "email": "nouveau.client@example.com",
  "tel": "+212600999888",
  "lieu": "Agence centre-ville"
}
```

| Field | Required | Rules / defaults |
|---|---|---|
| `vehicule_id` or `vehiculeId` | yes | valid UUID; vehicle must exist |
| `date_debut` or `debut` | yes | date |
| `date_fin_prevue` or `fin` | yes | strictly after start |
| `statut` or `statut_initial` | no | default `en_attente`; normalized |
| `client_id` or `utilisateur_id` | no | existing user UUID (missing user → 404) |
| `client_email` or `email` | no | existing user by email, or creates a new client |
| `client` / `client_nom` / `nom` | no | match existing by name (+ phone if provided), or create a new client |
| `tel` or `telephone` | no | ≤ 20 chars |
| `lieu` | no | free text |
| `options` | no | string array or comma string |

Client resolution order: id → email → name/phone match → create. When creating with no email, a random `@smc.local` email and random password are generated. Creating requires a non-empty name.

**Active-status rules:** for `en_attente`, `confirmee`, `en_cours`, the vehicle must not be in `maintenance` and must not overlap an active reservation. For `terminee` / `annulee`, these checks are skipped.

**Effects:**
- `prix_jour` = vehicle price, `montant` computed by DB, notification sent.
- If initial status is `en_cours`: vehicle → `loue`, `depart.km` set to current vehicle mileage if null, caution auto-created with status `encaissee`.

**Response (201):**
```json
{
  "message": "Réservation créée.",
  "reservation": { "...": "full ReservationGestion" }
}
```

**Errors:**
- `400` invalid JSON
- `404` `{ "error": "Véhicule introuvable." }` / `{ "error": "Client introuvable." }`
- `409` `{ "error": "Ce véhicule est en maintenance et ne peut pas être réservé." }`
- `409` `{ "error": "Ce véhicule est déjà réservé sur cette période." }`
- `422` invalid vehicle UUID, invalid dates/status, missing client name, invalid email

#### Change Reservation Status
**PATCH**, **POST**, or **PUT** `/api/admin/reservations/{id}/statut`

**Request Body:**
```json
{
  "statut": "confirmee"
}
```
`statut` or `statut_code` is required (normalized: `en_attente`, `confirmee`, `en_cours`, `terminee`, `annulee`, plus French aliases). Optional `motif` / `motif_refus` is used when setting `annulee`.

**Response (200):**
```json
{
  "message": "Statut de la réservation mis à jour.",
  "reservation": {
    "id": "11111111-aaaa-4bbb-8ccc-222222222222",
    "statut": "confirmee",
    "statut_code": "confirmee",
    "statut_label": "Confirmée",
    "...": "full ReservationGestion"
  }
}
```

**Status transition effects:**
- → `en_cours`: vehicle `loue`; `depart_km` initialized to current mileage if null; caution created (`encaissee`) if missing, else forced to `encaissee`.
- → `terminee`: `date_retour` = today if null; vehicle `loue` → `disponible`; late penalty applied; notification.
- → `annulee`: `motif_refus` = provided motif (or `"Annulée"` if none stored); leaving `en_cours` frees a `loue` vehicle.
- Leaving `en_cours` for any status other than `en_cours`/`terminee` also frees the vehicle.
- Setting the current status is a no-op success.
- Effective changes notify the client: `"Le statut de votre réservation {dossier} est maintenant : {label}."`

**Errors:**
- `400` invalid JSON
- `404` `{ "error": "Réservation introuvable." }`
- `422` `{ "error": "Statut de réservation invalide." }`

#### Update Reservation (Alias)
**PATCH** or **PUT** `/api/admin/reservations/{id}`

Same behavior as the status route, but the body **must** contain `statut` or `statut_code`; otherwise:
```json
{ "error": "Le statut est obligatoire." }
```
→ `422`.

#### Delete Reservation
**DELETE** `/api/admin/reservations/{id}`

If the reservation is `en_cours` and its vehicle is `loue`, the vehicle is set back to `disponible` before deletion.

**Response (200):**
```json
{ "message": "Réservation supprimée." }
```

**Errors:** `404` `{ "error": "Réservation introuvable." }`

---

## 6. Shared Response Objects

Use this section as the canonical field reference when rendering data.

### `UtilisateurAuth`
Used in: register, `/api/me`, client dashboard `utilisateur`.

| Field | Type | Notes |
|---|---|---|
| `id` | uuid | |
| `nom` | string | |
| `email` | string | |
| `telephone` | string \| null | |
| `role` | string | Canonical code: `client`, `employe`, `administrateur` |
| `roles` | string[] | `ROLE_CLIENT`, `ROLE_EMPLOYE`, `ROLE_ADMIN` |
| `actif` | boolean | |
| `created_at` | ISO-8601 | |

### `UtilisateurGestion`
Used in: employee clients list/CRUD, admin users list/CRUD, dashboards.

| Field | Type | Notes |
|---|---|---|
| `id` | uuid | |
| `nom` | string | |
| `email` | string | |
| `tel`, `telephone` | string \| null | Aliases |
| `role` | string | Label: `Administrateur`, `Employé`, `Client` |
| `role_code` | string | Canonical code |
| `statut` | string | `Actif` \| `Inactif` |
| `actif` | boolean | |
| `cree` | `YYYY-MM-DD` | |
| `created_at` | ISO-8601 | |
| `roles` | string[] | Symfony role names |

### `Vehicule` (public/client)
Used in: `/api/vehicules*`, `ReservationClient.vehicule`, `ReservationGestion.vehicule_details`, client dashboard `vehicules`.

| Field | Type | Notes |
|---|---|---|
| `id` | uuid | |
| `matricule` | string | plate |
| `modele` | string | |
| `prix_jour` | number | |
| `caution` | number | |
| `etat` | string | Code: `disponible`, `loue`, `maintenance` |
| `image_url` | string \| null | |
| `description` | string \| null | |
| `marque_id`, `marque` | uuid \| null, string \| null | |
| `categorie_id`, `categorie` | uuid \| null, string \| null | |
| `created_at` | ISO-8601 | |
| `kilometrage` | integer | |
| `type_carburant` | string | Code: `diesel`, `essence`, `hybride`, `electrique`, `gpl` |
| `type_carburant_id` | uuid \| null | |
| `type_carburant_libelle` | string | Label |
| `boite_vitesse` | string | Code: `manuel`, `auto` |
| `boite_vitesse_id` | uuid \| null | |
| `boite_vitesse_libelle` | string | Label |
| `type_voiture` | string \| null | |

### `VehiculeGestion` (admin/employee)
Used in: employee/admin vehicle lists and mutation responses, employee dashboard, admin dashboard, `signaler`/`entretenir`.

Includes all business values plus aliases:

| Field | Type | Notes |
|---|---|---|
| `id` | uuid | |
| `modele`, `nom` | string | Aliases |
| `matricule`, `plaque` | string | Aliases |
| `marque_id`, `marque` | uuid \| null, string \| null | |
| `categorie_id`, `categorie` | uuid \| null, string \| null | |
| `prix_jour`, `caution` | number | |
| `etat` | string | Label: `Disponible`, `Loué`, `Maintenance` |
| `etat_code` | string | `disponible`, `loue`, `maintenance` |
| `kilometrage`, `km` | integer | Aliases |
| `type_carburant` | string | Label (`Diesel`, `Électrique`, …) |
| `type_carburant_code` | string | Code |
| `type_carburant_id`, `type_carburant_libelle` | uuid \| null, string | |
| `boite_vitesse` | string | Label (`Manuel`, `Automatique`) |
| `boite_vitesse_code` | string | `manuel` \| `auto` |
| `boite_vitesse_id`, `boite_vitesse_libelle` | uuid \| null, string | |
| `type_voiture`, `image_url`, `description` | string \| null | |
| `created_at` | ISO-8601 | |
| `prochaine_vidange`, `vidange` | integer | Aliases |
| `besoins_techniques`, `tech` | string[] | Aliases |
| `alertes` | `{ type: "vidange"\|"tech", texte: string }[]` | Vidange alert if remaining km ≤ 0 or < 500; one alert per tech need |
| `locations` | integer | Non-cancelled reservation count |

### `ReservationClient`
Used in: client dashboard, create/modify/cancel responses.

| Field | Type | Notes |
|---|---|---|
| `id` | uuid | |
| `dossier` | string | `R-` + first 8 UUID chars uppercased |
| `date_debut`, `date_fin_prevue` | `YYYY-MM-DD` | |
| `date_retour` | `YYYY-MM-DD` \| null | |
| `statut` | string | Canonical: `en_attente`, `confirmee`, `en_cours`, `terminee`, `annulee` |
| `statut_compact` | string | `enattente`, `confirmee`, `encours`, `terminee`, `annulee` |
| `statut_label` | string | French label (`En attente`, `Confirmée`, `En location`, `Terminée`, `Annulée`) |
| `prix_jour` | number | |
| `montant` | number | days × daily price (from DB) |
| `nombre_jours` | integer | |
| `frais_supplementaires` | number | |
| `lieu` | string \| null | |
| `options` | string[] | |
| `note` | string \| null | |
| `motif_refus` | string \| null | |
| `created_at` | ISO-8601 | |
| `vehicule_id` | uuid \| null | |
| `vehicule` | `Vehicule` \| null | |
| `penalite` | object \| null | Persisted or estimated penalty (see below) |
| `caution` | `{ id, montant, statut, statut_code, note }` \| null | |

Penalty object shape in `ReservationClient`:
```json
{
  "id": "uuid (only when persisted)",
  "jours_retard": 2,
  "retard": 2,
  "montant": 1050.0,
  "taux": 1.5,
  "estimee": true,
  "statut": "À payer",
  "statut_code": "a_payer",
  "date": "2026-12-22"
}
```
`estimee` is `true` only for the live estimate on overdue `en_cours` reservations; `false` for persisted penalties (which also include `id`).

### `ReservationGestion`
Used in: employee/admin lists, dashboards, calendar, lifecycle actions, admin create/status responses.

| Field | Type | Notes |
|---|---|---|
| `id` | uuid | |
| `dossier` | string | |
| `client`, `client_id`, `client_email` | string, uuid, string \| null | |
| `tel`, `telephone` | string \| null | Aliases |
| `vehicule`, `vehiculeId`, `vehicule_id` | uuid \| null | Aliases |
| `vehicule_modele`, `vehicule_matricule`, `vehicule_plaque` | string \| null | |
| `vehicule_details` | `Vehicule` \| null | Public contract |
| `debut`, `date_debut` | `YYYY-MM-DD` | Aliases |
| `fin`, `date_fin_prevue` | `YYYY-MM-DD` | Aliases |
| `date_retour` | `YYYY-MM-DD` \| null | |
| `options` | string[] | |
| `montant`, `prix_jour` | number | |
| `nombre_jours` | integer | |
| `statut` | string | Compact: `enattente`, `confirmee`, `encours`, `terminee`, `annulee` |
| `statut_code` | string | Canonical (`en_attente`, …) |
| `statut_label` | string | French label |
| `lieu` | string \| null | |
| `motif`, `motif_refus` | string \| null | Aliases |
| `note` | string \| null | |
| `depart` | `{ km, carburant, controles, remarques }` \| null | Present once departed |
| `retour` | `{ km, carburant, etat, frais }` \| null | Present once returned |
| `frais`, `frais_supplementaires` | number | Aliases |
| `penalite` | `PenaliteGestion` \| null | |
| `caution` | `CautionGestion` \| null | |
| `created_at` | ISO-8601 | |

### `CautionGestion`
| Field | Type |
|---|---|
| `id` | uuid |
| `dossier` | string |
| `reservation_id` | uuid \| null |
| `client`, `client_id` | string \| null, uuid \| null |
| `vehiculeId`, `vehicule_id` | uuid \| null (aliases) |
| `vehicule_modele` | string \| null |
| `montant` | number |
| `statut` | Label (`En attente`, `Encaissée`, `Retenue`, `Restituée`) |
| `statut_code` | `en_attente`, `encaissee`, `retenue`, `restituee` |
| `date` | `YYYY-MM-DD` \| null |
| `note` | string \| null |
| `created_at` | ISO-8601 \| null |

### `PenaliteGestion`
| Field | Type |
|---|---|
| `id` | uuid |
| `dossier` | string |
| `reservation_id` | uuid \| null |
| `client`, `client_id` | string \| null, uuid \| null |
| `vehiculeId`, `vehicule_id` | uuid \| null (aliases) |
| `vehicule_modele` | string \| null |
| `joursRetard`, `jours_retard` | integer (aliases) |
| `taux` | number |
| `montant` | number |
| `statut` | Label (`À payer`, `Payée`) |
| `statut_code` | `a_payer`, `payee` |
| `date` | `YYYY-MM-DD` \| null |
| `note` | string \| null |
| `created_at` | ISO-8601 \| null |

### `Notification`
| Field | Type |
|---|---|
| `id` | uuid |
| `message` | string |
| `lue` | boolean |
| `date_envoi` | ISO-8601 \| null |

### `CategorieGestion`
| Field | Type |
|---|---|
| `id` | uuid |
| `nom` | string |
| `description` | string (empty string if null) |
| `caution` | number |
| `nb_vehicules` | integer (present in admin list/mutations/dashboard) |

### `MarqueGestion`
| Field | Type |
|---|---|
| `id` | uuid |
| `nom` | string |
| `pays` | string |
| `nb_vehicules` | integer (present in admin list/mutations/dashboard) |

---

## 7. Response Formats & Error Handling

### Success responses
No envelope. Raw arrays or objects are returned:

```json
// List endpoint
[ { "id": "uuid", "...": "..." } ]

// Detail / mutation endpoint
{ "id": "uuid", "...": "..." }

// Action / mutation with message
{ "message": "Réservation confirmée.", "reservation": { "...": "..." } }
```

### Error responses

Generic error:
```json
{ "error": "Message explicite en français." }
```

Field validation error (register, client reservation create/update):
```json
{
  "error": "Données invalides.",
  "errors": {
    "date_debut": "La date de début doit être au format YYYY-MM-DD."
  }
}
```

### HTTP status codes

| Code | Meaning |
|---|---|
| `200` | Success (read, update, action, delete) |
| `201` | Resource created |
| `400` | Malformed JSON body; invalid date pair/format on public vehicle search |
| `401` | Missing/invalid JWT, bad login credentials, inactive account |
| `403` | Wrong role, disabled account, or client path `{id}` ≠ JWT user id |
| `404` | Resource not found (including invalid UUID) |
| `409` | Business conflict: overlap, duplicate, invalid transition, last-admin protection, linked data |
| `422` | Validation error, missing required field, unknown enum |
| `500` | Unhandled server error |

### Input normalization quick table

| Input concept | Accepted → canonical |
|---|---|
| Reservation status | `en_attente`, `en attente`, `attente`; `confirmee`, `confirmée`; `en_cours`, `en cours`, `en location`; `terminee`, `terminée`; `annulee`, `annulée`, `refusee`, `refusée` |
| Vehicle state | `disponible`, `dispo`; `loue`, `loué`, `en location`; `maintenance`, `en maintenance` |
| Role | `administrateur`, `admin`; `employe`, `employé`, `agent`; `client` |
| Caution status | `encaissee`, `encaissée`, `payee`; `en_attente`, `attente`; `restituee`, `restituée`, `rendue`; `retenue` |
| Penalty status | `payee`, `payée`, `reglee`; `a_payer`, `à payer`, `impayee`, `attente` |
| Fuel | `diesel`, `gasoil`; `essence`; `hybride`; `electrique`, `électrique`, `electric`; `gpl` |
| Gearbox | `manuelle`, `manuel`, `man`; `automatique`, `auto` |

---

## 8. Business Rules & Status Flows

### Reservation status flow

```
en_attente ──(employee/admin confirm)──> confirmee
en_attente ──(employee refuse with motif / admin cancel)──> annulee
en_attente|confirmee ──(client cancel before start)──> annulee
confirmee ──(employee departure / admin set en_cours)──> en_cours
en_cours ──(employee return / admin set terminee)──> terminee
admin can set any status directly via /reservations/{id}/statut
```

- **Days & amount:** `nombre_jours` and `montant` are computed by the database from `date_debut` / `date_fin_prevue` and `prix_jour`.
- **Overlap:** no two active reservations (`en_attente`, `confirmee`, `en_cours`) for the same vehicle. Vehicle row lock inside transaction + DB exclusion constraint `pas_de_chevauchement_reservations`; conflicts always return 409.
- **Client edit/cancel window:** status `en_attente` or `confirmee` and `date_debut > today`. Creating a reservation for today is allowed; cancelling/modifying it is not.
- **Departure:** sets `en_cours`, vehicle `loue`, mileage updated, caution held (`encaissee`).
- **Return:** sets `terminee`, vehicle `disponible`, mileage updated, extra fees stored, late penalty computed if `today > date_fin_prevue`.
- **Late penalty:** `jours_retard × prix_jour × taux`, any started late day counts. Global default rate `1.50`, editable via admin settings. Penalties can also be created/updated/deleted by admin, or auto-applied on return / daily scheduler.
- **Automatic late detection:** Symfony Scheduler dispatch runs daily (`DetecterRetardsMessage`), upserting penalties for overdue `en_cours` reservations.
- **Notifications:** created automatically on reservation create/modify/cancel, status changes, departure/return, caution/penalty creation and status change. Client marks them all read via `/api/client/{id}/notifications/lire`.
- **Cautions:** 1:1 with reservations; default amount = vehicle `caution` → category `caution` → `3000`. Status flow typically `en_attente`/`encaissee` → `restituee` or `retenue`.

### Status code mapping for UI

| Domain | Canonical codes (`statut_code` / client `statut`) | French labels | Compact (management `statut`) |
|---|---|---|---|
| Reservation | `en_attente`, `confirmee`, `en_cours`, `terminee`, `annulee` | En attente, Confirmée, En location, Terminée, Annulée | `enattente`, `confirmee`, `encours`, `terminee`, `annulee` |
| Caution | `en_attente`, `encaissee`, `retenue`, `restituee` | En attente, Encaissée, Retenue, Restituée | — |
| Penalty | `a_payer`, `payee` | À payer, Payée | — |
| Vehicle | `disponible`, `loue`, `maintenance` | Disponible, Loué, Maintenance | — |
| User | `client`, `employe`, `administrateur` | Client, Employé, Administrateur | — |

---

## 9. Quick Route Index

| # | Method | Path | Auth | Description |
|---|---|---|---|---|
| 1 | POST | `/api/register` | Public | Register client |
| 2 | POST | `/api/login` | Public | Login → JWT |
| 3 | GET | `/api/me` | Bearer | Current user |
| 4 | GET | `/api/vehicules` | Public | Search/list vehicles |
| 5 | GET | `/api/vehicules/{id}` | Public | Vehicle detail |
| 6 | GET | `/api/client/{id}/dashboard` | Client (self) | Client workspace |
| 7 | POST | `/api/client/{id}/reservations` | Client (self) | Create reservation |
| 8 | PATCH | `/api/client/{id}/reservations/{reservationId}` | Client (self) | Modify dates |
| 9 | POST | `/api/client/{id}/reservations/{reservationId}/annuler` | Client (self) | Cancel before start |
| 10 | POST | `/api/client/{id}/notifications/lire` | Client (self) | Mark notifications read |
| 11 | GET | `/api/employe/dashboard` | Employee/Admin | Employee dashboard |
| 12 | GET | `/api/employe/reservations` | Employee/Admin | All reservations |
| 13 | GET | `/api/employe/vehicules` | Employee/Admin | All vehicles |
| 14 | POST/PATCH | `/api/employe/reservations/{id}/confirmer` | Employee/Admin | Confirm pending |
| 15 | POST/PATCH | `/api/employe/reservations/{id}/refuser` | Employee/Admin | Refuse pending |
| 16 | POST/PATCH | `/api/employe/reservations/{id}/depart` | Employee/Admin | Record checkout |
| 17 | POST/PATCH | `/api/employe/reservations/{id}/retour` | Employee/Admin | Record return |
| 18 | GET | `/api/employe/calendrier` | Employee/Admin | Calendar events |
| 19 | GET | `/api/employe/clients` | Employee/Admin | List/filter clients |
| 20 | POST | `/api/employe/clients` | Employee/Admin | Create client |
| 21 | PATCH/PUT | `/api/employe/clients/{id}` | Employee/Admin | Update client |
| 22 | POST/PATCH | `/api/employe/clients/{id}/basculer` | Employee/Admin | Toggle client active |
| 23 | DELETE | `/api/employe/clients/{id}` | Employee/Admin | Delete client |
| 24 | POST/PATCH | `/api/employe/vehicules/{id}/entretenir` | Employee/Admin | Mark maintained |
| 25 | POST | `/api/employe/vehicules/{id}/signaler` | Employee/Admin | Report technical need |
| 26 | GET | `/api/admin/dashboard` | Admin | Admin dashboard |
| 27 | GET | `/api/admin/vehicules` | Admin | List vehicles |
| 28 | POST | `/api/admin/vehicules` | Admin | Create vehicle |
| 29 | GET | `/api/admin/vehicules/{id}` | Admin | Vehicle detail |
| 30 | PATCH/PUT | `/api/admin/vehicules/{id}` | Admin | Update vehicle |
| 31 | DELETE | `/api/admin/vehicules/{id}` | Admin | Delete vehicle |
| 32 | GET | `/api/admin/utilisateurs` | Admin | List/filter users |
| 33 | POST | `/api/admin/utilisateurs` | Admin | Create user |
| 34 | PATCH/PUT | `/api/admin/utilisateurs/{id}` | Admin | Update user |
| 35 | POST/PATCH | `/api/admin/utilisateurs/{id}/basculer` | Admin | Toggle user active |
| 36 | DELETE | `/api/admin/utilisateurs/{id}` | Admin | Delete user |
| 37 | GET | `/api/admin/categories` | Admin | List categories |
| 38 | POST | `/api/admin/categories` | Admin | Create category |
| 39 | PATCH/PUT | `/api/admin/categories/{id}` | Admin | Update category |
| 40 | DELETE | `/api/admin/categories/{id}` | Admin | Delete category |
| 41 | GET | `/api/admin/marques` | Admin | List brands |
| 42 | POST | `/api/admin/marques` | Admin | Create brand |
| 43 | PATCH/PUT | `/api/admin/marques/{id}` | Admin | Update brand |
| 44 | DELETE | `/api/admin/marques/{id}` | Admin | Delete brand |
| 45 | GET | `/api/admin/cautions` | Admin | List cautions |
| 46 | POST | `/api/admin/cautions` | Admin | Create caution |
| 47 | PATCH/PUT | `/api/admin/cautions/{id}` | Admin | Update caution |
| 48 | POST/PATCH | `/api/admin/cautions/{id}/statut` | Admin | Change caution status |
| 49 | DELETE | `/api/admin/cautions/{id}` | Admin | Delete caution |
| 50 | GET | `/api/admin/penalites` | Admin | List penalties |
| 51 | POST | `/api/admin/penalites` | Admin | Create penalty |
| 52 | PATCH/PUT | `/api/admin/penalites/{id}` | Admin | Update penalty |
| 53 | POST/PATCH | `/api/admin/penalites/{id}/statut` | Admin | Change penalty status |
| 54 | DELETE | `/api/admin/penalites/{id}` | Admin | Delete penalty |
| 55 | GET | `/api/admin/parametres` | Admin | Get settings |
| 56 | PATCH/PUT/POST | `/api/admin/parametres` | Admin | Update settings |
| 57 | POST/PATCH/PUT | `/api/admin/parametres/taux` | Admin | Update penalty rate (alias) |
| 58 | GET | `/api/admin/reservations` | Admin | List reservations |
| 59 | POST | `/api/admin/reservations` | Admin | Create reservation for client |
| 60 | PATCH/POST/PUT | `/api/admin/reservations/{id}/statut` | Admin | Change status |
| 61 | PATCH/PUT | `/api/admin/reservations/{id}` | Admin | Change status (body required) |
| 62 | DELETE | `/api/admin/reservations/{id}` | Admin | Delete reservation |

---

## 10. Frontend Integration Notes

- **Logout** only needs to clear the stored JWT (no server-side logout/blacklist route).
- **Authorization header** on every protected request: `Authorization: Bearer <token>`.
- **CORS** allows `GET, OPTIONS, POST, PUT, PATCH, DELETE` with `Content-Type` and `Authorization` headers.
- **Suggested fetch helper:**

```js
const API_BASE = import.meta.env.VITE_API_URL ?? "http://127.0.0.1:8012";

async function api(path, { method = "GET", body, token } = {}) {
  const res = await fetch(`${API_BASE}${path}`, {
    method,
    headers: {
      ...(body ? { "Content-Type": "application/json" } : {}),
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
    body: body ? JSON.stringify(body) : undefined,
  });
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    const err = new Error(data?.error ?? `HTTP ${res.status}`);
    err.status = res.status;
    err.errors = data?.errors;
    throw err;
  }
  return data;
}
```

- **Pending frontend wiring (not backend scope):**
  - `AdminDashboard.jsx` and `EmployeDashboard.jsx` still use mock data and do not call these APIs yet; logout is not wired; no route guards.
  - `DashboardClient.jsx` is wired; known frontend bugs: `Facture` references out-of-scope `utilisateur`/`tauxPenalite`; `Photo` uses `/cars/${v.image}.png` instead of `image_url`; unauthenticated `/DashboardClient` stays loading; `VehiculeDetail.jsx` JSX is truncated around line 215.
- **Related docs:** `backend/docs/API.md` is this reference; backend validation status and commands are in `PROGRESS.md`.
