<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Message planifié par le Scheduler : détecte les locations en cours dont la
 * date de fin prévue est dépassée et enregistre / met à jour leur pénalité.
 */
final class DetecterRetardsMessage
{
}
