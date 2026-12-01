<?php

namespace App\Cribrum;

final readonly class ObservationInput
{
    public function __construct(
        public string $url,
        public ?string $rawHtml,
        public ?string $domText,
        public ?string $contentType,
        public ?int $httpStatus,
        public ?string $finalUrl,
        public ?string $payload,
        public ?string $expectedEvidence,
        public bool $dialogSeen,
        public ?string $dialogText,
        public array $coverage = [],
    ) {
        if ($rawHtml !== null && strlen($rawHtml) > 1048576) {
            throw new \InvalidArgumentException('Raw HTML exceeds the Cribrum input limit.');
        }
        if ($domText !== null && strlen($domText) > 524288) {
            throw new \InvalidArgumentException('DOM text exceeds the Cribrum input limit.');
        }
    }

    public static function textFromHtml(string $raw): string
    {
        return trim(Detector\CheckedRegex::replace('/\s+/u', ' ', html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** @return array{raw:?string,dom_text:?string} Raw HTTP evidence is independent of the current browser document. */
    public function serverRepresentations(): array
    {
        $localUrl = preg_match('~^(?:(?:chrome|edge)-error://|about:(?:neterror|certerror|blocked)(?:[?#]|$))~i', $this->finalUrl ?? '') === 1;
        $localDom = $localUrl || (($this->httpStatus === null || $this->rawHtml === null) && self::browserErrorText($this->domText));
        $localRaw = $this->httpStatus === null && ($localUrl || self::browserErrorText($this->rawHtml));

        return ['raw' => $localRaw ? null : $this->rawHtml, 'dom_text' => $localDom ? null : $this->domText];
    }

    private static function browserErrorText(?string $text): bool
    {
        return $text !== null && preg_match(
            '~\b(?:net::ERR_[A-Z0-9_]+|ERR_(?:(?:CONNECTION|NAME|ADDRESS|CERT|INTERNET|NETWORK|PROXY|TUNNEL|SSL)_[A-Z0-9_]+|TIMED_OUT|EMPTY_RESPONSE|ABORTED|FAILED))\b|chrome-error://chromewebdata\b|\bThis (?:site|page) can(?:\x27|’|&#39;|&rsquo;)t be reached\b|Diese Website ist nicht erreichbar~i',
            $text,
        ) === 1;
    }

    public static function fromArray(array $data): self
    {
        $string = static function (mixed $value, string $name): ?string {
            if ($value === null) return null;
            if (!is_string($value)) throw new \InvalidArgumentException($name.' must be a string.');
            return $value;
        };
        $status = $data['httpStatus'] ?? null;
        if ($status !== null && (!is_int($status) || $status < 100 || $status > 599)) {
            throw new \InvalidArgumentException('httpStatus is invalid.');
        }

        return new self(
            is_string($data['url'] ?? null) ? $data['url'] : throw new \InvalidArgumentException('url is required.'),
            $string($data['rawHtml'] ?? null, 'rawHtml'),
            $string($data['domText'] ?? null, 'domText'),
            $string($data['contentType'] ?? null, 'contentType'),
            $status,
            $string($data['finalUrl'] ?? null, 'finalUrl'),
            $string($data['payload'] ?? null, 'payload'),
            $string($data['expectedEvidence'] ?? null, 'expectedEvidence'),
            ($data['dialogSeen'] ?? false) === true,
            $string($data['dialogText'] ?? null, 'dialogText'),
            is_array($data['coverage'] ?? []) ? ($data['coverage'] ?? []) : throw new \InvalidArgumentException('coverage must be an array.'),
        );
    }

    public function toArray(): array
    {
        return [
            'url' => $this->url,
            'rawHtml' => $this->rawHtml,
            'domText' => $this->domText,
            'contentType' => $this->contentType,
            'httpStatus' => $this->httpStatus,
            'finalUrl' => $this->finalUrl,
            'payload' => $this->payload,
            'expectedEvidence' => $this->expectedEvidence,
            'dialogSeen' => $this->dialogSeen,
            'dialogText' => $this->dialogText,
            ...($this->coverage === [] ? [] : ['coverage' => $this->coverage]),
        ];
    }
}
