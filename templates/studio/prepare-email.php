<?php
/** @var \App\Entity\Finding $finding */
/** @var array $initialState */
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$de = $locale === 'de';
$tr = static fn (string $de, string $en): string => $locale === 'de' ? $de : $en;
$workflowReturn ??= null;
$copy = $de ? [
    'title'=>'E-Mail vorbereiten', 'back'=>'Zurück zum Fall', 'eyebrow'=>'Meldung vorbereiten',
    'intro'=>'Aus den ausgewählten Erkenntnissen einen Entwurf erstellen und anschließend prüfen.',
    'draft'=>'Ungeprüfter Entwurf', 'draftStatus'=>'Entwurfsstatus', 'setup'=>'Vorbereitung', 'language'=>'Sprache des Entwurfs',
    'contact'=>'Gewählter Meldeweg', 'noContact'=>'Wähle zuerst einen Meldeweg im Fall.',
    'contactEdit'=>'Meldeweg im Fall bearbeiten', 'preview'=>'Angaben prüfen', 'previewTitle'=>'Das wird an OpenAI übermittelt',
    'data'=>$t('Die Anfrage enthält die Sprache und je nach Profil auch Domain, ausgewählte Erkenntnisse und Stilvorgaben. Empfänger und Originalnachweis setzt die Anwendung lokal ein.'),
    'profile'=>'Schreibprofil', 'profileManage'=>'Profile und Beispielmails verwalten', 'profileHelp'=>'Eigene Anweisungen und Beispiele gestalten Betreff, Einleitung und Schluss. Die fachlichen Absätze bleiben fest vorgegeben.',
    'profileVersion'=>'Version', 'profileExamples'=>'Beispielmails', 'profileExample'=>'Beispielmail', 'profileBuiltin'=>'Integriertes Profil',
    'profileSharing'=>$tr('Die JSON-Vorschau blendet Profiltexte aus. OpenAI erhält die Stilvorgaben und passende Auszüge des gewählten Profils.', 'The JSON preview hides profile text. OpenAI receives writing guidance and relevant excerpts from the selected profile.'),
    'profileChanged'=>'Schreibprofil geändert. Bitte die Angaben erneut prüfen.', 'draftProfile'=>'Grundlage dieses Entwurfs',
    'manualProfile'=>$t('Die Anwendung erstellt den Starttext lokal und ergänzt hinterlegte feste Bausteine.'),
    'payload'=>'JSON-Vorschau ansehen', 'downloadRequest'=>'JSON-Vorschau herunterladen',
    'generate'=>'Mit OpenAI entwerfen', 'manual'=>'Ohne KI beginnen', 'localSource'=>'Lokal', 'review'=>'Betreff, Aussagen, PoC und Empfänger vor der Verwendung prüfen.',
    'empty'=>'Dein Entwurf erscheint hier', 'emptyHelp'=>'Prüfe zuerst die Angaben. Beginne anschließend lokal oder erstelle den Entwurf mit OpenAI.',
    'subject'=>'Betreff', 'body'=>'Nachricht', 'recipient'=>'Empfänger', 'portal'=>'Meldeportal',
    'local'=>'Lokale Änderungen werden nicht automatisch gespeichert. Lade den Text herunter oder lege einen Gmail-Entwurf an.',
    'copy'=>'Nachricht kopieren', 'copySubject'=>'Betreff kopieren', 'download'=>'Entwurf herunterladen', 'mailClient'=>'Im Mailprogramm öffnen',
    'signature'=>'Signatur (optional)', 'signatureHint'=>'Wird nicht an OpenAI übermittelt. Sie wird beim Kopieren, Herunterladen und im Gmail-Entwurf angehängt.',
    'generateAgain'=>'Neuen Entwurf erstellen', 'replace'=>'Vorhandenen Entwurf ersetzen',
    'replaceHelp'=>'Der vorhandene Text bleibt erhalten, bis ein neuer Entwurf erfolgreich erstellt wurde.',
    'notConfigured'=>'OpenAI ist noch nicht eingerichtet. Du kannst ohne KI beginnen oder die JSON-Vorschau herunterladen.',
    'setupDetails'=>'API-Verbindung einrichten',
    'unavailable'=>'Die Meldung kann mit diesem Fallstand noch nicht vorbereitet werden.',
    'noScript'=>'Zum Prüfen der API-Anfrage und Erstellen eines Entwurfs ist JavaScript erforderlich.',
    'previewDone'=>'Angaben bereit. Prüfe die Vorschau und erstelle anschließend den Entwurf.',
    'previewBusy'=>'Angaben werden geladen …', 'generateBusy'=>'OpenAI erstellt den Entwurf …',
    'generated'=>'Entwurf erstellt. Bitte vor der Verwendung prüfen.', 'copied'=>'Kopiert.',
    'queueModel'=>'Modell', 'queueOpened'=>'Gespeicherten Entwurf geöffnet. Prüfe den Text vor der Verwendung.',
    'copyFailed'=>'Kopieren ist hier nicht verfügbar. Markiere den Text oder lade den Entwurf herunter.',
    'downloaded'=>'Download vorbereitet.', 'network'=>'Verbindung fehlgeschlagen. Deine Eingaben bleiben erhalten.',
    'networkUnknown'=>'Die Verbindung wurde unterbrochen. Ob OpenAI den Entwurf erstellt hat, ist unbekannt. Deine Eingaben bleiben erhalten; es wurde kein zweiter Aufruf gestartet.',
    'timeout'=>'Die Anfrage hat zu lange gedauert. Das Ergebnis ist unbekannt; es wurde kein zweiter Aufruf gestartet.',
    'invalid'=>'Die Antwort konnte nicht verarbeitet werden. Deine Eingaben bleiben erhalten.',
    'changed'=>'Sprache geändert. Bitte die Angaben erneut prüfen.',
    'stale'=>'Der Fall, Meldeweg oder das Schreibprofil hat sich geändert. Bitte die Angaben erneut prüfen.',
    'leave'=>'Dein Entwurf wurde noch nicht heruntergeladen oder kopiert.',
    'requestFailed'=>'Die Anfrage ist fehlgeschlagen.', 'newPreview'=>'Angaben erneut prüfen',
    'certainty'=>['confirmed'=>'Bestätigt', 'suspected'=>'Verdacht', 'observed'=>'Beobachtet'],
    'findingLabels'=>['Internal information disclosure'=>'Offenlegung interner Informationen', 'SQL error message'=>'SQL-Fehlermeldung', 'SQL injection'=>'SQL-Injection'],
    'gmailTitle'=>'Als Gmail-Entwurf ablegen', 'gmailAccount'=>'Gmail-Konto', 'gmailReceiptAccount'=>'Konto dieses Versuchs',
    'gmailReview'=>'Ich habe Gmail-Konto, Empfänger, Betreff, Nachricht einschließlich PoC und Signatur geprüft.',
    'gmailCreate'=>'Gmail-Entwurf anlegen', 'gmailCreating'=>'Gmail-Entwurf wird angelegt …',
    'gmailOtherWorkspace'=>$t('Das Schreibprofil des vorhandenen Gmail-Entwurfs ist nicht verfügbar.'),
    'gmailHelp'=>'Übernimmt den hier sichtbaren Text und die Signatur in einen Entwurf. Die E-Mail wird nicht versendet.',
    'gmailUnconfigured'=>'Die Gmail-Verbindung ist noch nicht eingerichtet. Kopieren und Herunterladen sind bereits möglich.',
    'gmailPortal'=>'Für diesen Fall ist ein Meldeportal gewählt. Nutze den Text dort oder wähle zuerst einen E-Mail-Meldeweg im Fall.',
    'gmailCheck'=>'Status bei Gmail prüfen', 'gmailCheckLocal'=>'Gespeicherten Status prüfen', 'gmailChecking'=>'Entwurfsstatus wird geprüft …',
    'gmailOpen'=>'Gmail-Entwürfe öffnen', 'gmailDraftId'=>'Entwurfs-ID',
    'gmailUnknown'=>'Der Ausgang dieses Versuchs ist unbekannt. Prüfe den gespeicherten Status, bevor du fortfährst. Es wird kein weiterer Entwurf angelegt.',
    'gmailStale'=>'Der Fall, Meldeweg oder das Schreibprofil hat sich inzwischen geändert. Der Gmail-Entwurf kann bereits existieren; prüfe seine Angaben in Gmail.',
    'gmailLocked'=>'Die Fassung dieses Versuchs bleibt erhalten. Einen vorhandenen Gmail-Entwurf kannst du direkt in Gmail bearbeiten.',
    'gmailNoAttempt'=>'Es wurde kein Entwurfsversuch gespeichert. Prüfe den Text erneut, bevor du einen neuen Versuch startest.',
    'gmailRejectedSafe'=>'Es wurde kein Gmail-Entwurf angelegt. Prüfe die Verbindung und den Text erneut. Danach kannst du einen neuen Versuch starten.', 'gmailRetry'=>'Neuen Gmail-Versuch starten',
    'gmailOtherDraft'=>'Der gespeicherte Gmail-Versuch gehört zu einer anderen Textfassung. Der hier angezeigte lokale Text wurde damit nicht gespeichert. Lade ihn bei Bedarf herunter.',
    'gmailStates'=>['pending'=>'Entwurfsversuch gespeichert; Bestätigung steht aus.', 'uncertain'=>'Der Ausgang ist noch unklar. Bitte den vorhandenen Versuch prüfen.', 'verified'=>'Gmail-Entwurf angelegt und geprüft.', 'verification_failed'=>'Ein Entwurf wurde zurückgemeldet, konnte aber nicht vollständig geprüft werden.', 'rejected'=>'Der Entwurfsversuch wurde abgewiesen. Bitte den vorhandenen Status prüfen.'],
] : [
    'title'=>'Prepare email', 'back'=>'Back to case', 'eyebrow'=>'Prepare a report',
    'intro'=>'Create a draft from the selected findings, then review it.',
    'draft'=>'Unreviewed draft', 'draftStatus'=>'Draft status', 'setup'=>'Preparation', 'language'=>'Draft language',
    'contact'=>'Selected contact route', 'noContact'=>'Choose a contact route in the case first.',
    'contactEdit'=>'Edit contact route in case', 'preview'=>'Review details', 'previewTitle'=>'What will be shared with OpenAI',
    'data'=>$t('Die Anfrage enthält die Sprache und je nach Profil auch Domain, ausgewählte Erkenntnisse und Stilvorgaben. Empfänger und Originalnachweis setzt die Anwendung lokal ein.'),
    'profile'=>'Writing profile', 'profileManage'=>'Manage profiles and example emails', 'profileHelp'=>'Custom instructions and examples shape the subject, opening and closing. Technical paragraphs remain fixed.',
    'profileVersion'=>'Version', 'profileExamples'=>'example emails', 'profileExample'=>'example email', 'profileBuiltin'=>'Built-in profile',
    'profileSharing'=>$tr('Die JSON-Vorschau blendet Profiltexte aus. OpenAI erhält die Stilvorgaben und passende Auszüge des gewählten Profils.', 'The JSON preview hides profile text. OpenAI receives writing guidance and relevant excerpts from the selected profile.'),
    'profileChanged'=>'Writing profile changed. Review the details again.', 'draftProfile'=>'Basis for this draft',
    'manualProfile'=>$t('Die Anwendung erstellt den Starttext lokal und ergänzt hinterlegte feste Bausteine.'),
    'payload'=>'View JSON preview', 'downloadRequest'=>'Download JSON preview',
    'generate'=>'Draft with OpenAI', 'manual'=>'Start without AI', 'localSource'=>'Local', 'review'=>'Check the subject, statements, PoC and recipient before using the draft.',
    'empty'=>'Your draft will appear here', 'emptyHelp'=>'Review the details first. Then start locally or create your draft with OpenAI.',
    'subject'=>'Subject', 'body'=>'Message', 'recipient'=>'Recipient', 'portal'=>'Reporting portal',
    'local'=>'Local edits are not saved automatically. Download the text or create a Gmail draft.',
    'copy'=>'Copy message', 'copySubject'=>'Copy subject', 'download'=>'Download draft', 'mailClient'=>'Open in mail app',
    'signature'=>'Signature (optional)', 'signatureHint'=>'Not shared with OpenAI. It is appended when you copy, download or create a Gmail draft.',
    'generateAgain'=>'Create another draft', 'replace'=>'Replace existing draft',
    'replaceHelp'=>'The existing text stays intact until a new draft has been created successfully.',
    'notConfigured'=>'OpenAI is not configured yet. You can start without AI or download the JSON preview.',
    'setupDetails'=>'Set up API connection',
    'unavailable'=>'A report cannot be prepared from this case state yet.',
    'noScript'=>'JavaScript is required to review the API request and create a draft.',
    'previewDone'=>'Details ready. Review the preview, then create your draft.',
    'previewBusy'=>'Loading details …', 'generateBusy'=>'OpenAI is creating your draft …',
    'generated'=>'Draft created. Review it before use.', 'copied'=>'Copied.',
    'queueModel'=>'Model', 'queueOpened'=>'Saved draft opened. Review the text before use.',
    'copyFailed'=>'Copy is unavailable here. Select the text or download the draft.',
    'downloaded'=>'Download prepared.', 'network'=>'Connection failed. Your input has been kept.',
    'networkUnknown'=>'The connection was interrupted. It is unknown whether OpenAI completed the draft. Your input has been kept; no second request was started.',
    'timeout'=>'The request timed out. Its outcome is unknown; no second request was started.',
    'invalid'=>'The response could not be processed. Your input has been kept.',
    'changed'=>'Language changed. Review the details again.',
    'stale'=>'The case, contact route or writing profile changed. Review the details again.',
    'leave'=>'Your draft has not been downloaded or copied yet.',
    'requestFailed'=>'The request failed.', 'newPreview'=>'Review details again',
    'certainty'=>['confirmed'=>'Confirmed', 'suspected'=>'Suspected', 'observed'=>'Observed'], 'findingLabels'=>[],
    'gmailTitle'=>'Save as a Gmail draft', 'gmailAccount'=>'Gmail account', 'gmailReceiptAccount'=>'Account for this attempt',
    'gmailReview'=>'I have reviewed the Gmail account, recipient, subject, message including PoC, and signature.',
    'gmailCreate'=>'Create Gmail draft', 'gmailCreating'=>'Creating Gmail draft …',
    'gmailOtherWorkspace'=>$t('Das Schreibprofil des vorhandenen Gmail-Entwurfs ist nicht verfügbar.'),
    'gmailHelp'=>'Copies the visible text and signature into a draft. The email is not sent.',
    'gmailUnconfigured'=>'The Gmail connection is not configured yet. You can already copy or download the text.',
    'gmailPortal'=>'This case uses a reporting portal. Use the text there or select an email contact route in the case first.',
    'gmailCheck'=>'Check status with Gmail', 'gmailCheckLocal'=>'Check saved status', 'gmailChecking'=>'Checking draft status …',
    'gmailOpen'=>'Open Gmail drafts', 'gmailDraftId'=>'Draft ID',
    'gmailUnknown'=>'The outcome of this attempt is unknown. Check the saved status before continuing. No additional draft will be created.',
    'gmailStale'=>'The case, contact route or writing profile has since changed. The Gmail draft may already exist; review its details in Gmail.',
    'gmailLocked'=>'The text for this attempt is kept intact. You can edit an existing Gmail draft directly in Gmail.',
    'gmailNoAttempt'=>'No draft attempt was saved. Review the text again before starting a new attempt.',
    'gmailRejectedSafe'=>'No Gmail draft was created. Check the connection and review the text again, then you can start a new attempt.', 'gmailRetry'=>'Start a new Gmail attempt',
    'gmailOtherDraft'=>'The saved Gmail attempt belongs to a different version of the text. It did not save the local text shown here. Download your text if you need to keep it.',
    'gmailStates'=>['pending'=>'Draft attempt saved; confirmation is pending.', 'uncertain'=>'The outcome is still uncertain. Check the existing attempt.', 'verified'=>'Gmail draft created and verified.', 'verification_failed'=>'A draft was returned but could not be fully verified.', 'rejected'=>'The draft attempt was rejected. Check its existing status.'],
];
$findingPath = '/findings/'.rawurlencode($finding->getId());
$basePath = $findingPath.'/prepare-email';
$copy['gmailText'] = $t('gmail.verified_text');
$copy['writerText'] = $t('gmail.writer_text');
$copy['gmailTextOpened'] = $t('gmail.verified_text_opened');
$copy['gmailTextHelp'] = $t('gmail.verified_text_help');
$emailQueue = $initialState['emailQueue'] ?? [];
$queueBillingError ??= null;
$queueOptions = $emailQueue['options'] ?? [];
$queueJobs = $emailQueue['jobs'] ?? [];
$queueLanguage = $emailQueue['language'] ?? $locale;
$queueFormAvailable = $queueOptions && !empty($emailQueue['basis']);
$queueRecipient = $emailQueue['recipient'] ?? $initialState['contact']['destination'] ?? '';
$needsEmailContact = $queueOptions && !$queueFormAvailable && (($initialState['code'] ?? '') === 'contact_missing'
    || ($initialState['contact']['channel'] ?? '') === 'web');
