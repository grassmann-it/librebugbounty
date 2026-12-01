<?php
use App\Service\{AiConnectionStore, ModelRouteOverview};

$filterContext = array_filter(
    array_intersect_key($request->query->all(), array_flip(['role', 'provider', 'profile'])),
    static fn ($value): bool => is_string($value) && $value !== '',
);
$catalogParams = $filterContext + array_filter(
    ['q'=>$query, 'subscription'=>$subscriptionOnly ? '1' : ''],
    static fn (string $value): bool => $value !== '',
);
$focused = $filterContext['profile'] ?? null;
?>
<section class="ai-card" id="catalog" aria-labelledby="catalog-heading">
    <h2 id="catalog-heading"><?= $escape($t('Modellkatalog')) ?></h2>
    <form method="get" action="<?= $path ?>#catalog" class="model-inline-form" data-catalog-filter>
        <?php foreach ($filterContext as $name => $value): ?>
            <input type="hidden" name="<?= $name ?>" value="<?= $escape($value) ?>">
        <?php endforeach; ?>
        <label class="ai-field"><?= $escape($t('Modell suchen')) ?>
            <input type="search" name="q" maxlength="160" value="<?= $escape($query) ?>" aria-controls="catalog-results">
        </label>
        <label class="model-checkbox"><input type="checkbox" name="subscription" value="1"<?= $subscriptionOnly ? ' checked' : '' ?>> <?= $escape($t('Nur im Abo')) ?></label>
        <button class="lbb-btn"><?= $escape($t('Filtern')) ?></button>
    </form>
    <div role="status"><p class="ai-notice" data-catalog-loading="<?= $escape($t('Wird geladen …')) ?>" hidden></p></div>
    <p class="ai-notice" data-catalog-error data-tone="error" role="alert" hidden><?= $escape($locale === 'de'
        ? 'Der Modellkatalog konnte nicht aktualisiert werden. Wähle „Filtern“, um es erneut zu versuchen.'
        : 'Could not update the model catalog. Select “Filter” to try again.') ?></p>
    <div id="catalog-results" data-catalog-results aria-busy="false">
        <?php if (!$groups): ?>
            <p class="ai-hint"><?= $escape($t('Keine passenden Modelle.')) ?> <a href="#providers"><?= $escape($t('Anbieter einrichten')) ?></a></p>
        <?php endif; ?>
        <?php foreach ($groups as $id=>$group):
            $name = AiConnectionStore::PRESETS[$id]['name'] ?? $t('Serverprofile');
            $showFocused = is_string($focused) && isset($config['profiles'][$focused]) && $id === 'server';
        ?>
            <details class="ai-example model-catalog-group" id="catalog-<?= $escape($id) ?>"<?= $query !== '' || $subscriptionOnly || $id === $provider || $showFocused ? ' open' : '' ?>>
                <summary><?= $escape($name) ?> <span class="lbb-badge lbb-badge--outline"><?= $group['count'] ?></span></summary>
                <div class="model-table-scroll" role="region" tabindex="0" aria-label="<?= $escape($name) ?>">
                    <table class="lbb-table model-table">
                        <thead><tr>
                            <?php foreach (['Modell', 'Familie', 'Abrechnung', 'Rollen', 'Aktionen'] as $column): ?>
                                <th scope="col"><?= $escape($t($column)) ?></th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($group['models'] as $entry):
                            $entryId = $entry['id'];
                            $owned = $entry['provider'] !== null;
                            $roleLink = static fn (string $role): string => '/settings/ai/model-prompt?'.http_build_query(
                                ['role'=>$role] + ($owned ? ['provider'=>$id, 'model'=>$entry['model']] : ['profile'=>$entryId]), '', '&', PHP_QUERY_RFC3986);
                        ?>
                            <tr id="profile-<?= $escape($entryId) ?>" data-catalog-model="<?= $escape($entry['model']) ?>">
                                <th scope="row"><code><?= $escape($entry['model']) ?></code></th>
                                <td><?= $escape($entry['family'] ?? $t('Unbekannt')) ?></td>
                                <td>
                                    <?= $escape($billing($entry)) ?>
                                    <?php if ($entry['billing'] === 'metered' && $entry['price']): ?>
                                        <small><?= $escape($rate($entry['price'])) ?></small>
                                    <?php elseif ($entry['billing'] === 'metered' && $entry['catalogPrice']): ?>
                                        <small><?= $escape($t('Katalogpreis {rate}', ['rate'=>$rate($entry['catalogPrice'])])) ?></small>
                                    <?php endif; ?>
                                    <?php if (!in_array($entry['availability'], ['ready', 'missing_price'], true)): ?>
                                        <small><?= $escape($t(ModelRouteOverview::availabilityReason($entry['availability']))) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!$entry['roles']): ?>—<?php endif; ?>
                                    <?php foreach ($entry['roles'] as $roleName):
                                        $defaultId = $entry['billing'] === 'cli' ? $config['manualDefaults'][$roleName] : $config['defaults'][$roleName];
                                    ?>
                                        <small><?= $escape($labels[$roleName]) ?><?= $entryId === $defaultId ? ' · '.$escape($t('Standard')) : '' ?></small>
                                    <?php endforeach; ?>
                                </td>
                                <td class="model-catalog-actions">
                                    <?php foreach ($labels as $roleName=>$label):
                                        $assigned = in_array($roleName, $entry['roles'], true);
                                        $roleDefault = $entry['billing'] === 'cli' ? $config['manualDefaults'][$roleName] : $config['defaults'][$roleName];
                                    ?>
                                        <?php if ($assigned): ?>
                                            <a href="<?= $escape($roleLink($roleName)) ?>"><?= $escape($t('Systemprompt für {role}', ['role'=>$label])) ?></a>
                                        <?php endif; ?>
                                        <?php if ($owned && (!$assigned || $entryId !== $roleDefault)): ?>
                                            <form method="post" action="<?= $escape($url(['role'=>$roleName, 'provider'=>$id, 'page'=>$group['page']] + $catalogParams, 'catalog-'.$id)) ?>">
                                                <?php $fields($assigned ? 'remove' : 'add'); ?>
                                                <input type="hidden" name="catalog_provider" value="<?= $escape($id) ?>">
                                                <input type="hidden" name="q" value="<?= $escape($query) ?>">
                                                <input type="hidden" name="subscription" value="<?= $subscriptionOnly ? '1' : '' ?>">
                                                <input type="hidden" name="page" value="<?= $group['page'] ?>">
                                                <?php if (!$assigned && $usesSubscription($entry)) $subscriptionConfirmation(true); ?>
                                                <button class="lbb-btn" name="<?= $assigned ? 'remove' : 'models[]' ?>" value="<?= $escape($entryId) ?>">
                                                    <?= $escape($t($assigned ? 'Als {role} entfernen' : 'Als {role} hinzufügen', ['role'=>$label])) ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                    <?php if ($owned && $entry['billing'] !== 'cli'):
                                        $billingRole = $entry['roles'][0] ?? 'writer';
                                        $setup = '/ai/connections/'.$id.'?'.http_build_query(
                                            ['step'=>'assign', 'forRole'=>$billingRole, 'role'=>$billingRole, 'model'=>$entry['model']], '', '&', PHP_QUERY_RFC3986).'#model-billing';
                                    ?>
                                        <a href="<?= $escape($setup) ?>"><?= $escape($t($entry['availability'] === 'missing_price' ? 'Tarif ergänzen' : 'Abrechnungsart ändern')) ?></a>
                                    <?php elseif (!$owned && $entry['availability'] === 'missing_price'): ?>
                                        <small><?= $escape($t('Hinterlege für dieses Profil einen Token-Tarif im Modellregister auf dem Server.')) ?></small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($group['last'] > 1): ?>
                    <nav class="model-pagination" aria-label="<?= $escape($t('Modellkatalog {provider}', ['provider'=>$name])) ?>">
                        <?php if ($group['page'] > 1): ?><a href="<?= $escape($url($catalogParams + ['provider'=>$id, 'page'=>$group['page']-1], 'catalog-'.$id)) ?>"><?= $escape($t('Zurück')) ?></a><?php endif; ?>
                        <span><?= $escape($t('Seite {page} von {last}', ['page'=>$group['page'], 'last'=>$group['last']])) ?></span>
                        <?php if ($group['page'] < $group['last']): ?><a href="<?= $escape($url($catalogParams + ['provider'=>$id, 'page'=>$group['page']+1], 'catalog-'.$id)) ?>"><?= $escape($t('Nächste Seite')) ?></a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
    </div>
</section>
