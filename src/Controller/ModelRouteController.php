<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\OperatorBundleAssessment;

use App\Service\{AiConnectionStore, AiModelImport, ContactSelection, DisclosureBudget, FindingAnalysisSuggestion, ModelRouteOverview, ModelRouteSettings, ReportRoundCatalog, StudioView, UiTranslator};
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\{InputBag, RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

final class ModelRouteController
{
    public function __construct(
        private readonly ModelRouteOverview $overview,
        private readonly ReportRoundCatalog $catalog,
        private readonly AiConnectionStore $connections,
        private readonly Connection $db,
        private readonly ModelRouteSettings $routeSettings,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UiTranslator $i18n,
    ) {}

    #[Route('/settings/ai/rounds', name: 'ai_round_settings', methods: ['GET','POST'])]
    #[Route(ModelRouteOverview::PATH, name: 'ai_model_routes', methods: ['GET','POST'])]
    public function settings(Request $request): Response
    {
        $role = '';
        $error = null;
        $status = 200;
        $legacyDefaults = [];
        try {
            $role = $request->query->getString('role');
            if (!in_array($role, ['', 'writer', 'reviewer'], true)) return new Response('', 404);
            if (!$request->isMethod('POST') && $request->getPathInfo() === '/settings/ai/rounds') {
                $query = array_intersect_key($request->query->all(), array_flip(['role', 'provider', 'profile', 'saved']));
                $target = isset($query['profile']) && is_string($query['profile']) ? 'profile-'.rawurlencode($query['profile'])
                    : ($role === '' ? 'routes' : 'role-'.$role);
                return new RedirectResponse(ModelRouteOverview::PATH.($query ? '?'.http_build_query($query) : '').'#'.$target);
            }
            if ($request->isMethod('POST')) {
                $form = $request->request;
                if (!$this->csrf->isTokenValid(new CsrfToken('report_round_settings', $form->getString('_token')))) {
                    return new Response($this->i18n->trans('Formular abgelaufen.'), 403, ['Cache-Control'=>'no-store']);
                }
                if ($role === '' && !$form->has('action')) {
                    // Previous versions submitted the two HTTP defaults together.
                    $legacyDefaults = ['writer'=>$form->getString('writer'), 'reviewer'=>$form->getString('reviewer')];
                }
                $location = $this->db->transactional(function () use ($form, $role, $legacyDefaults): string {
                    // Serialize the revision check and writes with changes to defaults and role membership.
                    $this->db->executeStatement('UPDATE setting SET value=value WHERE 0');
                    return $this->saveRoleSettings($form, $role, $legacyDefaults);
                });
                return new RedirectResponse($location, 303, ['Cache-Control'=>'no-store']);
            }
        } catch (BadRequestException) {
            $error = $this->i18n->trans('Ungültige Formularfelder.');
            $status = 400;
        } catch (\DomainException $exception) {
            $error = match ($exception->getMessage()) {
                'confirmation' => $this->i18n->trans('Bestätige zuerst die vorgeschlagenen Standardmodelle.'),
                'route_confirmation' => $this->i18n->trans('ai.routes.confirm_default_error'),
                'subscription_confirmation' => $this->i18n->trans('ai.assignment.confirm_subscription_error'),
                'recommendation' => $this->i18n->trans('Die vorgeschlagenen Modelle sind derzeit nicht verfügbar.'),
                'changed' => $this->i18n->trans('Die Zuordnung hat sich geändert. Prüfe die aktuelle Auswahl und speichere erneut.'),
                'selection', 'roles' => $this->i18n->trans('Wähle mindestens ein Modell aus.'),
                'unavailable' => $this->i18n->trans('Dieses Modell ist für die Rolle noch nicht einsatzbereit.'),
                'cribrum_settings' => $this->i18n->trans('cribrum_ai.invalid_settings'),
                'operator_bundle_settings' => $this->i18n->trans('operator_bundle.invalid_settings'),
                'contact_choice_settings' => $this->i18n->trans('contact_choice.invalid_settings'),
                'budget_invalid' => $this->i18n->trans('stages.budget_invalid'),
                'budget_amount' => $this->i18n->trans('Gib ein Budget zwischen 0 und 100.000 USD mit bis zu sechs Nachkommastellen ein.'),
                'is_default' => $this->i18n->trans('Wähle zuerst ein anderes Standardmodell.'),
                'models', 'size' => $this->i18n->trans('Prüfe die Modell-IDs. Erlaubt sind bis zu 2.000 IDs, eine pro Zeile.'),
                default => $this->i18n->trans('Modellkonfiguration prüfen.'),
            };
            $status = 409;
        } catch (\Throwable) {
            $error = $this->i18n->trans('Rollenänderung konnte nicht gespeichert werden.');
            $status = 503;
        }

        return $this->render($request, $role, $error, $status, $legacyDefaults);
    }

    private function saveRoleSettings(InputBag $form, string $role, array $legacyDefaults): string
    {
        $config = $this->overview->configuration();
        ['connections'=>$connections, 'profiles'=>$profiles, 'models'=>$models, 'defaults'=>$defaults, 'manualDefaults'=>$manualDefaults,
            'assignmentRevision'=>$assignmentRevision, 'revision'=>$revision, 'assignedModels'=>$assignedModels, 'manual'=>$manual] = $config;
        if (!hash_equals($revision, $form->getString('revision'))) throw new \DomainException('changed');

        $action = $form->getString('action');
        $confirmGlobalDefault = $form->getString('confirmGlobalDefault') === '1';
        $confirmSubscription = $form->getString('confirmSubscription') === '1';
        if ($action === 'disclosure-budgets' && $role === '') {
            $values = [];
            foreach (DisclosureBudget::DEFAULTS as $key=>$_) {
                $values[$key] = $form->getString(str_replace('.', '_', $key));
            }
            $this->routeSettings->updateDisclosureBudgets($values);
            return ModelRouteOverview::PATH.'?saved=disclosure-budgets#disclosure-budgets';
        }
        if (in_array($action, ['writer-sql-route','web-route'], true) && $role === '') {
            $task = $action === 'web-route' ? 'contact' : 'writer_sql';
            $setting = ModelRouteOverview::TASK_SETTINGS[$task];
            if ($form->has('profile')) {
                $id = $form->getString('profile');
                if ($task === 'contact') {
                    $this->saveWebDefault($id, $config['webChoices'], $confirmGlobalDefault);
                } else {
                    $model = $profiles[$id] ?? $models[$id] ?? null;
                    if ($model && !ModelRouteOverview::canSelectDefault($model, $task)) $model = null;
                    $this->saveModelDefault($setting, $id, $model, $confirmGlobalDefault, $confirmSubscription);
                    if (($model['provider'] ?? null) !== null) {
                        $this->connections->addRoleModels('writer', [$model], $confirmSubscription);
                    }
                }
            }
            return ModelRouteOverview::PATH.'?saved='.$action.'#role-'.$task;
        }
        if ($action === 'pilot-recommendation' && $role === '') {
            if ($form->getString('confirm') !== '1') throw new \DomainException('confirmation');
            $recommendation = $this->overview->pilotRecommendation($config);
            $assignments = [];
            foreach ($recommendation as $task=>$model) {
                if (!$model) throw new \DomainException('recommendation');
                if ($model['id'] !== $form->getString($task)) throw new \DomainException('changed');
                if ($task !== 'contact') $assignments[] = $model + ['role'=>$task === 'reviewer' ? 'reviewer' : 'writer'];
            }
            foreach ($recommendation as $task=>$model) {
                $setting = ModelRouteOverview::TASK_SETTINGS[$task];
                if ($task === 'contact') $this->saveWebDefault($model['id'], $config['webChoices'], true);
                else $this->saveModelDefault($setting, $model['id'], $model, true, $confirmSubscription);
            }
            $this->connections->addModelAssignments($assignments, $confirmSubscription);
            return ModelRouteOverview::PATH.'?saved=recommendation#routes';
        }
        if ($action === 'cribrum-route' && $role === '') {
            $this->saveSubmittedModelDefault($form, FindingAnalysisSuggestion::SETTING, $config['cribrumChoices'],
                $confirmGlobalDefault, $confirmSubscription);
            $leadCost = null;
            if ($form->has('error_lead_cost')) {
                try {
                    $leadCost = ReportRoundCatalog::parseBudget($form->getString('error_lead_cost'));
                } catch (\DomainException) {
                    throw new \DomainException('cribrum_settings');
                }
                if ($leadCost > FindingAnalysisSuggestion::MAX_COST) throw new \DomainException('cribrum_settings');
            }
            if ($form->has('cost') || $form->has('excerpt')) {
                try {
                    $cost = ReportRoundCatalog::parseBudget($form->getString('cost'));
                } catch (\DomainException) {
                    throw new \DomainException('cribrum_settings');
                }
                $excerpt = $form->getString('excerpt');
                if ($cost > FindingAnalysisSuggestion::MAX_COST || !ctype_digit($excerpt) || (int)$excerpt > FindingAnalysisSuggestion::MAX_EXCERPT) {
                    throw new \DomainException('cribrum_settings');
                }
                $this->routeSettings->saveRoleDefault(FindingAnalysisSuggestion::COST_SETTING, (string)$cost);
                $this->routeSettings->saveRoleDefault(FindingAnalysisSuggestion::EXCERPT_SETTING, (string)(int)$excerpt);
            }
            if ($leadCost !== null) $this->routeSettings->saveRoleDefault(FindingAnalysisSuggestion::ERROR_LEAD_COST_SETTING, (string)$leadCost);
            if ($form->has('error_lead_context')) {
                $leadContext = $form->getString('error_lead_context');
                if (!ctype_digit($leadContext) || (int)$leadContext < FindingAnalysisSuggestion::MIN_ERROR_LEAD_CONTEXT
                    || (int)$leadContext > FindingAnalysisSuggestion::MAX_ERROR_LEAD_CONTEXT) throw new \DomainException('cribrum_settings');
                $this->routeSettings->saveRoleDefault(FindingAnalysisSuggestion::ERROR_LEAD_CONTEXT_SETTING, (string)(int)$leadContext);
            }
            return ModelRouteOverview::PATH.'?saved=cribrum-route#role-cribrum';
        }
        if ($action === 'operator-bundle-route' && $role === '') {
            $this->saveSubmittedModelDefault($form, OperatorBundleAssessment::ROUTE, $config['operatorBundleChoices'],
                $confirmGlobalDefault, $confirmSubscription);
            try {
                $cost = ReportRoundCatalog::parseBudget($form->getString('cost'));
            } catch (\DomainException) {
                throw new \DomainException('operator_bundle_settings');
            }
            if ($cost > OperatorBundleAssessment::MAX_COST) throw new \DomainException('operator_bundle_settings');
            $this->routeSettings->saveRoleDefault(OperatorBundleAssessment::COST, (string) $cost);
            return ModelRouteOverview::PATH.'?saved=operator-bundle-route#role-operator_bundle';
        }
        if ($action === 'contact-choice-route' && $role === '') {
            $this->saveSubmittedModelDefault($form, ContactSelection::ROUTE, $config['contactChoices'],
                $confirmGlobalDefault, $confirmSubscription);
            try {
                $cost = ReportRoundCatalog::parseBudget($form->getString('cost'));
            } catch (\DomainException) {
                throw new \DomainException('contact_choice_settings');
            }
            $confidence = $form->getString('confidence');
            if ($cost > ContactSelection::MAX_COST || !ctype_digit($confidence) || (int)$confidence > 100) {
                throw new \DomainException('contact_choice_settings');
            }
            $this->routeSettings->saveRoleDefault(ContactSelection::COST, (string)$cost);
            $this->routeSettings->saveRoleDefault(ContactSelection::CONFIDENCE, (string)(int)$confidence);
            $this->routeSettings->saveRoleDefault(ContactSelection::ALLOW_CC, $form->getString('allow_cc') === '1' ? '1' : '0');
            return ModelRouteOverview::PATH.'?saved=contact-choice-route#role-contact_choice';
        }
        if ($action === 'recommendation') {
            if ($form->getString('confirm') !== '1') throw new \DomainException('confirmation');
            $proposal = $this->overview->recommendation($config);
            if ($proposal['reasons']) throw new \DomainException('recommendation');
            $assignments = [];
            // Failed assignment validation rolls back both default writes in the surrounding transaction.
            foreach (['writer', 'reviewer'] as $name) {
                $model = $proposal[$name];
                if (!$model || $model['id'] !== $form->getString($name)) throw new \DomainException('changed');
                $this->saveModelDefault(ModelRouteOverview::TASK_SETTINGS[$name], $model['id'], $model, true, $confirmSubscription);
                if ($model['provider'] !== null) $assignments[] = $model + ['role'=>$name];
            }
            $this->connections->addModelAssignments($assignments, $confirmSubscription);
            return ModelRouteOverview::PATH.'?saved=recommendation#routes';
        }
        if ($action === 'budget') {
            if (!$this->catalog->budgetEditable()) throw new \DomainException('changed');
            $this->connections->saveBudget(ReportRoundCatalog::parseBudget($form->getString('budget')), $assignmentRevision);
            return ModelRouteOverview::PATH.'?saved=budget#round-budget';
        }
        if ($legacyDefaults) {
            foreach ($legacyDefaults as $name => $id) {
                $this->assertReadyDefault($profiles, $name, $id);
            }
            foreach ($legacyDefaults as $name => $id) {
                $this->saveModelDefault(ModelRouteOverview::TASK_SETTINGS[$name], $id, $profiles[$id],
                    $confirmGlobalDefault, $confirmSubscription);
            }
            return ModelRouteOverview::PATH.'?saved=1';
        }
        if ($role === '') throw new \DomainException('changed');

        $action = $form->has('remove') ? 'remove' : $action;
        if ($action === 'add') {
            $ids = $form->all('models');
            if (!$ids || array_filter($ids, static fn ($id) => !is_string($id))) throw new \DomainException('selection');
            $selected = [];
            foreach (array_unique($ids) as $id) {
                $model = $models[$id] ?? null;
                if (!$model || in_array($role, $model['roles'], true)) throw new \DomainException('changed');
                $selected[] = $model;
            }
            $this->connections->addRoleModels($role, $selected, $confirmSubscription);
        } elseif ($action === 'select') {
            $id = $form->getString('profile');
            $model = $models[$id] ?? $profiles[$id] ?? null;
            if (!$model || !ModelRouteOverview::canSelectDefault($model, $role)) throw new \DomainException('unavailable');
            $setting = $model['billing'] === 'cli' ? 'ai.manual.'.$role : ModelRouteOverview::TASK_SETTINGS[$role];
            $this->saveModelDefault($setting, $id, $model, $confirmGlobalDefault, $confirmSubscription);
            if ($model['provider'] !== null) $this->connections->addRoleModels($role, [$model], $confirmSubscription);
        } elseif ($action === 'import') {
            $provider = $form->getString('provider');
            $row = $connections[$provider] ?? null;
            if (!$row || AiConnectionStore::PRESETS[$provider]['kind'] === 'contact') throw new \DomainException('changed');
            $models = AiModelImport::parse($form->getString('modelIds'));
            $this->connections->import($provider, $models, $row['generation'], $role, $row['assignmentRevision'], confirmSubscription:$confirmSubscription);
        } elseif ($action === 'default') {
            $id = $form->getString('profile');
            if (isset($manual[$role][$id])) {
                $this->saveModelDefault('ai.manual.'.$role, $id, $models[$id], $confirmGlobalDefault, $confirmSubscription);
            } else {
                $this->assertReadyDefault($profiles, $role, $id);
                $this->saveModelDefault(ModelRouteOverview::TASK_SETTINGS[$role], $id, $profiles[$id], $confirmGlobalDefault, $confirmSubscription);
            }
        } elseif ($action === 'clear-manual-default') {
            $this->saveModelDefault('ai.manual.'.$role, '', null, $confirmGlobalDefault, $confirmSubscription);
        } elseif ($action === 'remove') {
            $id = $form->getString('remove');
            $source = $assignedModels[$role][$id] ?? null;
            if (!$source) throw new \DomainException('changed');
            if ($defaults[$role] === $id || $manualDefaults[$role] === $id
                || ($role === 'writer' && $config['taskDefaults']['writer_sql'] === $id)) throw new \DomainException('is_default');
            $provider = $source['provider'];
            $this->connections->removeRoleModel($provider, $source['model'], $role, $connections[$provider]['assignmentRevision']);
        } else {
            throw new \DomainException('selection');
        }
        $provider = $form->getString('catalog_provider');
        if ($provider !== '' && isset($connections[$provider])) {
            $query = [
                'saved'=>$action, 'provider'=>$provider, 'q'=>$form->getString('q'),
                'subscription'=>$form->getString('subscription'), 'page'=>$form->getString('page'),
            ];
            return ModelRouteOverview::PATH.'?'.http_build_query($query).'#catalog-'.$provider;
        }
        return ModelRouteOverview::PATH.'?saved='.$action.'#role-'.$role;
    }

    private function assertReadyDefault(array $profiles, string $role, string $id): void
    {
        if (!isset($profiles[$id]) || $profiles[$id]['availability'] !== 'ready' || !in_array($role, $profiles[$id]['roles'], true)) {
            throw new \DomainException('unavailable');
        }
    }

    private function saveSubmittedModelDefault(InputBag $form, string $key, array $choices, bool $confirmGlobalDefault, bool $confirmSubscription): void
    {
        if (!$form->has('profile')) return;
        $id = $form->getString('profile');
        $this->saveModelDefault($key, $id, $choices[$id] ?? null, $confirmGlobalDefault, $confirmSubscription);
    }

    private function saveModelDefault(string $key, string $id, ?array $model, bool $confirmGlobalDefault, bool $confirmSubscription): void
    {
        $value = $id === '' ? null : $id;
        if (!$this->confirmRouteChange($key, $value, $confirmGlobalDefault)) return;
        if ($value !== null) {
            if ($model === null) throw new \DomainException('unavailable');
            $this->connections->requireDefaultSubscriptionConfirmation($model, $confirmSubscription);
        }
        $this->routeSettings->saveRoleDefault($key, $value);
    }

    private function saveWebDefault(string $id, array $choices, bool $confirmGlobalDefault): void
    {
        $key = ModelRouteOverview::TASK_SETTINGS['contact'];
        // An explicit empty web route disables the legacy standalone lookup.
        if (!$this->confirmRouteChange($key, $id, $confirmGlobalDefault)) return;
        if ($id !== '' && !isset($choices[$id])) throw new \DomainException('unavailable');
        $this->routeSettings->saveRoleDefault($key, $id);
    }

    private function confirmRouteChange(string $key, ?string $value, bool $confirmed): bool
    {
        $stored = $this->db->fetchOne('SELECT value FROM setting WHERE id = ?', [$key]);
        if ($value === null ? (string)$stored === '' : $stored === $value) return false;
        if (!$confirmed) throw new \DomainException('route_confirmation');
        return true;
    }

    private function render(Request $request, string $role, ?string $error, int $status, array $legacyDefaults): Response
    {
        $locale = $this->i18n->locale();
        $t = fn (string $key, array $args = []): string => $this->i18n->trans($key, $args);
        $formatDate = fn (int $time): string => $this->i18n->formatDateTime(new \DateTimeImmutable('@'.$time));
        $formatNumber = $this->i18n->formatNumber(...);
        $params = $request->query->all();
        $query = is_string($params['q'] ?? null) ? trim(mb_substr($params['q'], 0, 160)) : '';
        $subscriptionOnly = ($params['subscription'] ?? '') === '1';
        $provider = is_string($params['provider'] ?? null) ? $params['provider'] : '';
        $page = max(1, (int)(is_scalar($params['page'] ?? null) ? $params['page'] : 1));
        $choices = $sqlChoices = $groups = $providers = [];
        $budgetEditable = $this->catalog->budgetEditable();
        try {
            $config = $this->overview->configuration();
            $matrix = $this->overview->matrix($config);
            $pilotRecommendation = $this->overview->pilotRecommendation($config);
            $recommendation = $this->overview->recommendation($config);
            $groups = $this->overview->catalogPage($config, $query, $subscriptionOnly, $provider, $page);
            $providers = $this->overview->providers($config['connections']);
            $sqlChoices = $this->overview->defaultChoices($config, 'writer_sql');
            if ($role !== '') {
                $choices = $this->overview->defaultChoices($config, $role, $query);
                foreach ([$matrix[$role]['model'], $matrix[$role]['manual']] as $model) {
                    if ($model) $choices[$model['id']] = $model;
                }
            }
        } catch (\Throwable) {
            $config = null;
            $matrix = ModelRouteOverview::unavailableMatrix();
            $error ??= $t('Die Modellkonfiguration konnte nicht geladen werden.');
            $status = 503;
        }
        $token = $this->csrf->getToken('report_round_settings')->getValue();
        $languageReturnPath = $request->getRequestUri();
        return StudioView::response('ai-model-routes', get_defined_vars(), $status);
    }
}
