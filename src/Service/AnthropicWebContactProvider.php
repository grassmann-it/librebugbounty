<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class AnthropicWebContactProvider
{
    public const MODEL = 'claude-haiku-5-5';
    public const SEARCHES = 2;
    public const OUTPUT = 3000;
    public const FETCHES = 2;
    private const REGISTERS = [
        'de'=>['handelsregister.de', 'unternehmensregister.de'],
        'at'=>['justizonline.gv.at'], 'ch'=>['zefix.ch'], 'nl'=>['kvk.nl'],
        'be'=>['kbopub.economie.fgov.be'], 'lu'=>['lbr.lu'], 'dk'=>['datacvr.virk.dk'],
        'se'=>['bolagsverket.se'], 'no'=>['brreg.no'], 'fi'=>['ytj.fi'],
        'is'=>['skatturinn.is'],
    ];

    private const REQUEST_SECONDS = 40;

    public function __construct(private readonly HttpClientInterface $client) {}

    public function search(string $domain, string $model, #[\SensitiveParameter] string $key, string $instruction, ?ContactResearchClaim $claim = null): array
    {
        $base = preg_replace('/^www\./', '', $domain);
        $registers = self::REGISTERS[substr(strrchr($base, '.'), 1)] ?? [];
        $allowed = [$base, ...$registers];
        // The fetch tool only opens URLs that appear in the conversation, so the start page is given as a URL.
        $messages = [['role'=>'user','content'=>'https://'.$domain.'/']];
        $blocks = [];
        $metering = ['input'=>0, 'cached'=>0, 'output'=>0, 'searches'=>0];
        // A server-tool turn may pause; the paused assistant content is sent back once to let it finish.
        for ($request = 1; ; ++$request) {
            $data = ContactResearchClaim::request($claim, self::REQUEST_SECONDS, fn () => $this->message($model, $key, $instruction, $messages, $allowed));
            if (isset($data['state'])) {
                return $data + ($request > 1 && $metering !== null ? ['usage'=>$metering] : []);
            }
            $usage = $data['usage'] ?? [];
            $searches = $usage['server_tool_use']['web_search_requests'] ?? 0;
            $input = $usage['input_tokens'] ?? null;
            $cached = $usage['cache_read_input_tokens'] ?? 0;
            $output = $usage['output_tokens'] ?? null;
            $valid = static fn (mixed $n): bool => is_int($n) && $n >= 0 && $n <= 1000000000;
            $metering = $metering !== null && $valid($input) && $valid($cached) && $valid($output) && $valid($searches)
                && ($usage['cache_creation_input_tokens'] ?? 0) === 0
                ? ['input'=>$metering['input'] + $input + $cached, 'cached'=>$metering['cached'] + $cached,
                    'output'=>$metering['output'] + $output, 'searches'=>$metering['searches'] + $searches] : null;
            $content = is_array($data['content'] ?? null) ? $data['content'] : [];
            $blocks = [...$blocks, ...$content];
            $stop = $data['stop_reason'] ?? null;
            if ($stop === 'end_turn') break;
            if ($stop === 'pause_turn' && $request === 1 && $content !== []) {
                $messages[] = ['role'=>'assistant','content'=>$content];
                continue;
            }
            // The reason is a fixed provider enum; it tells a token limit from a pause or a refusal.
            $reason = is_string($stop) && preg_match('/^[a-z_]{1,32}$/D', $stop) ? $stop : 'unknown';
            return ['state'=>'unknown', 'usage'=>$metering, 'diagnostic'=>'Anthropic did not finish the contact response ('
                .$reason.', '.(is_int($output) ? $output : '?').' output tokens, request '.$request.').'];
        }
        $text = [];
        $sources = [];
        $usedWebTool = false;
        $toolFailed = false;
        $errors = [];
        foreach ($blocks as $block) {
            $type = $block['type'] ?? '';
            if (in_array($type, ['web_search_tool_result','web_fetch_tool_result'], true)) {
                $content = $block['content'] ?? [];
                if (str_ends_with($content['type'] ?? '', '_error')) {
                    $toolFailed = $toolFailed || ($content['error_code'] ?? '') !== 'max_uses_exceeded';
                    // The error code is a fixed provider enum; it tells a refused URL from an unreachable page.
                    $code = is_string($content['error_code'] ?? null) && preg_match('/^[a-z_]{1,40}$/D', $content['error_code']) ? $content['error_code'] : 'unknown';
                    $errors[] = str_replace('_tool_result', '', $type).':'.$code;
                } elseif ($type === 'web_fetch_tool_result' && ($content['type'] ?? null) === 'web_fetch_result') {
                    $usedWebTool = true;
                    $sources[] = $content['url'] ?? null;
                } elseif ($type === 'web_search_tool_result' && is_array($content) && array_is_list($content)) {
                    $usedWebTool = true;
                    foreach ($content as $item) {
                        if (($item['type'] ?? null) === 'web_search_result') $sources[] = $item['url'] ?? null;
                    }
                }
            }
            if ($type !== 'text') continue;
            $text[] = $block['text'] ?? '';
            foreach ($block['citations'] ?? [] as $citation) {
                if (in_array($citation['type'] ?? '', ['web_search_result_location','web_fetch_result_location','char_location','page_location'], true)) {
                    $sources[] = $citation['url'] ?? null;
                }
            }
        }
        $consulted = [];
        $registerSources = [];
        // Every page of the site that a search or fetch returned counts as consulted, whatever its path; the page is read before use.
        foreach ($sources as $source) {
            $url = PublishedContactPage::sitePage($source, $domain);
            if ($url !== null) {
                $consulted[$url] = $url;
            } elseif (is_string($source) && strlen($source) <= 1000 && str_starts_with($source, 'https://')
                && in_array(preg_replace('/^www\./', '', ContactSourceEvidence::host($source) ?? ''), $registers, true)) {
                $registerSources[$source] = ['url'=>$source,'title'=>$source,'type'=>'operator_page'];
            }
        }
        $candidates = self::pages(trim(implode("\n", $text)));
        // One failed fetch does not void pages that a completed search or fetch still supports.
        if (!$usedWebTool || ($toolFailed && !$candidates)) {
            return ['state'=>'unknown', 'usage'=>$metering, 'diagnostic'=>'Anthropic did not complete the contact tools'
                .($errors ? ' ('.implode(', ', array_slice(array_unique($errors), 0, 3)).')' : ($usedWebTool ? '' : ' (no tool result)')).'.'];
        }
        if (!is_array($candidates) || !array_is_list($candidates)) {
            return ['state'=>'unknown', 'usage'=>$metering, 'diagnostic'=>'Invalid Anthropic contact pages JSON.'];
        }
        if ($candidates && !array_filter($candidates, static fn ($page) =>
            is_array($page) && isset($consulted[PublishedContactPage::sitePage($page['source'] ?? null, $domain)]))) {
            // Name the rejected page paths (public URLs of the researched site) so the cause can be told apart.
            $paths = array_map(static fn ($page): string => is_array($page) && is_string($page['source'] ?? null)
                ? substr((string) preg_replace('~^https?://[^/]+~', '', $page['source']), 0, 80) : '?', array_slice($candidates, 0, 3));
            return ['state'=>'unknown', 'usage'=>$metering, 'diagnostic'=>'Anthropic contact pages lacked an official tool source ('
                .implode(', ', $paths).'; '.count($consulted).' consulted).'];
        }
        return ['state'=>'completed', 'usage'=>$metering, 'candidates'=>$candidates, 'consulted'=>$consulted,
            'registers'=>array_slice(array_values($registerSources), 0, 4)];
    }

    /** The answer ends with the pages object, optionally fenced and after cited prose. */
    private static function pages(string $text): mixed
    {
        if (preg_match('/\x60{3}(?:json)?\s*(\{.*?\})\s*\x60{3}$/isD', $text, $fenced)) $text = $fenced[1];
        $pages = json_decode($text, true, 12)['pages'] ?? null;
        if ($pages !== null || !preg_match_all('/\{\s*"pages"\s*:/', $text, $starts, PREG_OFFSET_CAPTURE)) return $pages;
        $end = strrpos($text, '}');
        $start = end($starts[0])[1];
        return $end === false || $end < $start ? null : (json_decode(substr($text, $start, $end - $start + 1), true, 12)['pages'] ?? null);
    }

    /** @return array<string,mixed> the decoded message, or a settled state with a diagnostic */
    private function message(string $model, #[\SensitiveParameter] string $key, string $instruction, array $messages, array $allowed): array
    {
        $response = $this->client->request('POST', AnthropicMessages::BASE.'/messages', [
            'headers'=>AnthropicMessages::headers($key) + ['anthropic-beta'=>'web-fetch-2025-09-10'], 'max_redirects'=>0, 'proxy'=>'',
            'timeout'=>30, 'max_duration'=>self::REQUEST_SECONDS,
            'on_progress'=>static function (int $received, int $size): void {
                if (max($received, $size) > 262144) throw new \LengthException();
            },
            'json'=>[
                'model'=>$model, 'max_tokens'=>self::OUTPUT,
                'system'=>$instruction."\nUse the official registers only to verify the operator. Fetch at most two pages: the supplied start page, then the imprint or contact page it links. Give each page's exact URL as returned by the tools. After any source citations, finish with a JSON object containing a pages array. Each page has source, operator, email, person, role and boolean form.",
                'messages'=>$messages,
                'tools'=>[
                    ['type'=>'web_search_20250305','name'=>'web_search','max_uses'=>self::SEARCHES,'allowed_domains'=>$allowed],
                    ['type'=>'web_fetch_20250910','name'=>'web_fetch','max_uses'=>self::FETCHES,'max_content_tokens'=>6000,
                        'allowed_domains'=>$allowed,'citations'=>['enabled'=>true]],
                ],
            ],
        ]);
        try {
            $status = $response->getStatusCode();
            if (in_array($status, [400,401,403,404,422,429], true)) return ['state'=>'rejected', 'diagnostic'=>'HTTP '.$status];
            if ($status !== 200) return ['state'=>'unknown', 'diagnostic'=>'HTTP '.$status];
            $body = $response->getContent(false);
            if (strlen($body) > 262144 || str_contains($body, $key)) throw new \UnexpectedValueException();
            $data = json_decode($body, true, 48, JSON_THROW_ON_ERROR);
            if (($data['model'] ?? null) !== $model || ($data['role'] ?? null) !== 'assistant') throw new \UnexpectedValueException();
            unset($data['state']);
            return $data;
        } finally {
            $response->cancel();
        }
    }
}
