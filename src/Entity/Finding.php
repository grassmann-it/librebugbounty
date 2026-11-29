<?php

namespace App\Entity;

use App\Repository\FindingRepository;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\ReviewState;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: FindingRepository::class)]
#[ORM\Table(name: 'finding')]
#[ORM\UniqueConstraint(name: 'uniq_finding_domain_url', columns: ['domain_id', 'url'])]
#[ORM\Index(name: 'idx_finding_list_order', columns: ['submitted_at', 'created_at'])]
#[ORM\Index(name: 'idx_finding_intake_submitted_at', columns: ['submitted_at'])]
#[ORM\Index(name: 'idx_finding_next_due', columns: ['next_due_at'])]
#[ORM\HasLifecycleCallbacks]
class Finding extends AbstractTimestampedEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: Domain::class, inversedBy: 'findings')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Domain $domain;

    #[ORM\Column(type: 'string', length: 255)]
    private string $title;

    #[ORM\Column(type: 'string', length: 32)]
    private string $type;

    #[ORM\Column(type: 'string', length: 20)]
    private string $severity = 'medium';

    #[ORM\Column(type: 'string', length: 20)]
    private string $status = 'new';

    #[ORM\Column(type: 'text')]
    private string $url;

    /** Original url remains the intake/deduplication identity. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $pocUrl = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $pocRevision = 0;

    #[ORM\Column(type: 'string', length: 10)]
    private string $method = 'GET';

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $requestParams = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $payload = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $expectedEvidence = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $expectedMarkerRevision = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $privateNotes = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $reportUrl = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $reportedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $submittedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $notifiedOwnerAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $contactedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastRetestedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $nextDueAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $fixedReviewDueAt = null;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $fixedReviewObservationId = null;

    #[ORM\Column(type: 'string', length: 32, nullable: true)]
    private ?string $reviewState = null;

    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    private ?string $manualAssessment = null;

    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    private ?string $discardReason = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $assessedAt = null;

    /** @var Collection<int, Evidence> */
    #[ORM\OneToMany(mappedBy: 'finding', targetEntity: Evidence::class)]
    private Collection $evidence;

    /** @var Collection<int, RetestRun> */
    #[ORM\OneToMany(mappedBy: 'finding', targetEntity: RetestRun::class)]
    private Collection $retestRuns;

    public function __construct()
    {
        $this->id = \Symfony\Component\Uid\Uuid::v4()->toRfc4122();
        $this->evidence = new ArrayCollection();
        $this->retestRuns = new ArrayCollection();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getDomain(): Domain
    {
        return $this->domain;
    }

    public function setDomain(Domain $domain): self
    {
        $this->domain = $domain;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        $this->type = $type;

        return $this;
    }

    public function getSeverity(): string
    {
        return $this->severity;
    }

    public function setSeverity(string $severity): self
    {
        $this->severity = $severity;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;
        if ($status !== FindingStatus::FIXED) {
            $this->fixedReviewDueAt = null;
            $this->fixedReviewObservationId = null;
        }

        return $this;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function setUrl(string $url): self
    {
        $this->url = $url;

        return $this;
    }

    public function getPocUrl(): string
    {
        return $this->pocUrl ?? $this->url;
    }

    public function getPocRevision(): int
    {
        return $this->pocRevision;
    }

    /** Persistence helper; user changes go through FindingPocService's revision check. */
    public function setPocUrl(?string $url, int $revision): self
    {
        if ($revision < 0) {
            throw new \InvalidArgumentException('The PoC revision must not be negative.');
        }
        $this->pocUrl = $url;
        $this->pocRevision = $revision;

        return $this;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function setMethod(string $method): self
    {
        $this->method = strtoupper($method);

        return $this;
    }

    public function getRequestParams(): ?array
    {
        return $this->requestParams;
    }

    public function setRequestParams(?array $requestParams): self
    {
        $this->requestParams = $requestParams;

        return $this;
    }

    public function getPayload(): ?string
    {
        return $this->payload;
    }

    public function setPayload(?string $payload): self
    {
        $this->payload = $payload;

        return $this;
    }

    public function getExpectedEvidence(): ?string
    {
        return $this->expectedEvidence;
    }

    public function setExpectedEvidence(?string $expectedEvidence): self
    {
        $this->expectedEvidence = $expectedEvidence;

        return $this;
    }

    public function getExpectedMarkerRevision(): int
    {
        return $this->expectedMarkerRevision;
    }

    public function changeExpectedEvidence(?string $expectedEvidence): void
    {
        if ($this->expectedEvidence !== $expectedEvidence) {
            $this->setExpectedEvidence($expectedEvidence);
            ++$this->expectedMarkerRevision;
        }
    }

    public function getPrivateNotes(): ?string
    {
        return $this->privateNotes;
    }

    public function setPrivateNotes(?string $privateNotes): self
    {
        $this->privateNotes = $privateNotes;

        return $this;
    }

    public function getReportUrl(): ?string
    {
        return $this->reportUrl;
    }

    public function setReportUrl(?string $reportUrl): self
    {
        $this->reportUrl = $reportUrl;

        return $this;
    }

    public function getReportedAt(): ?\DateTimeImmutable
    {
        return $this->reportedAt;
    }

    public function setReportedAt(?\DateTimeImmutable $reportedAt): self
    {
        $this->reportedAt = $reportedAt;

        return $this;
    }

    public function getSubmittedAt(): ?\DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function setSubmittedAt(?\DateTimeImmutable $submittedAt): self
    {
        $this->submittedAt = $submittedAt;

        return $this;
    }

    public function getNotifiedOwnerAt(): ?\DateTimeImmutable
    {
        return $this->notifiedOwnerAt;
    }

    public function setNotifiedOwnerAt(?\DateTimeImmutable $notifiedOwnerAt): self
    {
        $this->notifiedOwnerAt = $notifiedOwnerAt;

        return $this;
    }

    public function getContactedAt(): ?\DateTimeImmutable
    {
        return $this->contactedAt;
    }

    public function setContactedAt(?\DateTimeImmutable $contactedAt): self
    {
        $this->contactedAt = $contactedAt;

        return $this;
    }

    public function getLastRetestedAt(): ?\DateTimeImmutable
    {
        return $this->lastRetestedAt;
    }

    public function setLastRetestedAt(?\DateTimeImmutable $lastRetestedAt): self
    {
        $this->lastRetestedAt = $lastRetestedAt;

        return $this;
    }

    public function getNextDueAt(): ?\DateTimeImmutable
    {
        return $this->nextDueAt;
    }

    public function setNextDueAt(?\DateTimeImmutable $nextDueAt): self
    {
        $this->nextDueAt = $nextDueAt;

        return $this;
    }

    public function getReviewState(): ?string
    {
        return $this->reviewState;
    }

    public function getFixedReviewDueAt(): ?\DateTimeImmutable
    {
        return $this->fixedReviewDueAt;
    }

    public function getFixedReviewObservationId(): ?string
    {
        return $this->fixedReviewObservationId;
    }

    public function markFixedAfterInconclusiveRetest(\DateTimeImmutable $reviewDueAt, ?string $observationId = null): void
    {
        $this->status = FindingStatus::FIXED;
        $this->fixedReviewDueAt = $reviewDueAt;
        $this->fixedReviewObservationId = $observationId;
        $this->reviewState = null;
        $this->manualAssessment = null;
        $this->discardReason = null;
        $this->assessedAt = null;
    }

    public function setReviewState(?string $reviewState): self
    {
        $this->reviewState = $reviewState;

        return $this;
    }

    public function getManualAssessment(): ?string
    {
        return $this->manualAssessment;
    }

    public function getDiscardReason(): ?string
    {
        return $this->discardReason;
    }

    public function getAssessedAt(): ?\DateTimeImmutable
    {
        return $this->assessedAt;
    }

    public function setManualAssessment(string $assessment, ?string $discardReason, \DateTimeImmutable $assessedAt): self
    {
        ManualAssessment::validate($assessment, $discardReason);
        $this->manualAssessment = $assessment;
        $this->discardReason = $discardReason;
        $this->assessedAt = $assessedAt;
        $this->fixedReviewDueAt = null;
        $this->fixedReviewObservationId = null;

        return $this;
    }

    public function hasProtectedAssessment(): bool
    {
        // Legacy markers protect an existing decision without inventing its
        // historical source, date or reference observation.
        return $this->manualAssessment !== null
            || in_array($this->reviewState, [ReviewState::MANUALLY_CHECKED, ReviewState::CONFIRMED_FIXED], true);
    }

    public function isDiscarded(): bool
    {
        return $this->manualAssessment === ManualAssessment::DISCARDED
            || in_array($this->status, [FindingStatus::DUPLICATE, 'discarded'], true);
    }

    /** @return Collection<int, Evidence> */
    public function getEvidence(): Collection
    {
        return $this->evidence;
    }

    /** @return Collection<int, RetestRun> */
    public function getRetestRuns(): Collection
    {
        return $this->retestRuns;
    }
}
