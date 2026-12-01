<?php if ($finding !== null || $reviewBackAvailable): ?>
      <section class="review-action-dock" aria-label="<?= $escape($t('Entscheidung für den angezeigten Fall')) ?>" data-review-dock data-review-action-dock>
        <div class="review-dock-inner" data-review-dock-inner>
          <div class="review-dock-decisions">
            <div class="review-dock-switch">
              <div class="review-delay">
                <p class="review-delay-status" role="status" aria-live="polite" data-review-delay-status></p>
                <progress class="review-delay-progress" data-review-delay-progress max="1" value="0" hidden></progress>
              </div>
            </div>
            <div class="review-dock-notices">
              <?php if (in_array('classification_changed', array_column($view->triggeringObservations, 'reason'), true)): ?><button class="review-button lbb-btn lbb-btn--small" type="submit" form="review-assessment-form" name="assessment" value="acknowledge_change"<?= !$canAcknowledge ? ' disabled' : '' ?>><?= $escape($t('Geprüft · Klassifikationshinweis erledigen')) ?></button><?php endif; ?>
              <?php if (($reportProjection['wafBlockReview']['pending'] ?? false) || in_array('waf_block', array_column($view->triggeringObservations, 'reason'), true)): ?><button class="review-button lbb-btn lbb-btn--small" type="submit" form="review-assessment-form" name="assessment" value="acknowledge_waf_block"<?= !$canAcknowledge ? ' disabled' : '' ?>><?= $escape($t('Geprüft · WAF-Hinweis erledigen')) ?></button><?php endif; ?>
              <?php if ($canKeep): ?><button class="review-button lbb-btn lbb-btn--small review-button-keep" type="submit" form="review-assessment-form" name="assessment" value="keep" data-review-keep<?= !$canAssess ? ' disabled' : '' ?>><?= $escape($t('Geprüft · Bewertung behalten')) ?></button><?php endif; ?>
            </div>
            <div class="review-keypad" role="group" aria-label="<?= $escape($t('Prüftasten')) ?>">
              <div class="review-pad-bar">
                <div class="review-pad-stage" data-review-stage-slot>
                  <?php if ($canAssess && isset($reviewStageTarget)): ?>
                    <label><?= $escape($t('stages.after_verdict')) ?>
                      <select form="review-assessment-form" name="stage_target">
                        <option value="0"><?= $escape($t('stages.no_enqueue')) ?></option>
                        <?php for ($step = 1; $step <= 5; ++$step): ?>
                          <option value="<?= $step ?>"<?= $step === $reviewStageTarget ? ' selected' : '' ?>><?= $escape($t('stages.'.$step)) ?></option>
                        <?php endfor; ?>
                      </select>
                    </label>
                  <?php elseif ($canAssess && ($reviewContactBoardAvailable ?? false)): ?>
                    <input type="hidden" form="review-assessment-form" name="contact_board" value="0">
                    <label class="review-contact-board"><input type="checkbox" role="switch" form="review-assessment-form" name="contact_board" value="1"<?= ($reviewContactBoard ?? false) ? ' checked' : '' ?>> <?= $escape($t('Verwundbar → Kontaktboard')) ?></label>
                  <?php endif; ?>
                </div>
                <?php if ($finding !== null): ?>
                  <details class="review-more" data-review-menu<?= ($submitted['assessment'] ?? '') === 'discarded' ? ' open' : '' ?>>
                    <summary data-shortcut-action="review.menu"><?= $escape($t('Mehr')) ?> <kbd data-shortcut-hint="review.menu" hidden>M</kbd></summary>
                    <div class="review-more-panel" data-review-menu-panel>
                      <?php
                      $recoveryFindingId = $finding->getId();
                      $recoveryContextToken = $contextToken;
                      $recoveryDisposition = $detail->reviewDisposition;
                      $recoveryTrailId = $reviewTrailId;
                      $recoveryTrailVersion = $reviewTrailVersion;
                      $recoveryButtonClass = 'lbb-btn lbb-btn--small';
                      $recoveryResumeInBanner = $isDeferred;
                      require dirname(__DIR__).'/review-recovery.php';
                      ?>
                      <details class="review-discard" data-review-discard<?= ($submitted['assessment'] ?? '') === 'discarded' ? ' open' : '' ?>>
                        <summary><?= $escape($t('Fall verwerfen')) ?></summary>
                        <p><?= $escape($t('Der Fall bleibt gespeichert und wird im normalen Arbeiten ignoriert. Ein unzureichendes Bild kannst du stattdessen überspringen.')) ?></p>
                        <label for="review-discard-reason"><?= $escape($t('Grund')) ?>
                          <select id="review-discard-reason" name="discard_reason" form="review-assessment-form"<?= !$canAssess ? ' disabled' : '' ?>>
                            <option value=""><?= $escape($t('Ohne besonderen Grund')) ?></option>
                            <option value="duplicate"<?= ($submitted['discard_reason'] ?? '') === 'duplicate' ? ' selected' : '' ?>><?= $escape($t('Duplikat')) ?></option>
                          </select>
                        </label>
                        <button class="review-button lbb-btn lbb-btn--small lbb-btn--danger" type="submit" name="assessment" value="discarded" form="review-assessment-form"<?= !$canAssess ? ' disabled' : '' ?>><?= $escape($t('Verwerfen speichern')) ?></button>
                      </details>
                      <?php if ($reviewResetTokenId !== null): ?>
                        <details class="review-reset">
                          <summary><?= $escape($t('Bewertung zurücksetzen')) ?></summary>
                          <form method="post" action="<?= $escape('/review/'.$finding->getId().'/reset-assessment') ?>" id="review-reset-form" data-review-reset-form autocomplete="off">
                            <?= $csrfField($reviewResetTokenId) ?>
                            <input type="hidden" name="trail_id" value="<?= $escape($reviewTrailId) ?>">
                            <input type="hidden" name="trail_version" value="<?= $reviewTrailVersion ?>">
                            <input type="hidden" name="displayed_evidence_id" value="<?= $escape($selectedEvidenceId ?? '') ?>" data-review-displayed-evidence>
                            <p><?= $escape($t('Der angezeigte Fall wird auf unbewertet gesetzt. Frühere Bewertungen bleiben im Verlauf erhalten.')) ?></p>
                            <label><input type="checkbox" name="confirm_reset" value="1" required> <?= $escape($t('Die Bewertung dieses Falls zurücksetzen.')) ?></label>
                            <button class="review-button lbb-btn lbb-btn--small lbb-btn--danger" type="submit"><?= $escape($t('Bewertung zurücksetzen')) ?></button>
                          </form>
                        </details>
                      <?php endif; ?>
                    </div>
                  </details>
                <?php endif; ?>
                <?php if ($canQuickDefer): ?>
                  <button class="review-button lbb-btn lbb-btn--small review-key-quick-defer" data-shortcut-action="review.quick_defer" type="submit" form="review-quick-defer-form" data-review-quick-defer title="<?= $escape($t('Offline/Wartung')) ?>"><kbd data-shortcut-hint="review.quick_defer" aria-hidden="true" hidden>D</kbd><span><?= $escape($t('Offline')) ?></span></button>
                <?php endif; ?>
              </div>
              <div class="review-pad">
                <?php if ($canOpenPoc): ?><a class="review-button lbb-btn lbb-btn--small review-key-poc" data-shortcut-action="review.poc" href="<?= $escape($pocUrl) ?>" target="_blank" rel="noopener noreferrer" data-review-poc-open><kbd data-shortcut-hint="review.poc" hidden>↑</kbd><span><?= $escape($t('PoC öffnen')) ?></span></a><?php else: ?><button class="review-button lbb-btn lbb-btn--small review-key-poc" data-shortcut-action="review.poc" type="button" disabled><kbd data-shortcut-hint="review.poc" hidden>↑</kbd><span><?= $escape($t('PoC öffnen')) ?></span></button><?php endif; ?>
                <button class="review-button lbb-btn lbb-btn--small review-button-fixed review-key-fixed" data-shortcut-action="review.fixed" type="submit" form="review-assessment-form" name="assessment" value="fixed" data-review-fixed<?= !$canAssess ? ' disabled' : '' ?>><kbd data-shortcut-hint="review.fixed" aria-hidden="true" hidden>←</kbd><span><?= $escape($fixedLabel) ?></span></button>
                <button class="review-button lbb-btn lbb-btn--small review-key-skip" data-shortcut-action="review.skip" type="submit" form="review-skip-form" data-review-skip<?= $finding === null ? ' disabled' : '' ?>><kbd data-shortcut-hint="review.skip" data-shortcut-compact aria-hidden="true" hidden>↵</kbd><span><?= $escape($t('Überspringen')) ?></span></button>
                <button class="review-button lbb-btn lbb-btn--small review-key-confirm" data-shortcut-action="review.confirmed" type="submit" form="review-assessment-form" name="assessment" value="confirmed" data-review-confirm<?= !$canAssess ? ' disabled' : '' ?>><span><?= $escape($confirmedLabel) ?></span><kbd data-shortcut-hint="review.confirmed" aria-hidden="true" hidden>→</kbd></button>
                <button class="review-button lbb-btn lbb-btn--small lbb-btn--ghost review-key-back" data-shortcut-action="review.back" type="submit" form="review-back-form" title="<?= $escape($t('Vorherigen Fall ansehen')) ?>" data-review-back<?= !$reviewBackAvailable ? ' disabled' : '' ?>><kbd data-shortcut-hint="review.back" aria-hidden="true" hidden>↓</kbd><span><?= $escape($t('Zurück')) ?></span></button>
              </div>
            </div>
          </div>
          <p class="review-submit-status" role="status" aria-live="polite" data-review-submit-status></p>
        </div>
      </section>
    <?php endif; ?>
