<?php

namespace HiEvents\Repository\Eloquent;

use HiEvents\DomainObjects\GanapPaymentDomainObject;
use HiEvents\Models\GanapPayment;
use HiEvents\Repository\Interfaces\GanapPaymentsRepositoryInterface;

/**
 * @extends BaseRepository<GanapPaymentDomainObject>
 */
class GanapPaymentsRepository extends BaseRepository implements GanapPaymentsRepositoryInterface
{
    protected function getModel(): string
    {
        return GanapPayment::class;
    }

    public function getDomainObject(): string
    {
        return GanapPaymentDomainObject::class;
    }

    public function findFirstWhereForUpdate(array $where): ?GanapPaymentDomainObject
    {
        return $this->runQuery(function () use ($where) {
            $this->applyConditions($where);

            return $this->handleSingleResult($this->model->lockForUpdate()->first());
        });
    }
}
