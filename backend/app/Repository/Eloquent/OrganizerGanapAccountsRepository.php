<?php

namespace HiEvents\Repository\Eloquent;

use HiEvents\DomainObjects\OrganizerGanapAccountDomainObject;
use HiEvents\Models\OrganizerGanapAccount;
use HiEvents\Repository\Interfaces\OrganizerGanapAccountsRepositoryInterface;

/**
 * @extends BaseRepository<OrganizerGanapAccountDomainObject>
 */
class OrganizerGanapAccountsRepository extends BaseRepository implements OrganizerGanapAccountsRepositoryInterface
{
    protected function getModel(): string
    {
        return OrganizerGanapAccount::class;
    }

    public function getDomainObject(): string
    {
        return OrganizerGanapAccountDomainObject::class;
    }
}