$queueVisible = isset($emailQueue['available']) || !empty($emailQueue['error']) || $queueBillingError;
$openedJob = [];
if (isset($emailQueue['draft']['roundId'], $emailQueue['draft']['jobId'])) {
    $openedJob = ['round'=>$emailQueue['draft']['roundId'], 'job'=>$emailQueue['draft']['jobId'], 'contactBasis'=>$emailQueue['draft']['contactBasis'] ?? null];
}
$writerMatchesReceipt = false;
if (isset($emailQueue['draft'], $initialState['gmail']['receipt']['contentSha256'])) {
    $draft = $emailQueue['draft'];
    $receipt = $initialState['gmail']['receipt'];
    $browserBody = str_replace(["\r\n", "\r"], "\n", $draft['body']);
    foreach (array_unique([$draft['body'], $browserBody]) as $body) {
        $writerMatchesReceipt = $writerMatchesReceipt || hash_equals($receipt['contentSha256'],
            \App\Service\GmailDraftService::contentHash($receipt['account'], $draft['recipient'], $draft['subject'], $body));
    }
}
$queuePath = static fn (string $language) => $basePath.'?'.http_build_query(['queueLang'=>$language, 'return'=>$workflowReturn] + $openedJob, '', '&', PHP_QUERY_RFC3986);
$queueAction = $basePath.'/queue'.($workflowReturn === null ? '' : '?return='.rawurlencode($workflowReturn));
$queueData = $tr(
    '{provider} erhält die Sprache, freigegebene Erkenntnisse mit Prüfstatus, Fallkontext wie Domain oder betroffene Parameter und die konfigurierte Schreibanweisung. Empfänger und vollständiger PoC werden lokal eingefügt.',
    '{provider} receives the language, approved findings with their verification status, case context such as the domain or affected parameters, and the configured writing instructions. The recipient and full PoC are added locally.',
);
$queueLocal = $tr('Der Testlauf wird lokal ausgeführt.', 'The simulation runs locally.');
$queueChoose = $tr('Wähle ein Modell, um Anbieter und Datenumfang zu sehen.', 'Select a model to see the provider and what it receives.');
$queueSharing = static fn (array $option): string => $option['live'] ? str_replace('{provider}', $option['provider'], $queueData) : $queueLocal;
$queueDefaultOption = array_column($queueOptions, null, 'id')[$emailQueue['default'] ?? ''] ?? null;
$queueInitialSharing = isset($queueDefaultOption['estimate']) ? $queueSharing($queueDefaultOption) : $queueChoose;
$queueRefresh = $queuePath($queueLanguage);
$jobStates = [
    'queued'=>$tr('Wartet', 'Queued'), 'running'=>$tr('In Bearbeitung','Running'), 'done'=>$tr('Fertig','Ready'),
    'stale'=>$tr('Grundlage veraltet','Case data changed'), 'cancelled'=>$tr('Abgebrochen','Cancelled'),
    'missing_context'=>$tr('Kontext fehlt','Missing context'), 'refused'=>$tr('Vom Modell abgelehnt','Declined by model'),
    'budget_blocked'=>$t('Budget ausgeschöpft'), 'rate_limited'=>$tr('Anbieterlimit erreicht','Rate limited'),
    'sql_signal_unreviewed'=>$tr('SQL-Beobachtung prüfen','Review SQL observation'),
    'dependency_failed'=>$tr('Vorheriger Auftrag fehlgeschlagen','Earlier job failed'), 'invalid_output'=>$tr('Ungültige Antwort','Invalid response'),
    'config_changed'=>$tr('Konfiguration geändert','Configuration changed'), 'provider_error'=>$tr('Anbieterfehler','Provider error'),
    'invalid_request'=>$tr('Ungültige Anbieteranfrage','Invalid provider request'), 'timeout'=>$tr('Zeitüberschreitung','Timed out'),
    'timeout_unknown'=>$tr('Zeitüberschreitung','Timed out'), 'model_mismatch'=>$tr('Abweichendes Anbietermodell','Provider model mismatch'),
];
$hasPendingReview = static fn (array $reviews) => (bool) array_intersect(array_column($reviews, 'state'), ['queued','running']);
$pendingJobs = $hasPendingReview($emailQueue['draft']['reviews'] ?? [])
    || array_filter($queueJobs, static fn ($job) => $job['current']
        && (in_array($job['state'], ['queued','running'], true) || $hasPendingReview($job['reviews'] ?? [])));
