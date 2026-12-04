<?php

namespace HiEvents\DomainObjects;

class OrganizerGanapAccountDomainObject extends Generated\OrganizerGanapAccountDomainObjectAbstract
{
    public function isConfigured(): bool
    {
        return $this->hasValue($this->getCheckoutProjectUuid())
            && $this->hasValue($this->getCheckoutSecret())
            && $this->hasValue($this->getWebhookSecret());
    }

    private function hasValue(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
