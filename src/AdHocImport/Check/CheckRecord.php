<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\AdHocImport\Check;

/**
 * The last check of an uploaded file: which one it is, what it went by and how far it got.
 *
 * @internal
 */
final readonly class CheckRecord
{
    /**
     * @param string $checkId names this check: a later one replaces it, and what this one finds after is dropped
     * @param int|null $jobRunId the engine's job run; null for a check made in the request
     * @param string|null $error why it failed, as the user may read it
     * @param bool $started whether a worker took it: one delivered again took it before and died
     * @param int|null $movedAt when its worker last got on, as a Unix time: taking it, or finishing a block
     */
    public function __construct(
        public string $checkId,
        public string $fingerprint,
        public CheckState $state,
        public ?int $jobRunId = null,
        public ?string $error = null,
        public ?CheckSummary $summary = null,
        public bool $started = false,
        public ?int $movedAt = null,
    ) {
    }

    public static function running(string $checkId, string $fingerprint): self
    {
        return new self($checkId, $fingerprint, CheckState::Running);
    }

    public function withJobRun(int $jobRunId): self
    {
        return new self(
            $this->checkId,
            $this->fingerprint,
            $this->state,
            $jobRunId,
            $this->error,
            $this->summary,
            $this->started,
            $this->movedAt
        );
    }

    public function asStarted(int $time): self
    {
        return $this->movedOn($time, true);
    }

    public function movedOn(int $time, ?bool $started = null): self
    {
        return new self(
            $this->checkId,
            $this->fingerprint,
            $this->state,
            $this->jobRunId,
            $this->error,
            $this->summary,
            $started ?? $this->started,
            $time
        );
    }

    /**
     * A check a worker took and has not got on with for this long: its worker died, and it is not delivered again
     * before the transport's redelivery, often an hour later.
     */
    public function stalled(int $time, int $limit): bool
    {
        return $this->state === CheckState::Running
            && $this->started
            && $this->movedAt !== null
            && $time - $this->movedAt >= $limit;
    }

    public function done(CheckSummary $summary): self
    {
        return new self(
            $this->checkId,
            $this->fingerprint,
            CheckState::Done,
            $this->jobRunId,
            null,
            $summary,
            $this->started,
            $this->movedAt
        );
    }

    public function failed(string $error): self
    {
        return new self(
            $this->checkId,
            $this->fingerprint,
            CheckState::Failed,
            $this->jobRunId,
            $error,
            null,
            $this->started,
            $this->movedAt
        );
    }

    /**
     * @param array<mixed> $data what toArray() gave, read back from storage
     */
    public static function fromArray(array $data): ?self
    {
        $state = CheckState::tryFrom((string) ($data['state'] ?? ''));
        if ($state === null || !is_string($data['checkId'] ?? null) || !is_string($data['fingerprint'] ?? null)) {
            return null;
        }

        return new self(
            $data['checkId'],
            $data['fingerprint'],
            $state,
            is_int($data['jobRunId'] ?? null) ? $data['jobRunId'] : null,
            is_string($data['error'] ?? null) ? $data['error'] : null,
            is_array($data['summary'] ?? null) ? CheckSummary::fromArray($data['summary']) : null,
            ($data['started'] ?? false) === true,
            is_int($data['movedAt'] ?? null) ? $data['movedAt'] : null
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'checkId' => $this->checkId,
            'fingerprint' => $this->fingerprint,
            'state' => $this->state->value,
            'jobRunId' => $this->jobRunId,
            'error' => $this->error,
            'summary' => $this->summary?->toArray(),
            'started' => $this->started,
            'movedAt' => $this->movedAt,
        ];
    }
}
