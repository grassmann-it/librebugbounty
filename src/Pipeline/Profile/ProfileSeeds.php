<?php

declare(strict_types=1);

namespace App\Pipeline\Profile;

/** Shipped templates. The route aliases describe desired bindings for the routing layer. */
final class ProfileSeeds
{
    private const KEYS = ['probe', 'contacts', 'reviewed-text', 'reviewed-gmail', 'continued-xss'];

    /** @return array<string, \stdClass> */
    public function all(): array
    {
        $directory = dirname(__DIR__, 3).'/resources/pipeline/profiles';
        $profiles = [];
        foreach (self::KEYS as $key) {
            $json = file_get_contents($directory.'/'.$key.'.json');
            $profile = $json === false ? null : json_decode($json, false, 16, JSON_THROW_ON_ERROR);
            if (!$profile instanceof \stdClass || ($profile->key ?? null) !== $key) {
                throw new \UnexpectedValueException('Invalid pipeline template '.$key);
            }
            $profiles[$key] = $profile;
        }

        return $profiles;
    }
}
