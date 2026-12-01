    public static function auditFixtures(): iterable
    {
        $fixtures = json_decode(file_get_contents(__DIR__.'/fixtures/writer-contact-comparison/pages.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixtures as $key => $arguments) yield $key => [$key, ...$arguments];
    }

    #[DataProvider('auditFixtures')]
    public function testReviewDelta(string $key, string $host, array $pages, bool $conflict): void
    {
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        $finding = $this->finding($host);
        $visited = [];
        $http = new MockHttpClient(static function (string $method, string $url) use ($pages, &$visited): MockResponse {
            $path = parse_url($url, PHP_URL_PATH);
            $visited[] = $path;
            return isset($pages[$path]) ? new MockResponse($pages[$path], ['response_headers'=>['Content-Type: text/html; charset=utf-8']])
                : new MockResponse('', ['http_code'=>404]);
        });
        $this->securityOutcome = (new SecurityTxtProvider($http, new PublishedContactPage($http)))->discover($host);
        $model = [];
        $this->contactModel(static function (array $input) use (&$model, $conflict): array {
            $model = array_column($input['candidates'], 'address');
            return $conflict && count($model) > 1 ? ['primary'=>null, 'alternatives'=>[], 'cc'=>[], 'confidence'=>0.2]
                : self::modelChoice($input, 1.0);
        }, ['ai.round.writer'=>'dry-run']);
        $this->queue->enqueue($finding, 3);
        $exception = null;
        try {
            $this->advanceComparison(8);
        } catch (\App\Service\FindingFormException $error) {
            // The baseline accepts this candidate but rejects it while saving the route.
            if ($key !== 'esctab-only') throw $error;
            $exception = $error::class;
        }
        $this->recordComparison($key, $finding, $model, [
            'exception'=>$exception, 'source'=>$this->securityOutcome->source,
            'contacts'=>array_column($this->securityOutcome->contacts, 'value'), 'visited'=>$visited,
        ]);
    }

    public static function oldFixtures(): iterable
    {
        foreach (['ai-foreign', 'ai-conflict', 'reuse-older', 'reuse-refresh'] as $mode) {
            foreach ([true, 2, null] as $version) yield $mode.'-'.json_encode($version) => [$mode, $version];
        }
    }

    #[DataProvider('oldFixtures')]
    public function testReviewStoredAttempts(string $mode, mixed $version): void
    {
        $this->migrate('20261127110000');
        $this->migrate('20261127140000');
        $host = 'silberpfad.example';
        $finding = $this->finding($host);
        $own = 'archiv@'.$host;
        $other = $mode === 'ai-conflict' ? 'post@'.$host : 'info@bergpost.example';
        $stamp = $version === null ? [] : ['recipient_evidence'=>['mailbox_context_checked'=>$version]];
        $contact = static fn (string $address): array => ['channel'=>'email', 'value'=>$address, 'quote'=>'E-Mail: '.$address];
        $imprint = 'https://'.$host.'/impressum';
        $fresh = 'https://'.$host.'/kontakt';
        if (str_starts_with($mode, 'ai-')) {
            $evidence = ['source'=>$imprint, 'source_type'=>'imprint', 'quote'=>'E-Mail: '.$other, 'page_read'=>true];
            $this->researchContact($finding, 'ai_web', $imprint, [$contact($other) + ['ai_web'=>$evidence] + $stamp]);
        } else {
            $values = $mode === 'reuse-older' ? [[$own, []], [$other, $stamp]] : [[$other, $stamp]];
            foreach ($values as $index => [$address, $facts]) {
                $donor = $this->finding($host, path:'/archive-'.$index.'?s=marker');
                $this->securityOutcome = new ContactDiscoveryResult('found', $imprint, [$contact($address) + $facts], metadata:['local_page'=>'imprint']);
                self::getContainer()->get(ContactWorklist::class)->add($donor->getId());
                $this->research->enqueueWorklist($donor, $host);
                $this->research->once();
                $this->db->executeStatement("UPDATE contact_discovery SET fetched_at=datetime('now', ?) WHERE finding_id=?",
                    [($index === 0 ? '-2 hours' : '-1 hour'), $donor->getId()]);
            }
        }
        $this->securityOutcome = new ContactDiscoveryResult('found', $fresh, [$contact($own)], metadata:['local_page'=>'contact_page']);
        $model = [];
        $this->contactModel(static function (array $input) use (&$model, $mode): array {
            $model = array_column($input['candidates'], 'address');
            return $mode === 'ai-conflict' && count($model) > 1 ? ['primary'=>null, 'alternatives'=>[], 'cc'=>[], 'confidence'=>0.2]
                : self::modelChoice($input, 1.0);
        }, ['ai.round.writer'=>'dry-run']);
        $this->queue->enqueue($finding, 3);
        $this->advanceComparison(9);
        $this->recordComparison($mode.'-'.json_encode($version), $finding, $model, ['research_calls'=>$this->researchCalls]);
    }

    private function advanceComparison(int $steps): void
    {
        for ($step = 0; $step < $steps; ++$step) {
            $this->queue->once();
            $this->research->once();
        }
    }

    private function recordComparison(string $key, Finding $finding, array $model, array $trace): void
    {
        $run = $this->queue->current($finding->getId());
        $selected = self::getContainer()->get(ContactRouteService::class)->state($finding)['selected'];
        $jobs = (int) $this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='writer'");
        $row = $trace + [
            'id'=>$key, 'exception'=>null, 'writer'=>$jobs, 'choice'=>$run['details']['contactChoice']['issue'] ?? null,
            'stage'=>$run['stage'], 'reason'=>$run['reason'], 'destination'=>$selected['destination'] ?? null,
            'channel'=>$selected['channel'] ?? null, 'selected_source'=>$selected['source'] ?? null, 'model'=>$model,
        ];
        file_put_contents('/app/contact-comparison.jsonl', json_encode($row, JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND);
        self::assertTrue(in_array($jobs, [0, 1], true));
    }
