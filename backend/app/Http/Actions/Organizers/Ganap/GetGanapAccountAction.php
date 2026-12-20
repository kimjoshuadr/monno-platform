<?php

namespace HiEvents\Http\Actions\Organizers\Ganap;

use HiEvents\DomainObjects\Enums\Role;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\Organizer\Payment\Ganap\GetGanapAccountHandler;
use Illuminate\Http\JsonResponse;

class GetGanapAccountAction extends BaseAction
{
    public function __construct(
        private readonly GetGanapAccountHandler $handler,
    ) {}

    public function __invoke(int $organizerId): JsonResponse
    {
        $this->isActionAuthorized($organizerId, OrganizerDomainObject::class, Role::ADMIN);

        return $this->jsonResponse($this->handler->handle($organizerId), wrapInData: true);
    }
}
