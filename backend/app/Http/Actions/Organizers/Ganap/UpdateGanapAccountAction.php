<?php

namespace HiEvents\Http\Actions\Organizers\Ganap;

use HiEvents\DomainObjects\Enums\Role;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\Request\Organizer\Ganap\UpsertGanapAccountRequest;
use HiEvents\Services\Application\Handlers\Organizer\Payment\Ganap\GetGanapAccountHandler;
use HiEvents\Services\Application\Handlers\Organizer\Payment\Ganap\UpsertGanapAccountHandler;
use Illuminate\Http\JsonResponse;

class UpdateGanapAccountAction extends BaseAction
{
    public function __construct(
        private readonly UpsertGanapAccountHandler $upsertHandler,
        private readonly GetGanapAccountHandler $getHandler,
    ) {}

    public function __invoke(int $organizerId, UpsertGanapAccountRequest $request): JsonResponse
    {
        $this->isActionAuthorized($organizerId, OrganizerDomainObject::class, Role::ADMIN);

        $this->upsertHandler->handle(
            organizerId: $organizerId,
            checkoutProjectUuid: (string) $request->validated('checkout_project_uuid'),
            checkoutSecret: $request->validated('checkout_secret'),
            webhookSecret: $request->validated('webhook_secret'),
        );

        return $this->jsonResponse($this->getHandler->handle($organizerId), wrapInData: true);
    }
}
