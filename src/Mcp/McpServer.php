<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Doctrine\SqliteConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class McpServer
{
    private const LEGACY = '2025-11-25';
    private const MODERN = '2026-07-28';
    private const VERSION_KEY = 'io.modelcontextprotocol/protocolVersion';
    private const INFO = ['name'=>'librebugbounty', 'version'=>'1.0.0'];
    private const MAX_FRAME = 262144;
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    private bool $initialized = false;
    private bool $ready = false;
    private array $pages = [];

    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $entities,
        private readonly McpReads $reads,
        private readonly McpJobs $jobs,
    ) {}

    public function serve(McpAccess $access): void
    {
        $audit = new McpAudit($access, (string)Uuid::v7());
        while (($frame = fgets(STDIN, self::MAX_FRAME + 2)) !== false) {
            if (strlen($frame) > self::MAX_FRAME) {
                while (!str_ends_with($frame, "\n") && ($frame = fgets(STDIN, self::MAX_FRAME + 2)) !== false) {}
                $this->send($this->error(null, -32700, 'Message too large'));
                continue;
            }
            try {
                $message = json_decode($frame, false, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $this->send($this->error(null, -32700, 'Parse error'));
                continue;
            }
            try {
                $reply = $this->handle($message, $access, $audit);
            } finally {
                // Doctrine entities can change in the Board or a worker between messages.
                $this->entities->clear();
            }
            if ($reply !== null) $this->send($reply);
        }
    }

    private function handle(mixed $message, McpAccess $access, McpAudit $audit): ?array
    {
        if (!$message instanceof \stdClass || ($message->jsonrpc ?? null) !== '2.0'
            || !is_string($message->method ?? null)
            || (property_exists($message, 'id') && !is_int($message->id) && !is_string($message->id))) {
            return $this->error(null, -32600, 'Invalid request');
        }
        $id = $message->id ?? null;
        $method = $message->method;
        $params = $message->params ?? new \stdClass();
        if (!$params instanceof \stdClass || (property_exists($message, 'params') && $message->params === null)) {
            return $id === null ? null : $this->error($id, -32602, 'Invalid params');
        }
        $known = ['initialize','notifications/initialized','ping','server/discover','tools/list','tools/call'];
        $label = in_array($method, $known, true) ? $method : 'unknown_method';
        $inputHash = hash('sha256', json_encode($params, self::JSON));
        $receipt = (string) Uuid::v7();
        try {
            $audit->record($label, $inputHash, 'received', $receipt);
            $grants = $access->grants();
        } catch (\Throwable) {
            try { $audit->record($label, $inputHash, 'access_unavailable', $receipt); } catch (\Throwable) {}
            return $id === null ? null : $this->error($id, -32000, 'Access or audit unavailable');
        }

        if ($id === null) {
            try {
                $audit->record($label, $inputHash, 'notification', $receipt);
                if ($method === 'notifications/initialized' && $this->initialized) $this->ready = true;
            } catch (\Throwable) {
                // Notifications have no JSON-RPC reply.
            }
            return null;
        }

        $meta = $params->_meta ?? null;
        $requested = $meta instanceof \stdClass ? ($meta->{self::VERSION_KEY} ?? null) : null;
        $modern = $requested === self::MODERN;
        $capabilities = ['tools'=>(object)[]];
        $reply = match (true) {
            $method === 'initialize' && !$this->initialized && !$modern => $this->initialize($id, $params, $capabilities),
            ($method === 'server/discover' || $requested !== null) && !$modern =>
                $this->error($id, -32022, 'Unsupported protocol version', ['supported'=>[self::MODERN, self::LEGACY]]),
            $method === 'server/discover' => $this->result($id, [
                'supportedVersions'=>[self::MODERN, self::LEGACY], 'capabilities'=>$capabilities,
            ]),
            $method === 'ping' => $this->result($id, []),
            !$modern && !$this->ready => $this->error($id, -32002, 'Server not initialized'),
            $method === 'tools/list' => $this->result($id, ['tools'=>array_values(McpSchema::tools($grants))]),
            $method === 'tools/call' => $this->call($id, $params, $grants, $audit, $receipt),
            default => $this->error($id, -32601, 'Method not found'),
        };
        if ($modern && array_key_exists('result', $reply)) {
            $reply['result'] = (object)(['resultType'=>'complete', '_meta'=>['io.modelcontextprotocol/serverInfo'=>self::INFO]]
                + (array)$reply['result']);
        }
        try {
            $audit->record($label, $inputHash, isset($reply['error']) ? 'rejected' : 'complete', $receipt);
        } catch (\Throwable) {
            return $this->error($id, -32000, 'Audit unavailable');
        }
        return $reply;
    }

    private function initialize(int|string $id, \stdClass $params, array $capabilities): array
    {
        if (!is_string($params->protocolVersion ?? null) || !(($params->capabilities ?? null) instanceof \stdClass)
            || !(($params->clientInfo ?? null) instanceof \stdClass) || !is_string($params->clientInfo->name ?? null)
            || !is_string($params->clientInfo->version ?? null)) {
            return $this->error($id, -32602, 'Invalid initialize params');
        }
        $this->initialized = true;
        $version = in_array($params->protocolVersion, [self::LEGACY, '2025-06-18'], true) ? $params->protocolVersion : self::LEGACY;
        return $this->result($id, ['protocolVersion'=>$version, 'capabilities'=>$capabilities, 'serverInfo'=>self::INFO]);
    }

    private function call(int|string $id, \stdClass $params, array $grants, McpAudit $audit, string $receipt): array
    {
        $name = $params->name ?? null;
        if (!is_string($name)) return $this->error($id, -32602, 'Invalid tool name');
        $tools = McpSchema::tools($grants);
        if (!isset($tools[$name])) {
            try {
                $label = isset(McpSchema::tools(['profile'=>'worker'])[$name]) ? $name : 'tools/call';
                $audit->record($label, hash('sha256', json_encode($params, self::JSON)), 'tool_unavailable', $receipt);
            } catch (\Throwable) {
                return $this->error($id, -32000, 'Audit unavailable');
            }
            return $this->error($id, -32602, 'Tool unavailable');
        }
        $hash = hash('sha256', json_encode($params->arguments ?? null, self::JSON));
        try {
            $audit->record($name, $hash, 'received', $receipt);
            $args = McpSchema::validate(property_exists($params, 'arguments') ? $params->arguments : new \stdClass(), $tools[$name]['inputSchema']);
            $hash = hash('sha256', json_encode($args, self::JSON));
            $data = ($grants['profile'] ?? null) === 'worker'
                ? $this->jobs->call($name, $args, $grants, $audit->session, $receipt)
                : SqliteConnection::readTransactional($this->db, fn (): array => $this->read($name, $args, $grants));
            $data += ['receipt_id'=>$receipt, 'session_id'=>$audit->session];
        } catch (\Throwable $error) {
            $code = McpFault::codeFor($error);
            $data = ['status'=>'error', 'code'=>$code, 'retryable'=>in_array($code, ['database_busy','cursor_expired'], true),
                'receipt_id'=>$receipt, 'session_id'=>$audit->session];
        }
        try {
            $audit->record($name, $hash, $data['code'] ?? $data['status'] ?? 'read', $receipt);
        } catch (\Throwable) {
            return $this->error($id, -32000, 'Audit unavailable');
        }
        return $this->toolResult($id, $data);
    }

    private function read(string $tool, array $args, array $grants): array
    {
        if ($tool === 'lbb_case_get') return $this->reads->case($args);
        if ($tool === 'lbb_cost_summary') return $this->reads->costs($args, $grants);
        $cursor = $args['cursor'] ?? null;
        unset($args['cursor']);
        $scope = hash('sha256', json_encode([$tool, $args, $grants], self::JSON));
        $now = time();
        foreach ($this->pages as $key => $page) {
            if ($page['expires'] <= $now) unset($this->pages[$key]);
        }
        if ($cursor !== null) {
            $page = $this->pages[$cursor] ?? null;
            if ($page === null || !hash_equals($page['scope'], $scope)) throw new McpFault('cursor_expired');
            ['result'=>$result, 'offset'=>$offset, 'expires'=>$expires] = $page;
        } else {
            $result = match ($tool) {
                'lbb_queue_status' => $this->reads->queue($args),
                'lbb_work_list' => $this->reads->work($args),
                'lbb_worker_status' => $this->reads->worker(),
            };
            if (count($result['items']) > 5000) throw new McpFault('narrow_filter_required');
            $offset = 0;
            $expires = $now + 120;
        }
        $next = $offset + $args['limit'];
        $nextCursor = null;
        if ($next < count($result['items'])) {
            $nextCursor = bin2hex(random_bytes(24));
            $this->pages[$nextCursor] = compact('scope', 'result', 'expires') + ['offset'=>$next];
            if (count($this->pages) > 16) array_shift($this->pages);
        }
        return ['items'=>array_slice($result['items'], $offset, $args['limit']), 'next_cursor'=>$nextCursor] + $result;
    }

    private function toolResult(int|string $id, array $data): array
    {
        return $this->result($id, [
            'structuredContent'=>(object)$data,
            'content'=>[['type'=>'text', 'text'=>json_encode($data, self::JSON)]],
            'isError'=>isset($data['code']),
        ]);
    }

    private function error(int|string|null $id, int $code, string $message, array $data = []): array
    {
        return ['jsonrpc'=>'2.0', 'id'=>$id, 'error'=>compact('code', 'message') + ($data === [] ? [] : ['data'=>$data])];
    }

    private function result(int|string $id, array $result): array
    {
        return ['jsonrpc'=>'2.0', 'id'=>$id, 'result'=>(object)$result];
    }

    private function send(array $reply): void
    {
        $bytes = json_encode($reply, self::JSON | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        $offset = 0;
        while ($offset < strlen($bytes)) {
            $written = @fwrite(STDOUT, substr($bytes, $offset));
            if ($written === false || $written === 0) throw new McpFault('transport_closed');
            $offset += $written;
        }
        fflush(STDOUT);
    }
}
