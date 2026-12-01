<?php

declare(strict_types=1);

namespace App\Service;

final class ContactResearchCooldown extends \DomainException
{
    public function __construct(public readonly \DateTimeImmutable $retryAt)
    {
        parent::__construct('Die Recherche kann ab {time} wiederholt werden.');
    }

    public function notice(UiTranslator $i18n): string
    {
        return $i18n->trans($this->getMessage(), ['time' => $i18n->formatDateTime($this->retryAt, true)]);
    }
}
