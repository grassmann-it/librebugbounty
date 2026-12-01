<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class EpcSepaList
{
    public const CURRENT_REF = 'epc409-09-v8.0';

    private function __construct(
        public string $ref,
        public string $sha256,
        public string $source,
        public string $issuedOn,
        private array $countries,
        private array $territories,
    ) {}

    public static function load(string $ref = self::CURRENT_REF): self
    {
        if (!preg_match('/^epc409-09-v[0-9]+\.[0-9]+$/D', $ref) || !is_file($path = __DIR__.'/resources/'.$ref.'.json')) {
            throw new \InvalidArgumentException('Unknown EPC country list revision.');
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('EPC country list is unreadable.');
        }
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if ($data['ref'] !== $ref) {
            throw new \UnexpectedValueException('EPC country list revision mismatch.');
        }

        return new self($ref, hash('sha256', $raw), $data['editionSource'], $data['issuedOn'], $data['countries'], $data['territories']);
    }

    public function contains(string $countryOrTerritory): bool
    {
        return in_array($countryOrTerritory, $this->countries, true) || isset($this->territories[$countryOrTerritory]);
    }
}
