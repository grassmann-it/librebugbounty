#!/usr/bin/env php
<?php

declare(strict_types=1);

const PHRASE_WORDS = 8;

function gitOutput(string $root, array $arguments): string
{
    $process = proc_open(['git', '-C', $root, ...$arguments], [
        ['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w'],
    ], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start Git.');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $output === false) throw new RuntimeException('Cannot read the Git index or its blobs.');
    return $output;
}

/** Yield normalized eight-word windows and their starting line. */
function phrases(string $text): Generator
{
    $words = $lines = [];
    foreach (preg_split('/\r\n|\n|\r/', $text) as $index => $line) {
        $line = strtr($line, ['\r' => ' ', '\n' => ' ', '\t' => ' ', '\/' => '/']);
        $line = preg_replace_callback('/(?:\\\\u[0-9a-f]{4})+/i', static fn (array $match): string =>
            json_decode('"'.$match[0].'"') ?? $match[0], $line);
        $line = mb_strtolower(html_entity_decode(mb_scrub($line, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
        preg_match_all('~https?://[^\s<>"„“”\[\]{}()]+|[\p{L}\p{M}\p{N}]+~u', $line, $tokens);
        foreach ($tokens[0] as $word) {
            if (str_starts_with($word, 'http://') || str_starts_with($word, 'https://')) {
                $words = $lines = [];
                continue;
            }
            $words[] = $word;
            $lines[] = $index + 1;
            if (count($words) === PHRASE_WORDS) {
                yield implode(' ', $words) => $lines[0];
                array_shift($words);
                array_shift($lines);
            }
        }
    }
}

$root = dirname(__DIR__);
$profileDirectory = $root.'/storage/private-style';
$staged = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--staged') {
        $staged = true;
    } elseif (str_starts_with($argument, '--profiles=') && strlen($argument) > strlen('--profiles=')) {
        $profileDirectory = substr($argument, strlen('--profiles='));
    } else {
        fwrite(STDERR, "Usage: php bin/check-private-style.php [--staged] [--profiles=directory]\n");
        exit(2);
    }
}

$files = glob(rtrim($profileDirectory, '/').'/*.json');
if ($files === []) exit(0);

try {
    if ($files === false) throw new RuntimeException('Cannot list local profile JSON files.');
    $privatePhrases = [];
    foreach ($files as $file) {
        $content = @file_get_contents($file);
        if ($content === false) throw new RuntimeException('Cannot read a local profile JSON file.');
        $profile = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($profile)) throw new RuntimeException('Expected an object or an array in local profile JSON.');
        array_walk_recursive($profile, static function (mixed $value) use (&$privatePhrases): void {
            if (!is_string($value)) return;
            foreach (phrases($value) as $phrase => $line) $privatePhrases[$phrase] = true;
        });
    }
    if ($privatePhrases === []) exit(0);

    $hits = false;
    $entries = explode("\0", gitOutput($root, ['ls-files', '--stage', '-z']));
    foreach ($entries as $entry) {
        if ($entry === '') continue;
        [$metadata, $path] = explode("\t", $entry, 2);
        [$mode, $blob, $stage] = explode(' ', $metadata);
        if ($mode === '160000') continue; // The submodule records a commit, not file content.
        if ($staged) {
            if ($stage !== '0') throw new RuntimeException('Resolve index conflicts before checking staged files.');
            $content = gitOutput($root, ['cat-file', 'blob', $blob]);
        } else {
            $absolutePath = $root.'/'.$path;
            if (!is_link($absolutePath) && !is_file($absolutePath)) continue;
            $content = is_link($absolutePath) ? @readlink($absolutePath) : @file_get_contents($absolutePath);
            if ($content === false) throw new RuntimeException('Cannot read a tracked file from the worktree.');
        }
        $reported = [];
        foreach (phrases($content) as $phrase => $line) {
            if (isset($privatePhrases[$phrase]) && !isset($reported[$line])) {
                $reported[$line] = $hits = true;
                fwrite(STDERR, addcslashes($path, "\0..\37\177").':'.$line."\n");
            }
        }
    }
    exit($hits ? 1 : 0);
} catch (JsonException) {
    fwrite(STDERR, "Invalid local profile JSON.\n");
    exit(2);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(2);
}
