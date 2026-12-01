<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Service\{ContactResearchQueue, DisclosureStageQueue, OpenAiWebContactProvider,
    ReportRoundCatalog, ReportRoundManualHandoff, StageMcpRoutes};
use App\Value\RegistrableDomain;
use Doctrine\DBAL\Connection;

final class McpStageJobs
{
    public function __construct(
        private readonly Connection $db,
        private readonly StageMcpRoutes $routes,
        private readonly ContactResearchQueue $research,
        private readonly DisclosureStageQueue $stages,
        private readonly OpenAiWebContactProvider $web,
    ) {}

    public function claim(string $role, int $now): ?array
    {
        if (!$this->routes->available() || $role === 'writer') return null;
        if ($role === 'research') {
            $revision = $this->routes->researchRevision();
            if ($revision === null) return null;
            $domains = $this->research->runningDomains($now);
            foreach ($this->db->iterateAssociative("SELECT j.id,j.hostname FROM contact_research_job j
                LEFT JOIN mcp_job_lease l ON l.job_id=j.id AND l.expires_at>:now
                WHERE j.provider='ai_web' AND j.state='queued' AND j.web_revision=:revision AND l.job_id IS NULL
                ORDER BY j.created_at,j.rowid", ['now'=>$now,'revision'=>$revision]) as $job) {
                if (isset($domains[RegistrableDomain::forHost($job['hostname']) ?? $job['hostname']])) continue;
                if ($handoff = $this->prepare($job['id'], 'research')) return $handoff;
            }
            return null;
        }

        $kind = $role === 'contact' ? 'contactDispatch' : 'cribrumDispatch';
        $path = '$.'.$kind;
        foreach ($this->db->iterateAssociative("SELECT json_extract(r.details,:id) AS id FROM disclosure_stage_run r
            LEFT JOIN mcp_job_lease l ON l.job_id=json_extract(r.details,:id) AND l.expires_at>:now
            WHERE r.state='running' AND json_type(r.details,:mcp)='text' AND l.job_id IS NULL
            ORDER BY r.updated_at,r.rowid", ['id'=>$path.'.id','mcp'=>$path.'.mcp','now'=>$now]) as $job) {
            if ($handoff = $this->prepare($job['id'], $kind)) return $handoff;
        }
        return null;
    }

    public function prepare(string $id, string $kind): ?array
    {
        $stage = DisclosureStageQueue::stageForJob($this->db, $id, $kind === 'research' ? 'ai_web' : $kind);
        if ($stage === null || $stage['state'] !== 'running') return null;
        if ($kind === 'research') {
            $job = $this->db->fetchAssociative('SELECT * FROM contact_research_job WHERE id=?', [$id]);
            if (!$job || $this->research->workerCase($job) === null) return null;
            $profile = $this->routes->profile(OpenAiWebContactProvider::SETTING);
            if ($profile === null || StageMcpRoutes::revision($profile) !== $job['web_revision']) return null;
            $instruction = OpenAiWebContactProvider::workerInstruction();
            $details = json_decode($stage['details'], true, flags: JSON_THROW_ON_ERROR);
            $input = ['hostname'=>$job['hostname'], 'language'=>$details['language']];
            $page = self::object(array_fill_keys(['source','operator','email','person','role','quote'], ['type'=>'string'])
                + ['form'=>['type'=>'boolean']]);
            $url = ['type'=>'string', 'maxLength'=>1000];
            $reportedPages = ['type'=>'array', 'maxItems'=>OpenAiWebContactProvider::MAX_REPORTED_PAGES];
            $shape = self::object([
                'pages'=>['type'=>'array', 'maxItems'=>OpenAiWebContactProvider::MAX_PAGES, 'items'=>$page],
                'search_report'=>self::object([
                    'queries'=>['type'=>'array', 'minItems'=>1, 'maxItems'=>1, 'items'=>['type'=>'string', 'minLength'=>1, 'maxLength'=>500]],
                    'result_urls'=>$reportedPages + ['items'=>$url],
                    'checked_pages'=>$reportedPages + ['items'=>self::object([
                        'url'=>$url, 'outcome'=>['enum'=>OpenAiWebContactProvider::REPORTED_FETCH_OUTCOMES],
                    ])],
                ]),
            ]);
            $binding = [$stage['id'], $stage['snapshot'], $job['case_binding']];
            $role = 'research';
        } else {
            $run = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$stage['id']]);
            $packet = $this->stages->workerDispatch(DisclosureStageQueue::decode($run), $kind);
            if ($packet === null) return null;
            ['profile'=>$profile, 'instruction'=>$instruction, 'input'=>$input] = $packet;
            $contact = $kind === 'contactDispatch';
            $role = $contact ? 'contact' : 'reviewer';
            $shape = $contact ? self::contactShape() : self::object([
                'additionalSuspicions'=>['type'=>'array', 'maxItems'=>6, 'items'=>['type'=>'object']],
                'feature'=>['type'=>['string','null']], 'parameters'=>['type'=>'array', 'items'=>['type'=>'string']],
            ]);
            $binding = [$stage['id'], $stage['snapshot'], $contact
                ? $packet['dispatch']['routeRevision'] : $packet['analysis']['revision']];
        }

        $text = ReportRoundManualHandoff::text($instruction, $input);
        $hash = hash('sha256', $text);
        $fingerprint = hash('sha256', ReportRoundCatalog::json([$id, $binding, StageMcpRoutes::revision($profile), $hash]));
        return compact('id', 'kind', 'role', 'profile', 'text', 'hash', 'fingerprint', 'shape', 'input') + ($kind === 'research'
            ? ['job'=>$job] : ['packet'=>$packet]);
    }

    public function verifyResearch(array $handoff, string $answer): array
    {
        return $this->web->verifyWorkerAnswer($handoff['input']['hostname'], $handoff['profile'],
            json_decode($answer, false, 12, JSON_THROW_ON_ERROR));
    }

    public function submit(array $handoff, string $answer, ?array $research): void
    {
        if ($handoff['kind'] === 'research') {
            $this->research->finishWorkerWeb($handoff['job'], $research);
        } else {
            $this->stages->finishWorkerDispatch($handoff['kind'], $handoff['packet'], $answer);
        }
    }

    private static function contactShape(): array
    {
        $contact = ['address'=>['type'=>'string'], 'channel'=>['enum'=>['email','form']], 'sourceRef'=>['type'=>'string']];
        return self::object([
            'primary'=>['anyOf'=>[self::object($contact + ['rationale'=>['type'=>'string']]), ['type'=>'null']]],
            'alternatives'=>['type'=>'array', 'maxItems'=>8, 'items'=>self::object($contact)],
            'cc'=>['type'=>'array', 'maxItems'=>4, 'items'=>self::object($contact)],
            'confidence'=>['type'=>'number','minimum'=>0,'maximum'=>1],
        ]);
    }

    private static function object(array $fields): array
    {
        return ['type'=>'object', 'properties'=>$fields, 'required'=>array_keys($fields), 'additionalProperties'=>false];
    }
}
