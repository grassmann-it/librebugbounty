<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{CaseEmailQueue, ContactWorkflowRules, UiTranslator};
use App\Service\StudioView;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};
use Symfony\Component\Uid\Uuid;

final class ContactWorkflowRuleController
{
    private const PATH = '/settings/ai/workflow-rules';

    #[Route(self::PATH, name: 'contact_workflow_rules', methods: ['GET', 'POST'])]
    public function page(Request $request, ContactWorkflowRules $workflow, CaseEmailQueue $emails, UiTranslator $i18n, CsrfTokenManagerInterface $csrf): Response
    {
        $locale = $i18n->locale();
        $tr = static fn (string $de, string $en) => $locale === 'de' ? $de : $en;
        $components = [
            '' => $tr('Alle Befundtypen','All finding types'),
            'xss_confirmed' => $tr('Bestätigtes XSS','Confirmed XSS'),
            'sql_error_observation' => $tr('Beobachteter SQL-Fehler','Observed SQL error'),
            'sqli_suspected' => $tr('Ungetesteter SQLi-Verdacht','Untested SQLi suspicion'),
            'information_disclosure' => $tr('Offenlegung von Informationen','Information disclosure'),
        ];
        $triggers = ['manual'=>$tr('Manuell auf dem Board','Manual on the board'), 'auto'=>$tr('Automatisch nach Review','Automatically after review')];
        $actions = [
            'stage'=>$tr('Auf dem Kontaktboard vormerken','Add to the contact board'),
            'security'=>$tr('security.txt recherchieren','Look up security.txt'),
            'draft'=>$tr('Writer-Entwurf einreihen','Queue a writer draft'),
            'prepare'=>$tr('security.txt recherchieren und Writer-Entwurf einreihen','Look up security.txt and queue a writer draft'),
        ];

        $status = 200;
        $notice = $error = $preview = null;
        $available = $workflow->available();
        $stagedRules = $workflow->stagedRulesAvailable();
        $cribrumOption = $stagedRules && $workflow->cribrumOptionAvailable();
        if ($stagedRules) {
            $triggers['auto'] = $i18n->trans('stages.trigger_human');
            $triggers['machine'] = $i18n->trans('stages.trigger_machine');
        }
        $rules = $available ? $workflow->rules() : [];
        $recent = $available ? $workflow->recent() : [];
        $writers = $available ? $emails->writerChoices() : ['catalog'=>'','default'=>'','options'=>[]];
        $budget = $writers['budget'] ?? null;
        $form = ['id'=>'','revision'=>'','create_id'=>(string)Uuid::v7(),'name'=>'','priority'=>'100','enabled'=>'1','component'=>'','tld'=>'',
            'action'=>'stage','trigger'=>'manual','language'=>$locale,'profile'=>$writers['default'],'live'=>''];
        if ($stagedRules) $form += ['target_stage'=>'1','gmail_mode'=>'batch','hunter_credits'=>'','web_microusd'=>''];
        if ($cribrumOption) $form['cribrum_ai'] = '';
        $editor = !$rules;
        try {
            if ($request->isMethod('POST')) {
                $fields = $request->request;
                if (!$csrf->isTokenValid(new CsrfToken('contact_workflow_rules', $fields->getString('_token')))) {
                    return new Response($tr('Das Formular ist abgelaufen. Lade die Regeln neu.', 'The form expired. Reload the rules page.'), 403, ['Cache-Control'=>'no-store']);
                }
                if (!$available) throw new \DomainException('rules_unavailable');
                $intent = $fields->getString('intent');
                if ($intent === 'disable') {
                    $workflow->disable($fields->getString('id'), $fields->getString('revision'));
                    return new RedirectResponse(self::PATH.'?saved=paused', 303, ['Cache-Control'=>'no-store']);
                }
                $editor = true;
                foreach (array_keys($form) as $key) $form[$key] = $fields->getString($key);
                if ($intent === 'preview') {
                    $preview = $workflow->preview($form);
                } elseif ($intent === 'save') {
                    if ($form['name'] === '') {
                        $subject = array_filter([trim($form['tld']), $form['component'] !== '' ? ($components[$form['component']] ?? '') : '']);
                        $condition = $subject ? implode(' + ', $subject) : $tr('Alle Fälle', 'All cases');
                        $destination = $stagedRules ? $i18n->trans('stages.'.$form['target_stage']) : ($actions[$form['action']] ?? '');
                        $form['name'] = mb_substr($condition.' → '.$destination, 0, 100);
                    }
                    $input = $form + ['catalog'=>$fields->getString('catalog')];
                    if ($input['id'] === '') unset($input['id'], $input['revision']);
                    $id = $workflow->save($input);
                    return new RedirectResponse(self::PATH.'?saved=updated#rule-'.rawurlencode($id), 303, ['Cache-Control'=>'no-store']);
                } else {
                    throw new BadRequestException();
                }
            } else {
                $notice = match ($request->query->getString('saved')) {
                    'updated' => $tr('Regel gespeichert.', 'Rule saved.'),
                    'paused' => $tr('Regel pausiert.', 'Rule paused.'),
                    default => null,
                };
                $editor = $editor || $request->query->getString('new') === '1';
                $id = $request->query->getString('edit');
                if ($available && $id !== '') {
                    $selected = array_column($rules, null, 'id')[$id] ?? null;
                    if (!$selected) return new Response($tr('Regel nicht gefunden.', 'Rule not found.'), 404, ['Cache-Control'=>'no-store']);
                    $editor = true;
                    foreach (array_keys($form) as $key) $form[$key] = (string)($selected[$key] ?? '');
                }
            }
        } catch (BadRequestException) {
            $error = $tr('Ungültige Formularfelder. Lade die Regeln neu.', 'Invalid form fields. Reload the rules page.');
            $status = 400;
        } catch (\DomainException $e) {
            $status = match ($e->getMessage()) {
                'rules_unavailable' => 503,
                'stale_rule', 'stale_catalog' => 409,
                default => 422,
            };
            $error = match ($e->getMessage()) {
                'invalid_tld' => $tr('Gib eine einzelne Domainendung wie .de ein oder lass das Feld leer.', 'Enter one domain ending such as .de, or leave the field empty.'),
                'invalid_component' => $tr('Wähle einen verfügbaren Befundtyp.', 'Choose an available finding type.'),
                'invalid_writer' => $tr('Wähle einen einsatzbereiten Writer. Prüfe bei fehlenden Modellen Rolle, Tarif und Budget.', 'Choose a ready writer. For missing models, check the role, rate and budget.'),
                'live_consent' => $tr('Gib die Datenübermittlung und Kosten für den gewählten Writer ausdrücklich frei.', 'Approve the data transfer and cost for the selected writer.'),
                'stale_rule' => $tr('Die Regel wurde zwischenzeitlich geändert. Öffne sie zum Bearbeiten erneut.', 'The rule changed. Open it for editing again.'),
                'stale_catalog' => $tr('Modell oder Tarif wurden geändert. Prüfe die aktuelle Auswahl und erteile die Freigabe erneut.', 'The model or rate changed. Review the current selection and renew your approval.'),
                'rules_unavailable' => $tr('Ablaufregeln sind noch nicht verfügbar.', 'Workflow rules are not available yet.'),
                default => $tr('Prüfe Name, Priorität, Auslöser und Aktion der Regel.', 'Check the rule name, priority, trigger and action.'),
            };
        }
        if (!in_array($form['action'], ['draft','prepare'], true)) {
            if ($form['profile'] === '') $form['profile'] = $writers['default'];
            if ($form['language'] === '') $form['language'] = $locale;
        }
        $t = static fn (string $key, array $params = []) => $i18n->trans($key, $params);
        $escape = static fn (mixed $value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $token = $csrf->getToken('contact_workflow_rules')->getValue();
        $languageReturnPath = $request->getRequestUri();
        return StudioView::response('contact-workflow-rules', get_defined_vars(), $status);
    }
}
