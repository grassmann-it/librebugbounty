<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class AiModelImport
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_MODELS = 2000;

    public function __construct(private readonly HttpClientInterface $client) {}

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('#^[A-Za-z0-9][A-Za-z0-9_.:@/+\-]{0,159}$#D', $id) === 1;
    }

    public static function parse(string $text): array
    {
        if (strlen($text) > self::MAX_BYTES) throw new \DomainException('size');
        $text = trim(str_starts_with($text, "\xef\xbb\xbf") ? substr($text, 3) : $text);
        if ($text === '') throw new \DomainException('models');
        if (str_starts_with($text, '{') || str_starts_with($text, '[')) {
            $json = json_decode($text, true, 48);
            if (!is_array($json)) throw new \DomainException('models');
            $rows = $json['data'] ?? $json['models'] ?? $json;
            if (!is_array($rows) || !array_is_list($rows)) throw new \DomainException('models');
        } else {
            $rows = preg_split('/\R/', $text, -1, PREG_SPLIT_NO_EMPTY);
        }
        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row) && in_array($row['visibility'] ?? null, ['hide','hidden'], true)) continue;
            $id = is_array($row) ? ($row['id'] ?? $row['slug'] ?? $row['name'] ?? null) : $row;
            if (is_string($id)) $id = trim($id);
            if (!self::validId($id)) throw new \DomainException('models');
            $ids[$id] = $id;
            if (count($ids) > self::MAX_MODELS) throw new \DomainException('size');
        }
        if (!$ids) throw new \DomainException('models');
        return array_values($ids);
    }

    public function fetch(string $base, #[\SensitiveParameter] string $key): array
    {
        $response = null;
        $status = 0;
        try {
            $claude = $base === AnthropicMessages::BASE;
            $auth = $claude ? ['headers'=>AnthropicMessages::headers($key)] : ['auth_bearer'=>$key, 'headers'=>['Accept'=>'application/json']];
            $response = $this->client->request('GET', $base.($claude ? '/models?limit=1000' : '/models'), $auth + [
                'proxy'=>'', 'max_redirects'=>0,
                'timeout'=>8, 'max_duration'=>15, 'on_progress'=>static function (int $got, int $size): void {
                    if (max($got, $size) > self::MAX_BYTES) throw new \LengthException();
                },
            ]);
            $status = $response->getStatusCode();
            if ($status !== 200) throw new \RuntimeException();
            $data = $response->getContent(false);
            if (!str_starts_with(ltrim($data), '{') || str_contains($data, $key)) throw new \RuntimeException();
            $models = self::parse($data);
            foreach ($models as $model) if (str_contains($model, $key)) throw new \RuntimeException();
            return $models;
        } catch (\Throwable) {
            throw new \DomainException($base === CommandCodeAdapter::BASE ? CommandCodeAdapter::error($status) : 'fetch');
        } finally { $response?->cancel(); }
    }

    public function fetchNanoGpt(#[\SensitiveParameter] string $key): array
    {
        return NanoGptAdapter::fetchCatalog($this->client, $key);
    }
}
