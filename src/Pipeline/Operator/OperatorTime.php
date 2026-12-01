<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

final class OperatorTime
{
    public static function stamp(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
