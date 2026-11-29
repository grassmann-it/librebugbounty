<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class IntakeReceiptGone extends \RuntimeException
{
}
