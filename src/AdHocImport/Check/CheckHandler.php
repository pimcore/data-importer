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

use Pimcore\Bundle\DataImporterBundle\Schema\AdHocImportDryRunParameters;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Messenger\Handler\AbstractAutomationActionHandler;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\User;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Checks an uploaded file in the background, as the user who started the check. Its progress is kept in the job run's
 * context; a cancelled run, or one a later check replaced, keeps nothing. Delivered again after its worker died, it
 * fails the check rather than die the same way again.
 *
 * @internal
 */
#[AsMessageHandler]
final class CheckHandler extends AbstractAutomationActionHandler
{
    public const string JOB_NAME = 'data_importer_ad_hoc_check';

    // its own execution context: a failed check fails its run without stopping the workers
    public const string CONTEXT = 'data_importer_ad_hoc_check';

    // the one element the job's step runs for: the step fails, so the run fails, when the check does
    public const string ELEMENT_TYPE = 'data-importer-ad-hoc-file';

    public const string ENV_USER = 'userId';

    public const string ENV_FILE = 'fileId';

    public const string ENV_CHECK = 'checkId';

    public const string ENV_PARAMETERS = 'parameters';

    public const string CONTEXT_PROCESSED = 'processedRows';

    public const string CONTEXT_TOTAL = 'totalRows';

    public function __construct(
        private readonly CheckRunner $runner,
        private readonly UserResolverInterface $userResolver,
        private readonly ActingUser $actingUser,
    ) {
        parent::__construct();
    }

    public function __invoke(CheckMessage $message): void
    {
        $jobRun = $this->getJobRun($message, true);
        if (!$this->isRunning($jobRun)) {
            return;
        }

        $environment = $jobRun->getJob()?->getEnvironmentData() ?? [];
        $userId = $environment[self::ENV_USER] ?? null;
        $fileId = $environment[self::ENV_FILE] ?? null;
        $checkId = $environment[self::ENV_CHECK] ?? null;
        $parameters = $environment[self::ENV_PARAMETERS] ?? null;
        // a run started again by someone else would read the files of the first user
        if (!is_int($userId) || $jobRun->getOwnerId() !== $userId) {
            throw new UnrecoverableMessageHandlingException('This check was started by another user.');
        }
        if (!is_string($fileId) || !is_string($checkId) || !is_array($parameters)) {
            throw new UnrecoverableMessageHandlingException('This check names no file to check.');
        }

        $user = $this->user($userId);
        $settings = AdHocImportDryRunParameters::fromArray($parameters);
        $goOn = fn (int $processed, int $total): bool => $this->progressed($message, $processed, $total);
        $this->actingUser->run(
            $user,
            fn (): bool => $this->runner->run($user, $fileId, $checkId, $settings, $goOn)
        );
    }

    /**
     * Read anew: a worker lives through many messages, and the user's rights can change meanwhile.
     */
    private function user(int $userId): User
    {
        $key = 'user_' . $userId;
        if (RuntimeCache::isRegistered($key)) {
            RuntimeCache::getInstance()->offsetUnset($key);
        }
        $user = $this->userResolver->getById($userId);
        if (!$user instanceof User || !$user->isActive()) {
            throw new UnrecoverableMessageHandlingException('The user who started this check is gone or inactive.');
        }

        return $user;
    }

    private function progressed(CheckMessage $message, int $processed, int $total): bool
    {
        $jobRun = $this->getJobRun($message, true);
        if (!$this->isRunning($jobRun)) {
            return false;
        }
        $this->counted($jobRun, $processed, $total);

        return true;
    }

    private function counted(JobRun $jobRun, int $processed, int $total): void
    {
        $context = $jobRun->getContext() ?? [];
        $context[self::CONTEXT_PROCESSED] = $processed;
        $context[self::CONTEXT_TOTAL] = $total;
        $jobRun->setContext($context);
        $this->jobRunRepository?->update($jobRun);
    }
}
