<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\DetecterRetardsMessage;
use App\Service\PenaliteService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class DetecterRetardsMessageHandler
{
    public function __construct(
        private readonly PenaliteService $penaliteService,
    ) {
    }

    public function __invoke(DetecterRetardsMessage $message): void
    {
        $this->penaliteService->detecterRetards();
    }
}
