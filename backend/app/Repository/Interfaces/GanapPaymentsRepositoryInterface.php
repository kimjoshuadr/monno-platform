<?php

namespace HiEvents\Repository\Interfaces;

use HiEvents\DomainObjects\GanapPaymentDomainObject;

/**
 * @extends RepositoryInterface<GanapPaymentDomainObject>
 */
interface GanapPaymentsRepositoryInterface extends RepositoryInterface
{
    public function findFirstWhereForUpdate(array $where): ?GanapPaymentDomainObject;
}
