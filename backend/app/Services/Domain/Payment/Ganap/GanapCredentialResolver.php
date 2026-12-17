<?php

namespace HiEvents\Services\Domain\Payment\Ganap;

use HiEvents\DomainObjects\Generated\OrganizerGanapAccountDomainObjectAbstract;
use HiEvents\DomainObjects\OrganizerGanapAccountDomainObject;
use HiEvents\Exceptions\Ganap\GanapPaymentUnavailableException;
use HiEvents\Repository\Interfaces\OrganizerGanapAccountsRepositoryInterface;

class GanapCredentialResolver
{
    public function __construct(
        private readonly OrganizerGanapAccountsRepositoryInterface $accountsRepository,
    ) {}

    public function accountFor(int $organizerId): ?OrganizerGanapAccountDomainObject
    {
        return $this->accountsRepository->findFirstWhere([
            OrganizerGanapAccountDomainObjectAbstract::ORGANIZER_ID => $organizerId,
        ]);
    }

    public function isConfigured(int $organizerId): bool
    {
        return $this->accountFor($organizerId)?->isConfigured() ?? false;
    }

    /**
     * @throws GanapPaymentUnavailableException
     */
    public function checkoutAccount(int $organizerId): OrganizerGanapAccountDomainObject
    {
        $account = $this->accountFor($organizerId);

        if ($account === null || ! $account->isConfigured()) {
            throw new GanapPaymentUnavailableException(
                __('This organizer has not connected Ganap yet, so Ganap payments are unavailable.')
            );
        }

        return $account;
    }

    public function webhookSecret(int $organizerId): ?string
    {
        $account = $this->accountFor($organizerId);

        return $account?->isConfigured() ? $account->getWebhookSecret() : null;
    }
}
