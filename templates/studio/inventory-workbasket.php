<?php
use App\Value\FindingReadLabels;

$today = \App\Service\DisclosureRecordService::today();
?>
        <p><a class="studio-view-link" href="/inbox"><?= $escape($t('inbox.view_all')) ?></a></p>
        <div class="studio-list-column-headings" aria-hidden="true"><?php foreach (['Fall', 'Fälligkeit', 'Nächster Schritt', 'Gewählter Meldeweg', 'Letzte Meldeaktivität', ''] as $label): ?><span><?= $escape($t($label)) ?></span><?php endforeach; ?></div>
        <ol class="studio-findings">
          <?php foreach ($view->findings as $finding): ?>
            <?php
            $detailUrl = '/findings/'.rawurlencode($finding->id).'?'.http_build_query(['return_to' => $returnPath], '', '&', PHP_QUERY_RFC3986);
            $assessmentTone = match ($finding->assessment) { 'confirmed' => 'confirmed', 'fixed' => 'fixed', 'discarded' => 'archived', default => 'unknown' };
            ?>
            <li>
              <article class="studio-finding-row" data-finding-id="<?= $escape($finding->id) ?>">
                <div class="studio-finding-identity">
                  <strong><?= $escape($finding->domain) ?></strong>
                  <?php if ($finding->reviewDeferred): ?><p class="studio-finding-record-meta" data-review-deferred><span><?= $escape($t('Zurückgestellt')) ?></span><?php if ($finding->reviewDeferredUntil !== null): ?><time datetime="<?= $escape($finding->reviewDeferredUntil->format(DATE_ATOM)) ?>"><?= $escape($formatTime($finding->reviewDeferredUntil)) ?></time><?php endif; ?></p><?php endif; ?>
                  <?php if ($finding->pursuit === 'closed' || $finding->checksBlocked || $finding->contactBlocked): ?><p class="studio-finding-record-meta" data-work-status><?php if ($finding->pursuit === 'closed'): ?><span><?= $escape($t('Nicht weiterverfolgen')) ?></span><?php endif; ?><?php if ($finding->checksBlocked): ?><span><?= $escape($t('Prüfungen gesperrt')) ?></span><?php endif; ?><?php if ($finding->contactBlocked): ?><span><?= $escape($t('Kontakt gesperrt')) ?></span><?php endif; ?></p><?php endif; ?>
                  <p class="studio-finding-title"><?= $escape($finding->title) ?></p>
                  <p class="studio-finding-url" title="<?= $escape($finding->url) ?>"><?= $escape($finding->url) ?></p>
                  <p class="studio-finding-record-meta"><code><?= $escape(substr($finding->id, 0, 8)) ?></code><span><?= $escape($finding->type) ?></span><span><?= $escape($finding->severity) ?></span></p>
                  <span class="studio-finding-state" data-tone="<?= $escape($assessmentTone) ?>"><?= $escape($t(FindingReadLabels::assessment($finding->assessment, $finding->discardReason))) ?></span>
                  <?php
                    $workbasketBadgeSummary = \App\Service\CribrumFindingSummary::fromReadView($finding, $locale);
                    $workbasketAdditional = array_values(array_filter($workbasketBadgeSummary['badges'], static fn (array $badge): bool => $badge['additional'] && $badge['known']));
                    usort($workbasketAdditional, static fn (array $a, array $b): int => ($b['state'] === 'suspected' ? 1 : 0) <=> ($a['state'] === 'suspected' ? 1 : 0));
                    $workbasketSignalLabels = array_map(static fn (array $badge): string => $badge['label'].' · '.\App\Value\CribrumBadgeCatalog::stateLabel($badge['state'], $locale), array_slice($workbasketAdditional, 0, 2));
                    $workbasketHiddenSignals = count($workbasketAdditional) - count($workbasketSignalLabels);
                  ?><details class="studio-finding-cribrum-toggle" data-dimension="cribrum-secondary"><summary><?= $escape(($locale === 'de' ? 'Cribrum-Erkenntnisse: ' : 'Cribrum findings: ').count($workbasketBadgeSummary['badges'])) ?><?php if ($workbasketSignalLabels !== []): ?> · <span class="studio-finding-cribrum-signals"><?= $escape(implode(' / ', $workbasketSignalLabels)) ?><?= $workbasketHiddenSignals > 0 ? $escape(' +'.$workbasketHiddenSignals) : '' ?></span><?php endif; ?><?php if ($workbasketBadgeSummary['projectionStatus'] !== 'current'): ?> · <?= $escape($locale === 'de' ? 'Auswertung nicht aktuell oder fehlt' : 'Evaluation out of date or missing') ?><?php endif; ?><?php if ($finding->reviewNotice): ?> · <?= $escape($locale === 'de' ? 'Sichtung erforderlich' : 'Review required') ?><?php endif; ?></summary>
                  <?php $reportProjection = $finding->reportProjection; $reportSummaryCompact = true; require __DIR__.'/report-summary.php'; ?>
                  </details>
                  <details class="studio-finding-history" data-dimension="history"><summary><?= $escape($t('Historische Werte · Diagnose')) ?></summary><p><?= $escape($t('Historischer Status')) ?>: <code><?= $escape($finding->legacyStatus) ?></code> · <?= $escape($t('Frühere Review-Markierung')) ?>: <code><?= $escape($finding->legacyReviewState ?? $t('Kein Review-Wert')) ?></code><br><?= $escape($t($finding->assessment === null ? 'Historische Herkunft unklar; keine manuelle Entscheidung nachträglich abgeleitet.' : 'Kompatibilitätswerte; die manuelle Bewertung wird gesondert aufgezeichnet.')) ?></p></details>
                </div>
                  <div class="studio-finding-dimension" data-dimension="reminder"><span class="studio-finding-mobile-label"><?= $escape($t('Fälligkeit')) ?></span>
                    <?php if ($finding->reminderDueOn !== null && $finding->reminderDueOn !== ''): ?>
                      <time datetime="<?= $escape($finding->reminderDueOn) ?>"><?= $escape($formatDate($finding->reminderDueOn)) ?></time>
                      <span class="studio-finding-state" data-tone="<?= $finding->reminderDueOn < $today ? 'overdue' : ($finding->reminderDueOn === $today ? 'today' : 'neutral') ?>"><?= $escape($t($finding->reminderDueOn < $today ? 'Überfällig' : ($finding->reminderDueOn === $today ? 'Heute' : 'Geplant'))) ?></span>
                    <?php else: ?><span><?= $escape($t('inbox.undated')) ?></span><?php endif; ?>
                  </div>
                  <div class="studio-finding-dimension" data-dimension="next-step"><span class="studio-finding-mobile-label"><?= $escape($t('Nächster Schritt')) ?></span><span><?= $escape($finding->reminderNextStep ?? '') ?></span></div>
                  <div class="studio-finding-dimension" data-dimension="contact-route"><span class="studio-finding-mobile-label"><?= $escape($t('Gewählter Meldeweg')) ?></span>
                    <?php if ($finding->contactRouteChannel !== null): ?><span><?= $escape($t(\App\Service\DisclosureRecordService::CHANNELS[$finding->contactRouteChannel] ?? $finding->contactRouteChannel)) ?></span><small><?= $escape($finding->contactRouteDestination) ?></small>
                    <?php else: ?><span><?= $escape($t('Kein Meldeweg gewählt')) ?></span><?php endif; ?>
                  </div>
                  <div class="studio-finding-dimension" data-dimension="disclosure-activity"><span class="studio-finding-mobile-label"><?= $escape($t('Letzte Meldeaktivität')) ?></span>
                    <?php if ($finding->lastDisclosureActivityOn !== null): ?><span><?= $escape($t(\App\Service\DisclosureRecordService::ACTIVITIES[$finding->lastDisclosureActivity] ?? $finding->lastDisclosureActivity)) ?></span><time datetime="<?= $escape($finding->lastDisclosureActivityOn) ?>"><?= $escape($formatDate($finding->lastDisclosureActivityOn)) ?></time>
                    <?php else: ?><span><?= $escape($t('Keine Meldeaktivität erfasst')) ?></span><?php endif; ?>
                  </div>
                <a class="studio-finding-open" href="<?= $escape($detailUrl) ?>" aria-label="<?= $escape($t('Fall {domain} öffnen', ['domain' => $finding->domain])) ?>"><?= $escape($t('Fall öffnen')) ?> <span aria-hidden="true">↗</span></a>
              </article>
            </li>
          <?php endforeach; ?>
        </ol>
