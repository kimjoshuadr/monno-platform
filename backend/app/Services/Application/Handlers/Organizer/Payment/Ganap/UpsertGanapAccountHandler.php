<?php

namespace HiEvents\Services\Application\Handlers\Organizer\Payment\Ganap;

use HiEvents\DomainObjects\Generated\OrganizerGanapAccountDomainObjectAbstract;
use HiEvents\Repository\Interfaces\OrganizerGanapAccountsRepositoryInterface;

class UpsertGanapAccountHandler
{
    public function __construct(
        private readonly OrganizerGanapAccountsRepositoryInterface $accountsRepository,
    ) {}

    public function handle(
        int $organizerId,
        string $checkoutProjectUuid,
        ?string $checkoutSecret = null,
        ?string $webhookSecret = null,
    ): void {
        $attributes = array_filter([
            OrganizerGanapAccountDomainObjectAbstract::CHECKOUT_PROJECT_UUID => $checkoutProjectUuid,
            OrganizerGanapAccountDomainObjectAbstract::CHECKOUT_SECRET => $this->usableSecret($checkoutSecret),
            OrganizerGanapAccountDomainObjectAbstract::WEBHOOK_SECRET => $this->usableSecret($webhookSecret),
        ], static fn ($value) => $value !== null);

        $account = $this->accountsRepository->findFirstWhere([
            OrganizerGanapAccountDomainObjectAbstract::ORGANIZER_ID => $organizerId,
        ]);

        if ($account === null) {
            $this->accountsRepository->create([
                OrganizerGanapAccountDomainObjectAbstract::ORGANIZER_ID => $organizerId,
                ...$attributes,
            ]);

            return;
        }

        $this->accountsRepository->updateFromArray($account->getId(), $attributes);
    }

    private function usableSecret(?string $secret): ?string
    {
        if ($secret === null || trim($secret) === '') {
            return null;
        }

        return $secret;
    }
}
