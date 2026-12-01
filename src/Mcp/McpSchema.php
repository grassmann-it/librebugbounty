<?php

declare(strict_types=1);

namespace App\Mcp;

final class McpSchema
{
    public static function tools(array $grants): array
    {
        $id = self::string('[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}', 36);
        if (($grants['profile'] ?? null) === 'worker') return self::workerTools($id);
        $list = ['cursor'=>self::string('[a-f0-9]{48}', 48), 'limit'=>self::integer(1, 100) + ['default'=>25]];
        $timestamp = self::string('[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z', 20);
        $tools = [
            'lbb_queue_status'=>['Read current disclosure runs and blockers.', [], [
                'stage'=>self::integer(1, 5), 'reason'=>self::string('[a-z][a-z0-9_]{0,63}', 64),
                'min_age_minutes'=>self::integer(0, 5256000),
            ] + $list],
            'lbb_work_list'=>['Find cases by work kind and readiness.', [
                'kind'=>self::choices('review', 'write', 'contact', 'cribrum', 'error_lead'),
            ], ['eligibility'=>self::choices('ready', 'blocked', 'all') + ['default'=>'ready']] + $list],
            'lbb_case_get'=>['Read case, draft or contact metadata.', ['case_id'=>$id],
                ['view'=>self::choices('summary', 'draft', 'contact') + ['default'=>'summary']]],
            'lbb_cost_summary'=>['Read cost bookings in a half-open UTC interval.', ['from'=>$timestamp, 'until'=>$timestamp],
                ['group_by'=>self::choices('provider', 'client', 'session') + ['default'=>'provider']]],
            'lbb_worker_status'=>['Read queued and running jobs and recorded worker heartbeats.', [], $list],
        ];
        if (!$grants['worker_status']) {
            unset($tools['lbb_worker_status']);
        }
        return self::definitions($tools, readOnly: true);
    }

    private static function workerTools(array $id): array
    {
        $lease = ['job_id'=>$id, 'lease'=>self::string('[a-f0-9]{64}', 64)];
        $tools = [
            'lbb_job_claim'=>['Claim an approved CLI disclosure or report job and return its handoff.', [
                'role'=>self::choices('writer', 'reviewer', 'research', 'contact'),
            ], ['limit'=>self::integer(1, 1) + ['default'=>1]]],
            'lbb_job_heartbeat'=>['Extend the lease for a claimed job.', $lease, []],
            'lbb_job_submit'=>['Validate and store the CLI answer for a claimed job.', $lease + [
                'answer'=>['anyOf'=>[['type'=>'string', 'maxLength'=>262144], ['type'=>'object']]],
            ], []],
            'lbb_job_release'=>['Return a claimed job to the queue.', $lease + [
                'reason'=>['type'=>'string','minLength'=>1,'maxLength'=>500],
            ], []],
        ];
        return self::definitions($tools, readOnly: false);
    }

    private static function definitions(array $tools, bool $readOnly): array
    {
        foreach ($tools as $name => [$description, $required, $optional]) {
            $tools[$name] = [
                'name'=>$name, 'description'=>$description, 'inputSchema'=>self::object($required, $optional),
                'outputSchema'=>['type'=>'object'],
                'annotations'=>['readOnlyHint'=>$readOnly, 'destructiveHint'=>false, 'idempotentHint'=>$readOnly, 'openWorldHint'=>false],
            ];
        }
        return $tools;
    }

    public static function validate(mixed $input, array $schema): mixed
    {
        if (isset($schema['anyOf'])) {
            foreach ($schema['anyOf'] as $alternative) {
                try {
                    return self::validate($input, $alternative);
                } catch (McpFault) {
                    // Try the next accepted input shape.
                }
            }
            throw new McpFault('invalid_arguments');
        }
        $valid = match ($schema['type']) {
            'object' => $input instanceof \stdClass,
            'string' => is_string($input) && mb_strlen($input) <= ($schema['maxLength'] ?? 64)
                && mb_strlen($input) >= ($schema['minLength'] ?? 0) && !str_contains($input, "\0")
                && (!isset($schema['pattern']) || preg_match('~'.$schema['pattern'].'~D', $input) === 1)
                && (!isset($schema['enum']) || in_array($input, $schema['enum'], true)),
            'integer' => is_int($input) && $input >= $schema['minimum'] && $input <= $schema['maximum'],
        };
        if (!$valid) throw new McpFault('invalid_arguments');
        if ($schema['type'] !== 'object' || !isset($schema['properties'])) return $input;

        $provided = get_object_vars($input);
        if (array_diff(array_keys($provided), array_keys((array)$schema['properties']))
            || array_diff($schema['required'], array_keys($provided))) throw new McpFault('invalid_arguments');
        $result = [];
        foreach ($schema['properties'] as $key => $field) {
            if (array_key_exists($key, $provided)) {
                $result[$key] = self::validate($provided[$key], $field);
            } elseif (array_key_exists('default', $field)) {
                $result[$key] = $field['default'];
            }
        }
        return $result;
    }

    private static function object(array $required, array $optional): array
    {
        return ['type'=>'object', 'properties'=>(object)($required + $optional), 'required'=>array_keys($required), 'additionalProperties'=>false];
    }

    private static function integer(int $min, int $max): array
    {
        return ['type'=>'integer', 'minimum'=>$min, 'maximum'=>$max];
    }

    private static function string(string $pattern, int $max): array
    {
        return ['type'=>'string', 'pattern'=>'^'.$pattern.'$', 'maxLength'=>$max];
    }

    private static function choices(string ...$choices): array
    {
        return ['type'=>'string', 'enum'=>$choices];
    }
}
