<?php

declare(strict_types=1);
namespace App\Service;

interface GmailDraftGatewayInterface
{
    public function configured(): bool;
    public function submit(array $request): array;
    public function readDraft(array $request): array;
    public function replace(array $request): array;
    public function delete(array $request): array;
    public function deleteConfirmed(array $request): array;
    /** For missing drafts, acknowledge the bridge after the local commit callback returns. */
    public function reconcile(array $request, ?\Closure $commitLocal = null): array;
    public function track(array $request): array;
    public function sync(array $request): array;
    public function sentSearch(array $request): array;
}
