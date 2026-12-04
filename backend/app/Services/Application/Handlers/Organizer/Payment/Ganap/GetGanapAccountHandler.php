<?php

namespace HiEvents\Services\Application\Handlers\Organizer\Payment\Ganap;

use HiEvents\DomainObjects\Generated\OrganizerGanapAccountDomainObjectAbstract;
use HiEvents\DomainObjects\OrganizerGanapAccountDomainObject;
use HiEvents\Helper\Url;
use HiEvents\Repository\Interfaces\OrganizerGanapAccountsRepositoryInterface;

/**
 * The organizer's view of their Ganap project. Secrets are only ever reported
 * as present or absent: they are stored encrypted and never handed back.
 */
class GetGanapAccountHandler
{
    public function __construct(
        private readonly OrganizerGanapAccountsRepositoryInterface $accountsRepository,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(int $organizerId): array
    {
        $account = $this->accountsRepository->findFirstWhere([
            OrganizerGanapAccountDomainObjectAbstract::ORGANIZER_ID => $organizerId,
        ]);

        return $this->present($account, $organizerId);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(?OrganizerGanapAccountDomainObject $account, int $organizerId): array
    {
        return [
            'configured' => $account?->isConfigured() ?? false,
            'checkout_project_uuid' => $account?->getCheckoutProjectUuid(),
            'has_checkout_secret' => $this->hasSecret($account?->getCheckoutSecret()),
            'has_webhook_secret' => $this->hasSecret($account?->getWebhookSecret()),
            'webhook_url' => Url::getApiUrl('public/webhooks/ganap/'.$organizerId),
        ];
    }

    private function hasSecret(?string $secret): bool
    {
        return $secret !== null && trim($secret) !== '';
    }
}
