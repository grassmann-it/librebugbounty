<?php if ($available): ?>
<section class="contact-worker-activity" aria-labelledby="contact-workers-heading">
    <h3 id="contact-workers-heading"><?= $tr('Aktive Worker-Aufträge', 'Active worker jobs') ?></h3>
    <?php if (!$activeJobs): ?><p class="ai-hint"><?= $tr('Derzeit wartet oder läuft kein Auftrag.', 'No jobs are currently queued or running.') ?></p>
    <?php else: ?><ul class="contact-work-list">
    <?php foreach (array_slice($activeJobs,0,25) as $job):
        $href = '/findings/'.rawurlencode($job['finding_id']).($job['round_id'] ? '/report-rounds?round='.rawurlencode($job['round_id']) : '#kontakte');
        if ($job['task'] === 'workflow_rule') $href='/settings/ai/workflow-rules';
        $task = ['workflow_rule'=>$tr('Ablaufregel','Workflow rule'),'security_txt'=>'security.txt','hunter'=>'Hunter.io','ai_web'=>$tr('KI-Webrecherche','AI web research'),'writer'=>'Writer','review'=>'Review','revision'=>$tr('Überarbeitung','Revision')][$job['task']] ?? $job['task'];
    ?>
        <li class="contact-worker-job"><a class="ai-text-link" href="<?= $escape($href) ?>"><?= $escape($job['hostname']) ?></a>
            <span><?= $escape($task) ?><?= $job['model'] ? ' · '.$escape($job['model']) : '' ?></span>
            <strong><?= $job['state']==='running' ? $tr('Läuft','Running') : $tr('Wartet','Queued') ?></strong></li>
    <?php endforeach; ?></ul>
    <?php if (count($activeJobs)>25): ?><p class="ai-hint"><?= $tr('Die ersten 25 Aufträge werden angezeigt.', 'Showing the first 25 jobs.') ?></p><?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
