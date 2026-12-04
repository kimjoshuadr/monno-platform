<?php

namespace HiEvents\Services\Application\Handlers\Organizer\Payment\Ganap;

use HiEvents\DomainObjects\Generated\OrganizerGanapAccountDomainObjectAbstract;
use HiEvents\Repository\Interfaces\OrganizerGanapAccountsRepositoryInterface;

class DeleteGanapAccountHandler
{
    public function __construct(
        private readonly OrganizerGanapAccountsRepositoryInterface $accountsRepository,
    ) {}

    public function handle(int $organizerId): void
    {
        $this->accountsRepository->deleteWhere([
            OrganizerGanapAccountDomainObjectAbstract::ORGANIZER_ID => $organizerId,
        ]);
    }
}
