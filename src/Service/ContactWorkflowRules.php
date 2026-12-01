<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Uid\Uuid;

/** Rules schedule local work against an approved snapshot. Only the existing provider queues dispatch it. */
final class ContactWorkflowRules
{
    private const COMPONENTS = ['', 'xss_confirmed', 'sql_error_observation', 'sqli_suspected', 'information_disclosure'];

    public function __construct(private readonly Connection $db, private readonly FindingRepository $findings,
        private readonly ContactWorklist $list, private readonly ContactBoardBatch $batch,
        private readonly ReportRoundCatalog $catalog, private readonly ReportRoundAdapter $adapter,
        #[AutowireServiceClosure(DisclosureStageQueue::class)] private readonly ?\Closure $stageQueue = null) {}

    public function available(): bool
    {
        return (bool)$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='contact_workflow_receipt'");
    }

    public function stagedRulesAvailable(): bool
    {
        return (bool)$this->db->fetchOne("SELECT 1 FROM pragma_table_info('contact_workflow_rule') WHERE name='target_stage'");
    }

    public function cribrumOptionAvailable(): bool
    {
        return (bool)$this->db->fetchOne("SELECT 1 FROM pragma_table_info('contact_workflow_rule') WHERE name='cribrum_ai'");
    }

    public function rules(): array
    {
        return $this->available() ? $this->db->fetchAllAssociative('SELECT * FROM contact_workflow_rule ORDER BY priority,id') : [];
    }

    public function revision(): string
    {
        return hash('sha256', ReportRoundCatalog::json(array_column($this->rules(), 'revision')));
    }

    public function recent(): array
    {
        return $this->available() ? $this->db->fetchAllAssociative('SELECT rule_name,hostname,finding_id,trigger,action,state,message,round_id,created_at
            FROM contact_workflow_receipt ORDER BY rowid DESC LIMIT 15') : [];
    }

    public function save(array $input): string
    {
        if (!$this->available()) throw new \DomainException('rules_unavailable');
        $filters = $this->filters($input);
        $name = trim($this->field($input, 'name'));
        $priority = filter_var($this->field($input, 'priority'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>999]]);
        $trigger = $this->field($input, 'trigger');
        $action = $this->field($input, 'action');
        $staged = $this->stagedRulesAvailable();
        $target = $this->field($input, 'target_stage');
        if ($staged && $target !== '') $action = 'security';
        if ($name === '' || !mb_check_encoding($name,'UTF-8') || mb_strlen($name)>100 || preg_match('/[\x00-\x1F\x7F]/', $name)
            || $priority===false || !in_array($trigger,$staged ? ['auto','machine','manual'] : ['auto','manual'],true) || !in_array($action,['stage','security','draft','prepare'],true)) {
            throw new \DomainException('invalid_rule');
        }
        $data = $filters + ['name'=>$name, 'priority'=>$priority, 'trigger'=>$trigger, 'action'=>$action,
            'enabled'=>(int)($this->field($input,'enabled')==='1'), 'profile'=>'', 'language'=>'', 'catalog'=>'', 'live'=>0, 'estimate'=>0, 'label'=>''];
        if ($staged) {
            $target = $target === '' ? (in_array($action,['draft','prepare'],true) ? '3' : '1') : $target;
            $mode = $this->field($input, 'gmail_mode') ?: 'batch';
            if (!in_array($target, ['1','2','3','4','5'], true) || !in_array($mode, ['auto','batch'], true)) {
                throw new \DomainException('invalid_rule');
            }
            $data += ['target_stage'=>(int)$target,'gmail_mode'=>$mode];
            if ($this->cribrumOptionAvailable()) {
                $data['cribrum_ai'] = (int)($this->field($input, 'cribrum_ai') === '1');
            }
            foreach (SettingsService::STAGE_COSTS as $key => [, $min, $max]) {
                $value = $this->field($input, $key);
                if ($value !== '' && (!ctype_digit($value) || (int)$value < $min || (int)$value > $max)) throw new \DomainException('invalid_rule');
                $data[$key] = $value === '' ? null : (int)$value;
            }
        }
        if (in_array($action,['draft','prepare'],true)) {
            $profile = $this->field($input,'profile');
            $quote = $this->writerQuote($profile);
            if (!hash_equals($quote['catalog'], $this->field($input,'catalog'))) throw new \DomainException('stale_catalog');
            $language = $this->field($input,'language');
            if (!in_array($language,['de','en'],true)) throw new \DomainException('invalid_writer');
            if ($quote['live'] && $this->field($input,'live')!=='1') throw new \DomainException('live_consent');
            $data = array_replace($data, ['profile'=>$profile, 'language'=>$language, 'catalog'=>$quote['signature'],
                'live'=>(int)$quote['live'], 'estimate'=>$quote['estimate'], 'label'=>$quote['label']]);
        }
        return $this->db->transactional(function () use ($input,$data): string {
            $this->lock();
            $id = $this->field($input, 'id');
            if ($id==='') {
                $nonce = $this->field($input,'create_id');
                if ($nonce!=='' && !Uuid::isValid($nonce)) throw new \DomainException('invalid_rule');
                $id = $nonce ?: (string)Uuid::v7();
                $existing = $this->db->fetchAssociative('SELECT * FROM contact_workflow_rule WHERE id=?',[$id]);
                if ($existing) {
                    foreach ($data as $field=>$value) {
                        if ((string)$existing[$field] !== (string)$value) throw new \DomainException('stale_rule');
                    }
                    return $id;
                }
                if ((int)$this->db->fetchOne('SELECT count(*) FROM contact_workflow_rule') >= 100) throw new \DomainException('invalid_rule');
                $this->db->insert('contact_workflow_rule', ['id'=>$id,'revision'=>(string)Uuid::v7()]+$data);
            } else {
                $this->change($id, $this->field($input,'revision'), ['revision'=>(string)Uuid::v7()]+$data);
            }
            return $id;
        });
    }

    public function disable(string $id, string $revision): void
    {
        if (!$this->available()) throw new \DomainException('rules_unavailable');
        $this->db->transactional(function () use ($id,$revision): void {
            $this->lock();
            $this->change($id,$revision,['enabled'=>0,'revision'=>(string)Uuid::v7()]);
        });
    }

    /** Re-enables a paused rule unchanged. Writer rules keep their approved quote or must be saved again. */
    public function enable(string $id, string $revision): void
    {
        if (!$this->available()) throw new \DomainException('rules_unavailable');
        $this->db->transactional(function () use ($id,$revision): void {
            $this->lock();
            $rule = $this->db->fetchAssociative('SELECT * FROM contact_workflow_rule WHERE id=? AND revision=?',[$id,$revision]);
            if (!$rule) throw new \DomainException('stale_rule');
            if (in_array($rule['action'],['draft','prepare'],true)
                && !hash_equals((string)$rule['catalog'], $this->writerQuote((string)$rule['profile'])['signature'])) {
                throw new \DomainException('stale_catalog');
            }
            $this->change($id,$revision,['enabled'=>1,'revision'=>(string)Uuid::v7()]);
        });
    }

    private function change(string $id, string $revision, array $fields): void
    {
        if (!$this->db->update('contact_workflow_rule', $fields, ['id'=>$id,'revision'=>$revision])) throw new \DomainException('stale_rule');
        $this->db->executeStatement("UPDATE contact_workflow_receipt SET state='skipped',message=? WHERE rule_id=? AND state='queued'",
            ['Die Regel wurde geändert oder deaktiviert.', $id]);
    }

    /** Counts the currently eligible board members matching these proposed filters, without enqueuing them. */
    public function preview(array $input): array
    {
        if (!$this->available()) throw new \DomainException('rules_unavailable');
        $filters = $this->filters($input);
        $review = ContactWorklist::boardVerifiedSql($this->db);
        if (($input['trigger'] ?? '')==='auto') $review .= ' AND '.AssessmentHistoryProjection::confirmedManuallySql($this->db);
        if (($input['trigger'] ?? '')==='machine') {
            $machine = \App\Pipeline\FindingState\ClaimStateProjection::machineEvidenceSql($this->db);
            $review = "json_extract($machine, '$.claim.state')='confirmed'";
        }
        $rows = $this->db->executeQuery("SELECT f.id, d.hostname FROM contact_work_item w
            JOIN finding f ON f.id=w.finding_id JOIN domain d ON d.id=f.domain_id
            JOIN finding_report_current p ON p.finding_id=f.id AND p.is_current=1 AND p.gate='eligible'
            WHERE $review AND (:suffix='' OR lower(rtrim(d.hostname,'.')) LIKE :pattern)
              AND (:component='' OR EXISTS(SELECT 1 FROM json_each(p.snapshot_json,'$.components') WHERE json_extract(value,'$.code')=:component))
            ORDER BY d.hostname, f.id", ['suffix'=>$filters['tld'],'pattern'=>'%.'.$filters['tld'],'component'=>$filters['component']]);
        $total = 0;
        $hosts = [];
        foreach ($rows->iterateAssociative() as $row) {
            if (!ContactWorklist::openForFirstContact($this->db, $row['id'])) continue;
            if ($total < 3) $hosts[] = $row['hostname'];
            ++$total;
        }
        return ['total'=>$total,'hosts'=>$hosts];
    }

    public function hasAutoRules(string $trigger = 'auto'): bool
    {
        return $this->available() && (bool)$this->db->fetchOne('SELECT 1 FROM contact_workflow_rule WHERE enabled=1 AND trigger=? LIMIT 1', [$trigger]);
    }

    public function stagedRule(Finding $finding, string $trigger, bool $requireConfirmation = true): ?array
    {
        $stages = $this->stages();
        if (!$stages?->available()) return null;
        $basis = $stages->basis($finding);
        if ($requireConfirmation && (!$basis || !($basis[$trigger === 'machine' ? 'machine' : 'human'] ?? false))) return null;
        return $this->matching($trigger, ['hostname'=>strtolower(rtrim($finding->getDomain()->getHostname(),'.')),
            'components'=>$basis['components'] ?? []]);
    }

    public function afterMachineConfirmation(Finding $finding): void
    {
        if (!$this->hasAutoRules('machine')) return;
        $this->afterReview($finding, trigger: 'machine');
    }

    /** Called after the new human verdict and projection are stored, inside their transaction. */
    public function afterReview(Finding $finding, ?int $target = null, string $trigger = 'auto'): void
    {
        $stages = $this->stages();
        if ($stages?->available()) {
            if ($target === 0) return;
            $rule = $this->stagedRule($finding, $trigger);
            $target ??= $rule ? (int)$rule['target_stage'] : null;
            if ($target !== null) {
                try {
                    $stages->enqueue($finding, $target, $rule);
                } catch (\DomainException $error) {
                    if (!in_array($error->getMessage(), ['case_ineligible','duplicate'], true)) throw $error;
                }
            }
            return;
        }
        if (!$this->hasAutoRules()) return;
        $this->db->transactional(function () use ($finding): void {
            $this->lock();
            $case = $this->context($finding, 'auto');
            if (!$case) return;
            $rule = $this->matching('auto',$case);
            if ($rule && $this->list->add($finding->getId())) $this->schedule($rule,$case);
        });
    }

    public function applyManual(array $ids, array $cases, string $rulesRevision): array
    {
        if (!$this->available()) throw new \DomainException('rules_unavailable');
        if (!$ids || count($ids)>25 || array_filter($ids,static fn ($id)=>!is_string($id) || !Uuid::isValid($id))) {
            throw new \DomainException('Bitte zwischen einem und 25 Fällen auswählen.');
        }
        return $this->db->transactional(function () use ($ids,$cases,$rulesRevision): array {
            $this->lock();
            if (!hash_equals($this->revision(),$rulesRevision)) throw new \DomainException('Die Regeln wurden geändert. Bitte das Board neu laden.');
            $results = [];
            foreach (array_unique($ids) as $id) {
                $finding = $this->findings->find($id);
                $case = $finding instanceof Finding && $this->list->contains($id) ? $this->context($finding,'manual') : null;
                if (!$case || !$this->unchanged($case,$cases[$id] ?? [])) {
                    $results[$id] = ['ok'=>false, 'message'=>'Fall geändert oder für Erstkontakt nicht freigegeben.', 'round'=>null];
                    continue;
                }
                $rule = $this->matching('manual',$case);
                $results[$id] = $rule ? $this->schedule($rule,$case) : ['ok'=>false, 'message'=>'Keine passende manuelle Regel.', 'round'=>null];
            }
            return $results;
        });
    }

    private function context(Finding $finding, string $trigger): ?array
    {
        $id = $finding->getId();
        if (!ContactWorklist::openForFirstContact($this->db,$id)) return null;
        $review = $trigger==='auto' ? AssessmentHistoryProjection::confirmedManuallySql($this->db) : ContactWorklist::boardVerifiedSql($this->db);
        $row = $this->db->fetchAssociative("SELECT p.snapshot_sha256, p.snapshot_json, COALESCE(r.revision,'none') AS revision
            FROM finding f JOIN finding_report_current p ON p.finding_id=f.id AND p.is_current=1 AND p.gate='eligible'
            LEFT JOIN finding_contact_route r ON r.finding_id=f.id WHERE f.id=? AND $review", [$id]);
        if (!$row || !hash_equals($row['snapshot_sha256'],hash('sha256',$row['snapshot_json']))) return null;
        $snapshot = json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
        if (($snapshot['gate'] ?? '')!=='eligible') return null;
        $binding = ContactDiscoveryService::bindingFor($this->db,$finding);
        return ['finding_id'=>$id, 'hostname'=>$binding['domain'], 'binding'=>$binding['fingerprint'],
            'snapshot'=>$row['snapshot_sha256'], 'revision'=>$row['revision'], 'components'=>array_column($snapshot['components'],'code')];
    }

    private function unchanged(array $case, mixed $expected): bool
    {
        if (!is_array($expected)) return false;
        foreach (['hostname','binding','snapshot','revision'] as $field) {
            if (!is_string($expected[$field] ?? null) || !hash_equals($case[$field],$expected[$field])) return false;
        }
        return true;
    }

    private function matching(string $trigger, array $case): ?array
    {
        foreach ($this->db->fetchAllAssociative('SELECT * FROM contact_workflow_rule WHERE enabled=1 AND trigger=? ORDER BY priority,id',[$trigger]) as $rule) {
            if ($rule['tld']!=='' && !str_ends_with($case['hostname'],'.'.$rule['tld'])) continue;
            if ($rule['component']==='' || in_array($rule['component'],$case['components'],true)) return $rule;
        }
        return null;
    }

    private function schedule(array $rule, array $case): array
    {
        $stages = $this->stages();
        if ((int)($rule['target_stage'] ?? 0) > 0 && $stages?->available()) {
            $finding = $this->findings->find($case['finding_id']);
            try {
                $stages->enqueue($finding, (int)$rule['target_stage'], $rule);
                return ['ok'=>true,'message'=>'Regelauftrag eingereiht.','round'=>null];
            } catch (\DomainException) {
                return ['ok'=>false,'message'=>'Fall geändert oder für Erstkontakt nicht freigegeben.','round'=>null];
            }
        }
        $id = (string)Uuid::v7();
        $state = $rule['action']==='stage' ? 'done' : 'queued';
        $message = $state==='done' ? 'Fall vorgemerkt.' : 'Regelauftrag eingereiht.';
        $changed = $this->db->executeStatement("INSERT INTO contact_workflow_receipt
            (id,rule_id,rule_revision,rule_name,finding_id,hostname,binding,snapshot,revision,trigger,action,state,message,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING", [
                $id,$rule['id'],$rule['revision'],$rule['name'],$case['finding_id'],$case['hostname'],$case['binding'],$case['snapshot'],
                $case['revision'],$rule['trigger'],$rule['action'],$state,$message,time(),
            ]);
        if ($changed) return ['ok'=>true,'message'=>$message,'round'=>null];
        $receipt = $this->db->fetchAssociative("SELECT id,state,message,round_id FROM contact_workflow_receipt
            WHERE finding_id=? AND snapshot=? AND action=? AND (state IN ('queued','done') OR (rule_revision=? AND binding=? AND revision=?))
            ORDER BY (state IN ('queued','done')) DESC,rowid DESC LIMIT 1", [
                $case['finding_id'],$case['snapshot'],$rule['action'],$rule['revision'],$case['binding'],$case['revision'],
            ]);
        if ($receipt['state']==='skipped' && $rule['trigger']==='manual') {
            // An explicit new click can retry a withdrawn local handoff. Provider-level receipts still govern actual retries.
            $this->db->update('contact_workflow_receipt', ['state'=>$state,'message'=>$message,'created_at'=>time()], ['id'=>$receipt['id']]);
            return ['ok'=>true,'message'=>$message,'round'=>null];
        }
        return ['ok'=>$receipt['state']!=='skipped','message'=>$receipt['message'],'round'=>$receipt['round_id']];
    }

    public function pending(): bool
    {
        return $this->available() && (bool)$this->db->fetchOne("SELECT 1 FROM contact_workflow_receipt WHERE state='queued' LIMIT 1");
    }

    /** The claim, revalidation and enqueue are local SQLite writes in the same transaction. */
    public function once(): ?array
    {
        if (!$this->available()) return null;
        return $this->db->transactional(function (): ?array {
            $this->lock();
            $job = $this->db->fetchAssociative("SELECT * FROM contact_workflow_receipt WHERE state='queued' ORDER BY created_at,rowid LIMIT 1");
            if (!$job) return null;
            $rule = $this->db->fetchAssociative('SELECT * FROM contact_workflow_rule WHERE id=? AND revision=? AND enabled=1', [$job['rule_id'],$job['rule_revision']]);
            $finding = $this->findings->find($job['finding_id']);
            $case = $finding instanceof Finding && $this->list->contains($job['finding_id']) ? $this->context($finding,$job['trigger']) : null;
            $result = ['ok'=>false, 'message'=>'Fall oder Regel ist nicht mehr aktuell.', 'round'=>null];
            if ($rule && $case && $this->unchanged($case,$job)) {
                try {
                    if ((int)($rule['target_stage'] ?? 0) > 0 && $this->stages()?->available()) {
                        $result = $this->schedule($rule, $case);
                    } else {
                        $action = match ($rule['action']) { 'draft'=>'drafts', 'prepare'=>'prepare', default=>'research' };
                        $options = ['mode'=>'security'];
                        if ($action!=='research') {
                            $quote = $this->writerQuote($rule['profile']);
                            if (!hash_equals($rule['catalog'],$quote['signature'])) throw new \DomainException('stale_catalog');
                            $options += ['profile'=>$rule['profile'], 'language'=>$rule['language'], 'live'=>(string)$rule['live'],
                                'catalog'=>$quote['catalog']];
                        }
                        $id = $job['finding_id'];
                        $result = $this->batch->run($action,[$id],[$id=>$case],$options)[$id];
                    }
                } catch (\DomainException) {
                    $result['message'] = 'Regelausführung gesperrt. Fall, Writer-Tarif und Budget prüfen.';
                }
            }
            $state = $result['ok'] ? 'done' : 'skipped';
            $this->db->update('contact_workflow_receipt',['state'=>$state,'message'=>$result['message'],'round_id'=>$result['round']],['id'=>$job['id']]);
            return ['job'=>$job['id'],'state'=>$state];
        });
    }

    /** Bind the chosen account, model, instruction, tariff and spending ceiling across future reviews. */
    private function writerQuote(string $id): array
    {
        try { $registry = $this->catalog->read(); }
        catch (\DomainException) { throw new \DomainException('stale_catalog'); }
        $profile = $registry['profiles'][$id] ?? null;
        if (!$profile || !in_array('writer',$profile['roles'],true)
            || ReportRoundCatalog::availability($profile,$this->adapter->ready($profile),$registry['budget'])!=='ready') {
            throw new \DomainException('invalid_writer');
        }
        return ['catalog'=>hash('sha256',ReportRoundCatalog::json($registry)),
            'signature'=>hash('sha256',ReportRoundCatalog::json([$profile,$registry['budget'],ReportRoundAdapter::VERSION])),
            'live'=>$profile['connection']['protocol']!=='fake', 'label'=>$profile['model'].' · '.$profile['connection']['host'],
            'estimate'=>ReportRoundCatalog::estimate($profile)];
    }

    private function filters(array $input): array
    {
        $tld = strtolower(trim($this->field($input,'tld')));
        if (str_starts_with($tld,'.')) $tld = substr($tld,1);
        if ($tld!=='' && !preg_match('/^(?:[a-z]{2,63}|xn--[a-z0-9-]{2,58}[a-z0-9])$/D',$tld)) throw new \DomainException('invalid_tld');
        $component = $this->field($input,'component');
        if (!in_array($component,self::COMPONENTS,true)) throw new \DomainException('invalid_component');
        return ['tld'=>$tld,'component'=>$component];
    }

    private function field(array $input, string $key): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) && !is_int($value)) throw new \DomainException('invalid_rule');
        return (string)$value;
    }

    private function lock(): void
    {
        $this->db->executeStatement('UPDATE contact_workflow_rule SET enabled=enabled WHERE 0');
    }

    private function stages(): ?DisclosureStageQueue
    {
        return $this->stageQueue !== null && $this->stagedRulesAvailable() ? ($this->stageQueue)() : null;
    }
}
