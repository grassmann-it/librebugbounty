<?php

declare(strict_types=1);

namespace App\Service;

final class LegacyEmailTemplateSentences
{
    public const PLURAL_PATH_CAUSE = 'xss_cause_path_plural';

    public const DIGESTS = [
        'de' => [
            'operator_forwarding' => '9a0c102b7206486dbb44682f29e84c2c0468326f03ee91e5c1bdc479dd65dd12',
            'xss_cause_path' => 'bfc43e098a1ea7f9cd3f9be8f4efe34d47318730a8f7e4a2846564ee25c5de25',
            self::PLURAL_PATH_CAUSE => 'ca371dbbfd1877909bab951af20b4ca86d818da6abde67cef77c68f516393a1c',
            'bsi_securitytxt_guide' => '8a74bd6e93cfcad2feb2ef4edb3c06e7870664657968c560aee0cabe8ae2d7be',
        ],
        'en' => [
            'operator_forwarding' => 'dc69f27b463deb90ea142c2f6f309405b9b7f48b42a7f3753b0a70c7cca1f894',
            self::PLURAL_PATH_CAUSE => '6ffeda93370b9b63a4fa77151475b7e8aee11513b9a95e4a23b318d91d3fe36d',
        ],
    ];

    /** @param array<string, array<string, string>> $digests */
    public function __construct(private readonly ?string $path, private readonly array $digests = self::DIGESTS) {}

    public function load(string $language): array
    {
        $digests = $this->digests[$language] ?? [];
        if ($this->path === null || !$digests || !is_file($this->path)) return [];
        $json = @file_get_contents($this->path, length: 16385);
        if ($json === false || strlen($json) > 16384) return [];
        $data = json_decode($json, true, 8);
        if (!is_array($data)) return [];

        $sentences = [];
        foreach ($digests as $id => $digest) {
            $sentence = is_array($data[$id] ?? null) ? ($data[$id][$language] ?? null) : null;
            if (is_string($sentence) && hash_equals($digest, hash('sha256', $sentence))) {
                $sentences[$id] = $sentence;
            }
        }
        return $sentences;
    }
}
