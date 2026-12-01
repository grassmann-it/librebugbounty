<?php

namespace App\Service;

final class SetupChecklist
{
    public function __construct(
        private readonly ModelRouteOverview $routes,
        private readonly EmailWritingProfileService $profiles,
        private readonly HunterContactProvider $hunter,
        private readonly SystemHealthService $health,
        private readonly UiTranslator $i18n,
    ) {
    }

    public function steps(): array
    {
        $t = $this->i18n->trans(...);
        try {
            $config = $this->routes->configuration();
            $matrix = $this->routes->matrix($config);
            $providers = $this->routes->providers($config['connections']);
            $providerReady = in_array(true, array_column($providers['api'] ?? [], 'ready'), true);
            $providerDetail = $providerReady ? 'Mindestens ein API-Anbieter ist eingerichtet.' : 'Verbinde einen Anbieter, um Modelle auswählen zu können.';
        } catch (\Throwable) {
            $matrix = ModelRouteOverview::unavailableMatrix();
            $providerReady = false;
            $providerDetail = 'Die Modellkonfiguration konnte nicht geladen werden.';
        }

        $steps = [
            'provider' => [
                'label' => $t('Anbieter-Schlüssel'), 'status' => $providerReady ? 'ok' : 'warn',
                'detail' => $t($providerDetail), 'href' => '/ai/models#providers', 'action' => $t('Anbieter einrichten'),
            ],
        ];
        foreach (['writer', 'reviewer', 'cribrum'] as $role) {
            $row = $matrix[$role];
            $model = $row['model'];
            $simulation = ($model['billing'] ?? null) === 'simulation';
            $status = match (true) {
                $simulation => 'sim',
                $row['status'] === 'ready' => 'ok',
                $row['status'] === 'warning' => 'warn',
                default => 'err',
            };
            $parts = array_map($t, $row['reasons']);
            if ($model !== null) {
                array_unshift($parts, $model['model'].' · '.$model['providerName']);
            }
            $steps[$role] = [
                'label' => $t($row['label']), 'status' => $status,
                'detail' => implode(' · ', $parts),
                'href' => ModelRouteOverview::PATH.($role === 'cribrum' ? '' : '?role='.$role).'#role-'.$role,
                'action' => $t('Route öffnen'),
            ];
        }

        $writingAvailable = $this->profiles->available();
        $builtin = $this->profiles->defaultSelection()['id'] === EmailWritingProfileService::BUILTIN;
        $hunterReady = $this->hunter->configured();
        $workers = $this->health->workerSignals();
        $active = count(array_filter($workers, static fn (array $worker): bool => $worker['state'] === 'ok'));
        $workerCount = count($workers);
        $workersReady = $workerCount > 0 && $active === $workerCount && !in_array('outdated', array_column($workers, 'codeState'), true);

        return $steps + [
            'writing' => [
                'label' => $t('Schreibprofil'), 'status' => $writingAvailable ? 'ok' : 'warn',
                'detail' => $t(!$writingAvailable ? 'Schreibprofile sind noch nicht verfügbar.' : ($builtin
                    ? 'Der neutrale Standardstil ist aktiv. Du kannst ein eigenes Profil importieren.'
                    : 'Ein eigenes Schreibprofil ist als Installationsstandard aktiv.')),
                'href' => '/settings/ai', 'action' => $t('Schreibprofile öffnen'),
            ],
            'hunter' => [
                'label' => $t('Hunter.io'), 'status' => $hunterReady ? 'ok' : 'optional',
                'detail' => $t($hunterReady ? 'Hunter-Schlüssel ist eingerichtet.' : 'Optional für die Kontaktsuche.'),
                'href' => '/ai/connections/hunter?step=connect', 'action' => $t('Hunter-Verbindung öffnen'),
            ],
            'worker' => [
                'label' => $t('Worker-Status'), 'status' => $workersReady ? 'ok' : 'warn',
                'detail' => $workerCount > 0 ? $t('{active}/{expected} Worker mit aktuellem Signal', ['active' => $active, 'expected' => $workerCount])
                    : $t('Keine Worker konfiguriert.'),
                'href' => '/status#health', 'action' => $t('Systemstatus öffnen'),
            ],
            'backup' => [
                'label' => $t('Datensicherung'), 'status' => 'manual',
                'detail' => $t('Erstelle eine lokale Sicherung und prüfe die Wiederherstellung.'),
                'href' => '/docs/backup', 'action' => $t('Sicherung & Wiederherstellung'),
            ],
        ];
    }
}