$languageReturnPath = $queueVisible || $workflowReturn !== null ? $queueRefresh : $basePath;
$initialState['language'] = in_array($initialState['language'] ?? null, ['de', 'en'], true) ? $initialState['language'] : $locale;
$config = ['basePath'=>$basePath, 'csrfToken'=>$csrfToken, 'initialState'=>$initialState, 'copy'=>$copy,
    'writerMatchesReceipt'=>$writerMatchesReceipt];
$contact = $initialState['contact'] ?? [];
$writingProfiles = $initialState['profiles'] ?? [['id'=>'builtin', 'name'=>$copy['profileBuiltin'], 'revision'=>1, 'exampleCount'=>0]];
$defaultWritingProfile = $initialState['defaultProfileId'] ?? 'builtin';

$pageTitle = $copy['title'].' · '.$finding->getDomain()->getHostname();
$activeWorkspace = 'ai';
$workspaceSection = $workflowReturn === null ? 'rounds' : 'workflow';
$shellClass = 'email-shell';
$bodyAttributes = ['data-email-preparation' => true];
ob_start();
?>
<link rel="stylesheet" href="/css/email-preparation.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/email-preparation.css'), 0, 16) ?>">
  <script src="/js/email-preparation.js?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/js/email-preparation.js'), 0, 16) ?>" defer></script>
