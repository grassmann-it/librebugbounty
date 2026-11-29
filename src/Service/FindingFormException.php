<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class FindingFormException extends \InvalidArgumentException
{
    public function __construct(
        string $message,
        public readonly ?string $field = null,
        public readonly bool $conflict = false,
    ) {
        parent::__construct($message);
    }
}
