<?php

namespace HiEvents\Http\Actions\Organizers\Ganap;

use HiEvents\DomainObjects\Enums\Role;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\Organizer\Payment\Ganap\DeleteGanapAccountHandler;
use Illuminate\Http\Response;

class DeleteGanapAccountAction extends BaseAction
{
    public function __construct(
        private readonly DeleteGanapAccountHandler $handler,
    ) {}

    public function __invoke(int $organizerId): Response
    {
        $this->isActionAuthorized($organizerId, OrganizerDomainObject::class, Role::ADMIN);

        $this->handler->handle($organizerId);

        return $this->deletedResponse();
    }
}
