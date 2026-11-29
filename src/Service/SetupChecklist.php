<?php

namespace App\Service;

final class SetupChecklist
{
    public function __construct(
        private readonly SystemHealthService $health,
        private readonly UiTranslator $i18n,
    ) {
    }

    public function steps(): array
    {
        $t = $this->i18n->trans(...);
        $workers = $this->health->workerSignals();
        $active = count(array_filter($workers, static fn (array $worker): bool => $worker['state'] === 'ok'));
        $workerCount = count($workers);
        $workersReady = $workerCount > 0 && $active === $workerCount && !in_array('outdated', array_column($workers, 'codeState'), true);

        return [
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
