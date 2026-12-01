<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{AiConnectionStore, AiModelImport, AiModelPromptStore, AiRoleAssignment, CommandCodeAdapter, CommandCodeBudget, ModelRouteOverview, ReportRoundCatalog, UiTranslator};
use App\Service\StudioView;
use Symfony\Component\HttpFoundation\{File\UploadedFile, RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

final class AiConnectionController
{
    public function __construct(private readonly AiConnectionStore $setup, private readonly AiModelImport $imports,
        private readonly ReportRoundCatalog $catalog, private readonly AiRoleAssignment $assignment,
        private readonly UiTranslator $i18n, private readonly CsrfTokenManagerInterface $csrf,
        private readonly AiModelPromptStore $prompts) {}

    #[Route('/settings/ai/model-prompt', name: 'ai_model_prompt', methods: ['GET','POST'])]
    public function modelPrompt(Request $request): Response
    {
        $role = $request->query->getString('role');
        $provider = $request->query->getString('provider');
        $model = $request->query->getString('model');
        $id = $request->query->getString('profile');
        if (!in_array($role, ['writer','reviewer'], true)) return new Response('', 404);
        $locale = $this->i18n->locale();
        $tr = static fn(string $de, string $en) => $locale === 'de' ? $de : $en;
        $t = fn(string $key, array $args = []) => $this->i18n->trans($key, $args);
        $error = null;
        $status = 200;
        $headers = ['Cache-Control'=>'no-store','Referrer-Policy'=>'same-origin'];
        try {
            if ($provider !== '') {
                $row = $this->prompts->connections()[$provider] ?? null;
                $preset = AiConnectionStore::PRESETS[$provider] ?? null;
                if (!$row || !$preset || !in_array($role, AiConnectionStore::modelRoles($row, $preset['kind'])[$model] ?? [], true)) return new Response('', 404);
                $providerName = $preset['name'];
                $profile = ['prompts'=>AiConnectionStore::modelPrompts($row)[$model] ?? []];
                $revision = AiModelPromptStore::editorRevision($row['assignmentRevision'], $row['promptSources'][$model][$role] ?? null);
                $query = compact('role','provider','model');
            } else {
                $profile = $this->catalog->read()['profiles'][$id] ?? null;
                if (!$profile || !in_array($role, $profile['roles'], true) || str_starts_with($profile['connection']['credential'] ?? '', 'setup:')) return new Response('', 404);
                $providerName = $profile['connection']['host'];
                $model = $profile['model'];
                $storeRevision = $this->setup->catalogPromptRevision();
                $revision = hash('sha256', ReportRoundCatalog::json([$profile, $storeRevision]));
                $query = ['role'=>$role,'profile'=>$id];
            }
            $path = '/settings/ai/model-prompt?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $scope = 'ai_model_prompt_'.hash('sha256', $path);
            if ($request->isMethod('POST')) {
                $fields = $request->request;
                if (!$this->csrf->isTokenValid(new CsrfToken($scope, $fields->getString('_token')))) return new Response($this->message('csrf'), 403, $headers);
                if (!hash_equals($revision, $fields->getString('revision'))) throw new \DomainException('changed');
                $prompt = str_replace(["\r\n","\r"], "\n", trim($fields->getString('prompt')));
                if ($provider !== '') {
                    $this->prompts->saveModelPrompt($provider, $model, $role, $prompt, $revision);
                } else {
                    $this->prompts->saveCatalogPrompt($profile, $role, $prompt, $storeRevision);
                }
                return new RedirectResponse($path.'&saved=1', 303, $headers);
            }
        } catch (\DomainException $e) {
            if (!isset($scope)) return new Response($this->message('storage'), 503, $headers);
            $error = $this->message($e->getMessage());
            $status = $e->getMessage() === 'changed' ? 409 : 422;
        }
        $custom = $profile['prompts'][$role] ?? '';
        $examples = $this->prompts->styleSuggestions($role);
        $token = $this->csrf->getToken($scope)->getValue();
        $saved = $request->query->getString('saved') === '1';
        $languageReturnPath = $path;
        return StudioView::response('ai-model-prompt', get_defined_vars(), $status, $headers);
    }

    #[Route('/ai/connections', name: 'ai_connections', methods: ['GET'])]
    public function overview(Request $request): Response
    {
        $saved = $request->query->all()['saved'] ?? null;
        return new RedirectResponse(ModelRouteOverview::PATH.($saved === 'removed' ? '?saved=removed' : '').'#providers');
    }

    #[Route('/ai/connections/{provider}', name: 'ai_connection', methods: ['GET','POST'])]
    public function page(Request $request, string $provider, CommandCodeBudget $commandBudget): Response
    {
        if (!isset(AiConnectionStore::PRESETS[$provider])) return new Response('', 404);
        $locale = $this->i18n->locale();
        $t = fn (string $key, array $args = []) => $this->i18n->trans($key, $args);
        $step = $request->query->getString('step', 'connect');
        if ($step === 'overview') return new RedirectResponse(ModelRouteOverview::PATH.'#providers');
        if (!in_array($step, ['connect','models','assign'], true)) return new Response('', 404);
        $forRole = $request->query->getString('forRole');
        if ($forRole !== '' && ($provider === 'hunter' ? $forRole !== 'contact' : !in_array($forRole, ['writer', 'reviewer'], true))) return new Response('', 404);
        $scope = 'ai_connection_'.$provider;
        $budgetEditable = $this->catalog->budgetEditable();
        $connections = [];
        $preset = AiConnectionStore::PRESETS[$provider];
        $row = null;
        $error = $message = null;
        $status = 200;
        $budgetUsd = '';
        $providerBudgetUsd = $provider === 'commandcode' ? $commandBudget->limit() / 1000000 : null;
        $assignmentValues = [];
        try {
            $connections = $step === 'assign' ? $this->prompts->connections() : $this->setup->connections();
            if (!isset(AiConnectionStore::availablePresets($connections)[$provider])) return new Response('', 404);
            $row = $connections[$provider] ?? null;
            $globalBudget = 0;
            if (($preset['kind'] ?? '') === 'api' && ($step === 'assign' || $request->request->get('action') === 'assign')) {
                $globalBudget = $this->catalog->read()['budget'];
                $budgetUsd = rtrim(rtrim(number_format($globalBudget/1000000, 6, '.', ''), '0'), '.') ?: '0';
            }
            if ($request->isMethod('POST')) {
                if (!$this->csrf->isTokenValid(new CsrfToken($scope, $request->request->getString('_token')))) {
                    return new Response($this->message('csrf'), 403, ['Cache-Control'=>'no-store']);
                }
                if ($provider === 'commandcode' && $request->request->getString('action') === 'provider-budget') {
                    $commandBudget->save($request->request->getString('providerBudget'));
                    return new RedirectResponse('/ai/connections/commandcode?saved=provider-budget#provider-budget', 303, ['Cache-Control'=>'no-store']);
                }
                return $this->save($request, $provider, $row, $forRole);
            }
            $saved = $request->query->getString('saved');
            if (in_array($saved, ['connected','imported','assigned','removed','provider-budget'], true)) $message = $this->message($saved);
        } catch (\DomainException $e) {
            if ($request->isMethod('POST') && $request->request->get('action') === 'assign' && !in_array($e->getMessage(), ['secret','changed'], true)) {
                $assignmentValues = $this->retainedAssignment($request->request->all());
            }
            $error = $this->message($e->getMessage());
            $status = 422;
        } catch (\Throwable) {
            $error = $this->message('storage');
            $status = 503;
        }
        if ($preset && (!$row || $preset['kind'] === 'contact')) $step = 'connect';
        if ($step === 'assign' && empty($row['models'])) $step = 'models';
        $token = $this->csrf->getToken($scope)->getValue();
        $languageReturnPath = $request->getRequestUri();
        return StudioView::response('ai-setup', get_defined_vars(), $status, ['Cache-Control'=>'no-store', 'Referrer-Policy'=>'same-origin']);
    }

    private function save(Request $request, string $id, ?array $row, string $forRole): Response
    {
        $form = $request->request;
        $action = $form->getString('action');
        $confirmSubscription = $form->getString('confirmSubscription') === '1';
        $gen = $form->getString('generation');
        $preset = AiConnectionStore::PRESETS[$id];
        $kind = $preset['kind'];
        if ($row ? !hash_equals($row['generation'], $gen) : $gen !== '' || $action !== 'connect') throw new \DomainException('changed');
        if ($action === 'connect') {
            $key = $form->getString('key');
            $form->remove('key');
            $managementToken = null;
            if ($id === 'nanogpt') {
                $managementToken = $form->getString('managementToken');
                $form->remove('managementToken');
                $removeToken = $form->getString('removeManagementToken') === '1';
                if ($removeToken && $managementToken !== '') throw new \DomainException('nanogpt_token_conflict');
                if (!$removeToken && $managementToken === '') $managementToken = null;
            }
            $text = !$row && in_array($forRole, ['writer', 'reviewer'], true) ? trim($form->getString('modelIds')) : '';
            $models = $text === '' ? [] : AiModelImport::parse($text);
            $this->setup->connect($id, $key, $form->getString('endpoint', $row['endpoint'] ?? ''), $gen, $models, $forRole ?: null,
                $managementToken, $confirmSubscription);
            if ($models) return new RedirectResponse(ModelRouteOverview::PATH.'?role='.$forRole.'&saved=add#role-'.$forRole, 303);
            if ($forRole === 'contact') return new RedirectResponse(ModelRouteOverview::PATH.'?saved=source#role-contact', 303);
            return $this->next($id, $kind === 'contact' ? 'connect' : 'models', 'connected', forRole:$forRole);
        }
        if ($action === 'disconnect' && $form->getString('confirm') === '1') {
            $this->setup->disconnect($id, $gen);
            return new RedirectResponse(ModelRouteOverview::PATH.'?saved=removed#providers', 303);
        }
        if (!$row || $kind === 'contact') throw new \DomainException('action');
        if ($action === 'import' || $action === 'fetch') {
            $nanoCatalog = null;
            if ($action === 'fetch') {
                $key = $this->setup->credential($id, $row['endpoint'], $gen);
                if ($kind !== 'api' || !$key) throw new \DomainException('key');
                if ($id === 'nanogpt') $nanoCatalog = $this->imports->fetchNanoGpt($key);
                $models = $nanoCatalog['models'] ?? $this->imports->fetch($row['endpoint'], $key);
            } else {
                $file = $request->files->get('catalog');
                $text = $form->getString('models');
                if ($file !== null) {
                    if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > AiModelImport::MAX_BYTES) throw new \DomainException('size');
                    if (trim($text) !== '') throw new \DomainException('one_input');
                    $text = $file->getContent();
                }
                $models = AiModelImport::parse($text);
            }
            $this->setup->import($id, $models, $gen, nanoCatalog:$nanoCatalog, confirmSubscription:$confirmSubscription);
            if ($forRole !== '') return new RedirectResponse(ModelRouteOverview::PATH.'?'.http_build_query([
                'role'=>$forRole, 'provider'=>$id, 'saved'=>'imported',
            ]).'#role-'.$forRole, 303);
            return $this->next($id, 'assign', 'imported');
        }
        if ($action !== 'assign') throw new \DomainException('action');
        $model = $form->getString('model');
        $roles = array_values(array_unique($form->all('roles'), SORT_REGULAR));
        if ($forRole !== '' && $roles !== [$forRole]) throw new \DomainException('roles');
        $setsGlobalDefault = $kind === 'api' && $forRole === '';
        if ($setsGlobalDefault && $form->getString('confirmGlobalDefault') !== '1') {
            throw new \DomainException('global_default_confirmation');
        }
        $price = [];
        foreach (['inputRate', 'outputRate', 'cachedRate', 'priceSource'] as $field) {
            $price[$field] = $kind === 'api' ? $form->getString($field) : '';
        }
        $this->assignment->assign($id, $model, $roles, $row, $gen, $form->getString('assignmentRevision'),
            $setsGlobalDefault, $confirmSubscription, $form->getString('billing') ?: null, $price,
            $form->has('prompt') ? $form->getString('prompt') : null,
            $kind === 'api' && $this->catalog->budgetEditable() && $form->has('budget') ? $form->getString('budget') : null);
        if ($forRole !== '') return new RedirectResponse(ModelRouteOverview::PATH.'?role='.$forRole.'&saved=configured#role-'.$forRole, 303);
        return $this->next($id, 'assign', 'assigned', $model, count($roles) === 2 ? 'both' : $roles[0]);
    }

    private function retainedAssignment(array $form): array
    {
        $values = [];
        foreach (['model','prompt','billing','budget','inputRate','outputRate','cachedRate','priceSource'] as $field) {
            if (is_string($form[$field] ?? null) && strlen($form[$field]) <= 8000) $values[$field] = $form[$field];
        }
        if ($this->setup->containsKey(implode("\n", $values))) return [];
        $roles = $form['roles'] ?? [];
        if (is_array($roles)) $values['roles'] = array_values(array_filter($roles, static fn ($role) => in_array($role, ['writer','reviewer'], true)));
        return $values;
    }

    private function next(string $id, string $step, string $message, ?string $model = null, ?string $role = null, string $forRole = ''): RedirectResponse
    {
        return new RedirectResponse('/ai/connections/'.$id.'?'.http_build_query(['step'=>$step,'saved'=>$message,'model'=>$model,'role'=>$role,'forRole'=>$forRole ?: null]), 303, ['Cache-Control'=>'no-store']);
    }

    private function message(string $code): string
    {
        $commandCodeError = CommandCodeAdapter::errorMessage($code);
        if ($commandCodeError !== null) return $this->i18n->trans($commandCodeError);
        if ($code === 'commandcode_budget') return $this->i18n->trans('Gib ein Command-Code-Budget zwischen 0 und 1.000 USD ein.');
        if ($code === 'provider-budget') return $this->i18n->trans('Anbieterbudget gespeichert.');
        if ($code === 'nanogpt_auth') return $this->i18n->trans('NanoGPT hat den API-Key abgelehnt. Prüfe den Schlüssel unter nano-gpt.com/api.');
        if ($code === 'nanogpt_rate_limit') return $this->i18n->trans('NanoGPT hat das Anfragelimit erreicht. Versuche es später erneut.');
        if ($code === 'nanogpt_response') return $this->i18n->trans('NanoGPT konnte die Verbindung oder Modellliste nicht bestätigen.');
        if ($code === 'nanogpt_token_format') return $this->i18n->trans('Gib einen NanoGPT-Management-Token mit usage:read ein.');
        if ($code === 'nanogpt_token_conflict') return $this->i18n->trans('Wähle entweder einen neuen Management-Token oder entferne den gespeicherten.');
        if ($code === 'billing') return $this->i18n->trans('Wähle eine gültige Abrechnungsart.');
        if ($code === 'global_default_confirmation') return $this->i18n->trans('ai.assignment.confirm_global_error');
        if ($code === 'subscription_confirmation') return $this->i18n->trans('ai.assignment.confirm_subscription_error');
        if ($code === 'budget_amount') return $this->i18n->trans('Gib ein Budget zwischen 0 und 100.000 USD mit bis zu sechs Nachkommastellen ein.');
        $text = match ($code) {
            'connected'=>['Verbindung gespeichert.', 'Connection saved.'],
            'imported'=>['Modellliste importiert. Wähle jetzt Modell und Rolle.', 'Models imported. Choose a model and role.'],
            'assigned'=>['Rollenzuordnung gespeichert.', 'Role assignment saved.'],
            'removed'=>['Verbindung entfernt.', 'Connection removed.'],
            'csrf','changed'=>['Die Verbindung hat sich geändert oder das Formular ist abgelaufen. Lade die Seite neu.', 'The connection changed or this form expired. Reload the page.'],
            'key'=>['Gib einen gültigen API-Schlüssel ein.', 'Enter a valid API key.'],
            'secret'=>['Das Textfeld enthält den API-Schlüssel. Entferne ihn vor dem Speichern.', 'Remove the API key from the text before saving.'],
            'endpoint'=>['Gib eine öffentliche HTTPS-Basis-URL ohne Anmeldedaten, Parameter oder Fragment ein.', 'Enter a public HTTPS base URL without credentials, query parameters or a fragment.'],
            'endpoint_changed'=>['Um den Endpoint zu wechseln, entferne die alte Verbindung und lege sie neu an.', 'To change the endpoint, remove and recreate the connection.'],
            'size'=>['Modelllisten dürfen bis zu 8 MiB und 2.000 IDs enthalten.', 'Model lists can contain up to 8 MiB and 2,000 IDs.'],
            'models','one_input'=>['Nutze eine JSON-Datei oder füge Modell-IDs zeilenweise ein.', 'Use one JSON file or paste one model ID per line.'],
            'fetch'=>['Modellliste konnte nicht geladen werden. Prüfe Schlüssel und Endpoint oder importiere eine Datei.', 'Could not load models. Check the key and endpoint or import a file.'],
            'roles'=>['Wähle mindestens eine Rolle.', 'Select at least one role.'],
            'prompt'=>['Nutze bis zu 2.000 Zeichen für den Rollenprompt.', 'Use up to 2,000 characters for the role instructions.'],
            'amount','rates'=>['Prüfe Preisquelle und Beträge. Eingabe und Ausgabe benötigen einen positiven Preis.', 'Check the price source and rates. Input and output rates must be positive.'],
            'budget'=>['Das Gesamtbudget reicht für einen Aufruf mit diesen Limits nicht aus.', 'The lifetime budget is too small for one call at these limits.'],
            'storage'=>['KI-Konfiguration nicht verfügbar. Prüfe die Zugriffsrechte auf dem Server.', 'AI setup is unavailable. Check server storage permissions.'],
            default=>['Konfiguration prüfen und erneut speichern.', 'Check the configuration and save again.'],
        };
        return $text[$this->i18n->locale() === 'de' ? 0 : 1];
    }
}
