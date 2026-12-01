<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;

/** Administrative handoff from either manual review form, inside the verdict transaction. */
final class ReviewContactHandoff
{
    public function __construct(private readonly ContactWorklist $list, private readonly SettingsService $settings,
        private readonly ReportProjectionService $reports, private readonly ContactWorkflowRules $rules) {}

    public function available(): bool { return $this->list->available(); }

    public function stageDefault(Finding $finding): ?int
    {
        if (!$this->rules->stagedRulesAvailable()) return null;
        return (int)($this->rules->stagedRule($finding, 'auto', false)['target_stage'] ?? 0);
    }

    public function boardPath(string $id): ?string
    {
        if (!$this->available() || !$this->list->contains($id)) return null;
        return '/ai/contact-queue?page='.$this->list->pageOf($id).'#case-'.$id;
    }

    public function confirmed(Finding $finding, bool|int|null $stage): void
    {
        if ($this->rules->stagedRulesAvailable()) {
            if ($stage === 0) return;
            if ($this->reports->available() && !$this->reports->isCurrent($finding)) $this->reports->refresh($finding);
            $this->rules->afterReview($finding, is_int($stage) ? $stage : null);
            return;
        }
        $auto = $this->rules->hasAutoRules();
        $staged = ($stage ?? $this->settings->getBool('review.contact_board')) && $this->available() && $this->list->add($finding->getId());
        if (!$auto && !$staged) return;
        // Saving a manual judgment invalidates the old report snapshot. Selection-based review
        // already rebuilt it. Other review forms retain the existing facts in a local refresh.
        if ($this->reports->available() && !$this->reports->isCurrent($finding)) $this->reports->refresh($finding);
        if ($auto) $this->rules->afterReview($finding);
    }
}
