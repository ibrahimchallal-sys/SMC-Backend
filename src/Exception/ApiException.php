<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Exception métier générique portant un code HTTP, convertie en réponse JSON
 * par les contrôleurs.
 */
class ApiException extends \RuntimeException
{
    public function __construct(string $message, private readonly int $statusCode = 422)
    {
        parent::__construct($message);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