<link rel="stylesheet" href="/css/round-writing-style.css?v=<?= substr(hash_file('sha256', __DIR__.'/../../public/css/round-writing-style.css'), 0, 16) ?>">
<?php
$pageHead = ob_get_clean();
ob_start();
?>
    <main id="main" tabindex="-1" class="email-main">
      <a class="email-back" href="<?= $escape($findingPath) ?>">← <?= $escape($copy['back']) ?></a>
      <?php if ($workflowReturn !== null): ?><a class="email-back" href="<?= $escape($workflowReturn) ?>">← <?= $escape($t('Zum Ablauf')) ?></a><?php endif; ?>
      <header class="email-heading">
        <div><p class="studio-eyebrow"><?= $escape($copy['eyebrow']) ?></p><h1><?= $escape($copy['title']) ?></h1><p><?= $escape($copy['intro']) ?></p></div>
        <span class="email-domain"><?= $escape($finding->getDomain()->getHostname()) ?></span>
      </header>
      <?php if ($legacyDefaultToken !== null): ?>
        <form action="/settings/ai" method="post">
          <input type="hidden" name="_token" value="<?= $escape($legacyDefaultToken) ?>">
          <input type="hidden" name="action" value="adopt_legacy_default">
          <input type="hidden" name="returnFinding" value="<?= $escape($id) ?>">
          <button class="lbb-btn" type="submit"><?= $escape($t('Bisheriges Standardprofil übernehmen')) ?></button>
        </form>
      <?php endif; ?>
      <noscript><p class="email-notice"><?= $escape($copy['noScript']) ?></p></noscript>
      <p class="email-status" data-email-status role="status" aria-live="polite" aria-atomic="true"></p>
      <?php if ($queueVisible): ?>
      <section class="email-card email-queue" id="email-queue" aria-labelledby="email-queue-title">
        <h2 id="email-queue-title"><?= $tr('E-Mail-Entwürfe in der Warteschlange', 'Queued email drafts') ?></h2>
        <?php if (($emailQueue['available'] ?? true) === false): ?><p class="email-notice"><?= $tr('Die E-Mail-Warteschlange benötigt die Datenbankmigration Version20261124040000.', 'The email queue requires database migration Version20261124040000.') ?></p><?php endif; ?>
        <?php if (!empty($emailQueue['error'])): ?><p class="email-notice" data-tone="error" role="alert"><?= $escape($emailQueue['error']) ?></p><?php endif; ?>
        <?php if ($queueBillingError): ?><div class="email-notice" data-tone="error" role="alert"><?php $billingIssues = [$queueBillingError]; require __DIR__.'/report-billing-issues.php'; ?></div><?php endif; ?>
        <div class="email-queue-layout">
          <div>
          <?php if ($queueFormAvailable): ?>
          <form action="<?= $escape($queueAction) ?>" method="post" data-email-queue-form>
            <?php foreach (['_token'=>$csrfToken, 'language'=>$queueLanguage, 'round'=>$emailQueue['id'],
                        'basis'=>$emailQueue['basis'], 'catalog'=>$emailQueue['catalog']] as $name => $value): ?>
              <input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>">
            <?php endforeach; ?>
            <div class="email-queue-language">
              <strong id="email-queue-language"><?= $escape($copy['language']) ?></strong>
              <nav aria-labelledby="email-queue-language">
                <?php foreach (['de'=>'Deutsch','en'=>'English'] as $code=>$label): ?>
                  <a href="<?= $escape($queuePath($code).'#email-queue') ?>" lang="<?= $code ?>"<?= $queueLanguage === $code ? ' aria-current="page"' : '' ?>><?= $label ?></a>
                <?php endforeach; ?>
              </nav>
            </div>
            <p class="email-queue-contact"><strong><?= $escape($copy['recipient']) ?></strong> <?= $escape($queueRecipient) ?></p>
            <div class="email-field">
              <label for="email-queue-profile"><?= $tr('Modell und geschätzte Kosten pro Versuch', 'Model and estimated cost per attempt') ?></label>
              <select id="email-queue-profile" name="profile" aria-describedby="email-queue-data" required>
                <?php if (!in_array($emailQueue['default'], array_column($queueOptions,'id'), true)): ?><option value="" selected disabled><?= $escape(($emailQueue['defaultProfile']['label'] ?? '') !== '' ? $emailQueue['defaultProfile']['label'].' · '.$tr('derzeit nicht einsatzbereit','currently unavailable') : $tr('Modell auswählen','Choose a model')) ?></option><?php endif; ?>
                <?php foreach ($queueOptions as $option):
                    $price = $option['estimate'] === null ? $tr('Preis unbekannt', 'Price unavailable') : number_format($option['estimate'] / 1000000, 6, $de ? ',' : '.', '').' USD'; ?>
                  <option value="<?= $escape($option['id']) ?>" data-live="<?= $option['live'] ? '1' : '0' ?>"
                    data-sharing="<?= $escape($queueSharing($option)) ?>"<?= $option['id'] === $emailQueue['default'] && $option['estimate'] !== null ? ' selected' : '' ?><?= $option['estimate'] === null ? ' disabled' : '' ?>><?= $escape($option['label'].' · '.$price.($option['live'] ? '' : ' · '.$tr('Lokaler Testlauf', 'Local simulation'))) ?></option>
                <?php endforeach; ?>
              </select>
              <p class="email-hint" id="email-queue-data" data-email-queue-data data-choose="<?= $escape($queueChoose) ?>" aria-live="polite"><?= $escape($queueInitialSharing) ?></p>
            </div>
            <?php require __DIR__.'/round-writing-style.php'; ?>
            <?php if (array_filter($queueOptions, static fn ($option) => $option['live'] && $option['estimate'] !== null)): ?>
            <label class="email-gmail-review" data-email-queue-consent><input type="checkbox" name="live" value="1" aria-describedby="email-queue-data"> <?= $tr('Ich gebe die Übermittlung an den gewählten Anbieter und die angezeigten Kosten frei. Wenn ich einen Schreibstil auswähle, werden dessen Stilvorgaben und passende Profilauszüge mitgesendet.', 'I approve sharing this input with the selected provider and the estimated cost shown. If I select a writing style, its instructions and relevant profile excerpts are sent too.') ?></label>
            <?php endif; ?>
            <button type="submit" class="email-button email-primary"<?= array_filter($queueOptions, static fn ($option) => $option['estimate'] !== null) ? '' : ' disabled' ?>><?= $tr('Entwurf einreihen', 'Queue draft') ?></button>
          </form>
          <?php elseif ($needsEmailContact): ?>
          <div><a class="email-button" href="<?= $escape($findingPath) ?>#kontakte"><?= $tr('E-Mail-Meldeweg im Fall wählen','Select an email contact for this case') ?> →</a></div>
          <?php endif; ?>
          <?php if (!empty($emailQueue['available']) && !$queueOptions && empty($emailQueue['error'])): ?>
            <p class="email-hint"><?= $t('Kein einsatzbereites Writer-Modell verfügbar.') ?> <a href="/ai/models#role-writer"><?= $t('Writer-Modelle einrichten') ?></a></p>
          <?php endif; ?>
          <?php $billingIssues = $emailQueue['billingIssues']['writer'] ?? []; require __DIR__.'/report-billing-issues.php'; ?>
          </div>
          <div data-email-queue-jobs data-email-queue-pending="<?= $pendingJobs ? '1' : '0' ?>" data-email-queue-url="<?= $escape($queueRefresh) ?>" aria-live="polite" tabindex="-1">
            <h3><?= $tr('Aufträge dieses Falls', 'Jobs for this case') ?></h3>
            <?php if (!$queueJobs): ?>
              <p class="email-hint"><?= $tr('Für diesen Fall liegen noch keine E-Mail-Aufträge vor.', 'This case has no queued email drafts yet.') ?></p>
            <?php else: ?>
              <ul class="email-queue-jobs">
                <?php foreach ($queueJobs as $job):
                    $state = $job['current'] ? $job['state'] : 'stale';
                    $jobQuery = http_build_query(['round'=>$job['round'], 'job'=>$job['id'], 'return'=>$workflowReturn], '', '&', PHP_QUERY_RFC3986); ?>
                <li data-email-queue-job="<?= $escape($job['id']) ?>">
                  <strong><?= $escape($job['subject'] ?? $job['model']) ?></strong>
                  <?php if (!empty($job['subject'])): ?><span><?= $escape($job['model']) ?></span><?php endif; ?>
                  <span><?= $escape(strtoupper($job['language']).' · '.($jobStates[$state] ?? $tr('Status prüfen','Check status'))) ?><?= $job['accepted'] ? ' · '.$tr('Angenommen','Accepted') : '' ?></span>
                  <?php if (!empty($job['reviews'])): ?>
                    <span><?= $tr('Gegenlesen', 'Editorial review') ?> · <?= $escape(implode(', ', array_map(static fn ($review) => $review['model'].' · '.($jobStates[$review['state']] ?? $tr('Status prüfen','Check status')), $job['reviews']))) ?></span>
                  <?php endif; ?>
                  <div class="email-queue-links">
                    <?php if ($state === 'budget_blocked' || in_array('budget_blocked', array_column($job['reviews'] ?? [], 'state'), true)): ?>
                      <a href="<?= \App\Service\ReportRoundBillingIssue::BUDGET_URL ?>"><?= $t('Budget einstellen') ?></a>
                    <?php endif; ?>
                    <?php if ($state === 'done' && $job['canOpen']): ?>
                      <?php if (($openedJob['job'] ?? '') === $job['id']): ?>
                        <a href="#email-draft-title" aria-current="true"><?= $tr('Im Editor geöffnet','Open in the editor below') ?></a>
                      <?php else: ?>
                        <a href="<?= $escape($basePath.'?'.$jobQuery.'#email-draft-title') ?>"><?= $tr('Im Editor öffnen','Open in editor') ?></a>
                      <?php endif; ?>
                    <?php elseif (in_array($state, ['queued','running'], true)): ?>
                      <a href="<?= $escape($queueRefresh.'#email-queue') ?>"><?= $tr('Status aktualisieren','Refresh status') ?></a>
                    <?php elseif ($state === 'done'): ?>
                      <span><?= $tr('Im Editor derzeit nicht verfügbar','Currently unavailable in the editor') ?></span>
                    <?php endif; ?>
                    <a href="<?= $escape($findingPath.'/report-rounds?'.http_build_query(['round'=>$job['round'], 'return'=>$workflowReturn], '', '&', PHP_QUERY_RFC3986)) ?>"><?= $tr('Berichtsrunde','Report round') ?></a>
                  </div>
                </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
        </div>
      </section>
      <?php endif; ?>
      <div class="email-layout">
        <section class="email-card email-prepare" aria-labelledby="email-prepare-title">
          <h2 id="email-prepare-title"><span class="email-step" aria-hidden="true">1</span> <?= $escape($copy['setup']) ?></h2>
          <div class="email-field"><label for="email-language"><?= $escape($copy['language']) ?></label><select id="email-language" data-email-language><option value="de"<?= $initialState['language'] === 'de' ? ' selected' : '' ?>>Deutsch</option><option value="en"<?= $initialState['language'] === 'en' ? ' selected' : '' ?>>English</option></select></div>
          <div class="email-field"><label for="email-profile"><?= $escape($copy['profile']) ?></label><select id="email-profile" data-email-profile aria-describedby="email-profile-help"><?php foreach ($writingProfiles as $writingProfile): ?><option value="<?= $escape($writingProfile['id']) ?>"<?= $writingProfile['id'] === $defaultWritingProfile ? ' selected' : '' ?>><?= $escape($writingProfile['id'] === 'builtin' ? $copy['profileBuiltin'] : $writingProfile['name']) ?> · <?= $escape($copy['profileVersion']) ?> <?= $escape($writingProfile['revision']) ?></option><?php endforeach; ?></select><p class="email-hint" id="email-profile-help"><?= $escape($copy['profileHelp']) ?></p><a class="email-profile-link" href="/settings/ai"><?= $escape($copy['profileManage']) ?> →</a></div>
          <div class="email-contact"><h3><?= $escape($copy['contact']) ?></h3><p data-email-contact><?= $escape($contact['destination'] ?? $copy['noContact']) ?></p><a href="<?= $escape($findingPath) ?>#kontakte"><?= $escape($copy['contactEdit']) ?> →</a></div>
          <?php if (!($initialState['eligible'] ?? false)): ?><p class="email-notice" data-email-ineligible><?= $escape($initialState['error'] ?? $copy['unavailable']) ?></p><?php endif; ?>
          <button class="email-button" type="button" data-email-preview<?= !($initialState['eligible'] ?? false) ? ' disabled' : '' ?>><?= $escape($copy['preview']) ?></button>
          <section class="email-preview" data-email-preview-content hidden aria-labelledby="email-preview-title">
            <h3 id="email-preview-title"><?= $escape($copy['previewTitle']) ?></h3>
            <p class="email-hint"><?= $escape($copy['data']) ?></p>
            <p class="email-profile-summary" data-email-profile-summary></p><p class="email-hint" data-email-profile-sharing hidden><?= $escape($copy['profileSharing']) ?></p>
            <ul class="email-facts" data-email-facts></ul>
            <details class="email-payload"><summary><?= $escape($copy['payload']) ?></summary><pre data-email-payload tabindex="0"></pre><button class="email-text-button" type="button" data-email-download-request><?= $escape($copy['downloadRequest']) ?></button></details>
            <p class="email-model" data-email-model><?= $escape($initialState['model'] ?? '') ?></p>
            <div class="email-replace" data-email-replace hidden><label><input type="checkbox" data-email-replace-confirm> <?= $escape($copy['replace']) ?></label><p class="email-hint"><?= $escape($copy['replaceHelp']) ?></p></div>
            <button class="email-button email-primary" type="button" data-email-generate disabled><?= $escape($copy['generate']) ?></button>
            <button class="email-button email-manual" type="button" data-email-manual disabled><?= $escape($copy['manual']) ?></button>
          </section>
          <?php if (!($initialState['configured'] ?? false)): ?>
            <div class="email-notice"><p><?= $escape($copy['notConfigured']) ?></p><a href="/ai/connections/openai"><?= $escape($copy['setupDetails']) ?></a></div>
          <?php endif; ?>
        </section>
        <section class="email-card email-draft" aria-labelledby="email-draft-title">
          <div class="email-card-heading"><h2 id="email-draft-title"><span class="email-step" aria-hidden="true">2</span> <span data-email-draft-title><?= $escape($copy['draft']) ?></span></h2><span class="email-pill" data-email-draft-source hidden></span></div>
          <div class="email-empty" data-email-empty><svg viewBox="0 0 48 48" width="48" height="48" fill="none" aria-hidden="true"><rect x="5" y="10" width="38" height="28" rx="4" stroke="currentColor" stroke-width="1.5"/><path d="m6 12 18 14 18-14" stroke="currentColor" stroke-width="1.5"/></svg><h3><?= $escape($copy['empty']) ?></h3><p><?= $escape($copy['emptyHelp']) ?></p></div>
          <div data-email-editor hidden>
            <p class="email-review-note"><?= $escape($copy['review']) ?></p>
            <p class="email-hint email-draft-profile" data-email-draft-profile></p><p class="email-hint email-manual-note" data-email-manual-note hidden><?= $escape($copy['manualProfile']) ?></p>
            <?php if ($openedJob): ?>
              <div class="email-editor-reviews" data-email-review-for="<?= $escape($openedJob['job']) ?>" aria-live="polite">
                <?php foreach ($emailQueue['draft']['reviews'] ?? [] as $review):
                    $verdict = match ($review['verdict']) {
                        'approved' => $tr('Text freigegeben', 'Text approved'),
                        'changes_requested' => $tr('Änderungen vorgeschlagen', 'Changes suggested'),
                        'missing_context' => $tr('Kontext fehlt', 'Missing context'),
                        default => $jobStates[$review['state']] ?? $tr('Status prüfen','Check status'),
                    }; ?>
                  <section class="email-editor-review">
                    <h3><?= $tr('Gegenlesen der gespeicherten Textfassung', 'Editorial review of the saved draft') ?></h3>
                    <p><strong><?= $escape($verdict) ?></strong> · <?= $escape($review['model']) ?></p>
                    <?php if ($review['feedback']): ?><p><?= $escape($review['feedback']) ?></p><?php endif; ?>
                  </section>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <div class="email-recipient" data-email-recipient-wrap><strong data-email-recipient-label><?= $escape($copy['recipient']) ?></strong><span data-email-recipient></span></div>
            <div class="email-field"><label for="email-subject"><?= $escape($copy['subject']) ?></label><input id="email-subject" data-email-subject type="text" maxlength="300" autocomplete="off"><button class="email-text-button" type="button" data-email-copy-subject><?= $escape($copy['copySubject']) ?></button></div>
            <div class="email-field"><label for="email-body"><?= $escape($copy['body']) ?></label><textarea id="email-body" data-email-body rows="18" autocomplete="off" spellcheck="true"></textarea></div>
            <div class="email-field"><label for="email-signature"><?= $escape($copy['signature']) ?></label><textarea id="email-signature" data-email-signature rows="3" maxlength="4000" autocomplete="off" aria-describedby="email-signature-help"></textarea><p class="email-hint" id="email-signature-help"><?= $escape($copy['signatureHint']) ?></p></div>
            <p class="email-hint"><?= $escape($copy['local']) ?></p>
            <div class="email-editor-actions"><button class="email-button email-primary" type="button" data-email-copy><?= $escape($copy['copy']) ?></button><a class="email-button" data-email-mail-client aria-describedby="email-mail-client-help" hidden><?= $escape($copy['mailClient']) ?> ↗</a><button class="email-button" type="button" data-email-download><?= $escape($copy['download']) ?></button></div>
            <p class="email-hint" id="email-mail-client-help" data-email-mail-client-help hidden><?= $escape($t('email.mail_client_tracking')) ?></p>
          </div>
          <section class="email-gmail" data-email-gmail hidden aria-labelledby="email-gmail-title">
            <h3 id="email-gmail-title"><?= $escape($copy['gmailTitle']) ?></h3>
            <p class="email-gmail-account"><strong><?= $escape($copy['gmailAccount']) ?>:</strong> <span data-email-gmail-account></span></p>
            <p class="email-hint" data-email-gmail-help><?= $escape($copy['gmailHelp']) ?></p>
            <div data-email-gmail-create-controls>
              <label class="email-gmail-review"><input type="checkbox" data-email-gmail-reviewed> <span><?= $escape($copy['gmailReview']) ?></span></label>
              <button class="email-button" type="button" data-email-gmail-create disabled><?= $escape($copy['gmailCreate']) ?></button>
            </div>
            <div class="email-gmail-receipt" data-email-gmail-receipt hidden>
              <p data-email-gmail-state role="status" aria-live="polite" aria-atomic="true"></p>
              <p class="email-gmail-id" data-email-gmail-receipt-account-wrap hidden><strong><?= $escape($copy['gmailReceiptAccount']) ?>:</strong> <span data-email-gmail-receipt-account></span></p>
              <p class="email-gmail-stale" data-email-gmail-stale hidden><?= $escape($copy['gmailStale']) ?></p>
              <p class="email-gmail-id" data-email-gmail-id-wrap hidden><strong><?= $escape($copy['gmailDraftId']) ?>:</strong> <code data-email-gmail-id></code></p>
              <div class="email-gmail-actions"><a class="email-button" data-email-gmail-open target="_blank" rel="noopener noreferrer" hidden><?= $escape($copy['gmailOpen']) ?> ↗</a><button class="email-button" type="button" data-email-gmail-check><?= $escape($copy['gmailCheck']) ?></button></div>
            </div>
          </section>
        </section>
      </div>
    </main>
<?php
$pageContent = ob_get_clean();
ob_start();
?>
<script id="email-preparation-config" type="application/json"><?= json_encode($config, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php
$pageEnd = ob_get_clean();
require __DIR__.'/layout.php';
