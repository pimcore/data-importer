<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataImporterBundle\Queue;

use Carbon\Carbon;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Pimcore\Db;

/**
 * @internal
 */
final class QueueService
{
    public const QUEUE_TABLE_NAME = 'bundle_data_hub_data_importer_queue';

    // a run of many rows is queued in few statements, each well below max_allowed_packet
    private const int ITEMS_PER_INSERT = 500;

    /**
     * @return Connection
     */
    private function getDb()
    {
        /** @var Connection $db */
        $db = Db::get();

        return $db;
    }

    private function getCurrentQueueTableOperationTime(): int
    {
        $carbonNow = Carbon::now();

        return (int)($carbonNow->getTimestamp() . str_pad((string)$carbonNow->milli, 3, '0'));
    }

    /**
     * @param string $configName
     * @param string $executionType
     * @param string $jobType
     * @param string $data
     *
     * @throws Exception
     */
    public function addItemToQueue(string $configName, string $executionType, string $jobType, string $data, int $userOwner = 0): void
    {
        $db = $this->getDb();

        try {
            $db->executeQuery(sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE timestamp = VALUES(timestamp)',
                self::QUEUE_TABLE_NAME,
                implode(',', ['timestamp', 'configName', 'data', 'executionType', 'jobType', 'userOwner']),
                implode(',', [
                    $this->getCurrentQueueTableOperationTime(),
                    $db->quote($configName),
                    $db->quote($data),
                    $db->quote($executionType),
                    $db->quote($jobType),
                    $userOwner
                ])
            ));
        } catch (TableNotFoundException $exception) {
            $this->createQueueTableIfNotExisting(function () use ($configName, $executionType, $jobType, $data, $userOwner) {
                $this->addItemToQueue($configName, $executionType, $jobType, $data, $userOwner);
            });
        }
    }

    /**
     * Adds all items or none, so that a worker already running never takes a part of them; many rows per statement,
     * and the items read only as they are added.
     *
     * @param iterable<string> $items the data of each item
     *
     * @throws Exception
     */
    public function addItemsToQueue(
        string $configName,
        string $executionType,
        string $jobType,
        iterable $items,
        int $userOwner = 0
    ): void {
        // creating the table ends any open transaction, so it comes first
        $this->createQueueTableIfNotExisting();

        $addItems = function () use ($configName, $executionType, $jobType, $items, $userOwner): void {
            $chunk = [];
            foreach ($items as $data) {
                $chunk[] = $data;
                if (count($chunk) === self::ITEMS_PER_INSERT) {
                    $this->insertItems($configName, $executionType, $jobType, $chunk, $userOwner);
                    $chunk = [];
                }
            }
            if ($chunk !== []) {
                $this->insertItems($configName, $executionType, $jobType, $chunk, $userOwner);
            }
        };

        $this->getDb()->transactional($addItems);
    }

    /**
     * @param non-empty-list<string> $items
     *
     * @throws Exception
     */
    private function insertItems(
        string $configName,
        string $executionType,
        string $jobType,
        array $items,
        int $userOwner
    ): void {
        $timestamp = $this->getCurrentQueueTableOperationTime();
        $parameters = [];
        foreach ($items as $data) {
            array_push($parameters, $timestamp, $configName, $data, $executionType, $jobType, $userOwner);
        }

        $this->getDb()->executeStatement(
            sprintf(
                'INSERT INTO %s (timestamp, configName, data, executionType, jobType, userOwner) VALUES %s',
                self::QUEUE_TABLE_NAME,
                implode(',', array_fill(0, count($items), '(?, ?, ?, ?, ?, ?)'))
            ),
            $parameters
        );
    }

    /**
     * @param \Closure|null $callable
     *
     * @return mixed|null
     *
     * @throws Exception
     */
    private function createQueueTableIfNotExisting(?\Closure $callable = null)
    {
        $this->getDb()->executeQuery(sprintf('CREATE TABLE IF NOT EXISTS %s (
            id bigint AUTO_INCREMENT,
            timestamp bigint NULL,
            userOwner int unsigned NOT NULL DEFAULT 0,

            configName varchar(80) NULL,
            `data` MEDIUMTEXT null,
            executionType varchar(20) NULL,
            jobType varchar(20) NULL,
            dispatched bigint NULL,
            workerId varchar(13) NULL,
            PRIMARY KEY (id),
            KEY `bundle_index_queue_configName_index` (`configName`),
            KEY `bundle_index_queue_executiontype_workerId` (`executionType`, `workerId`),
            KEY `bundle_index_queue_configName_index_executionType` (`configName`, `executionType`),
            KEY `bundle_index_queue_executiontype_userOwner` (`userOwner`))
        ', self::QUEUE_TABLE_NAME));

        if ($callable) {
            return $callable();
        }

        return null;
    }

    /**
     * @param string $executionType
     * @param int $limit
     * @param bool $dispatch
     *
     * @return array
     *
     * @throws \Doctrine\DBAL\Driver\Exception|Exception
     */
    public function getAllQueueEntryIds(string $executionType, int $limit = 100000, bool $dispatch = false): array
    {
        try {
            if ($dispatch === true) {
                $dispatchId = time();
                $workerId = uniqid();

                $this->getDb()->executeQuery('UPDATE ' . self::QUEUE_TABLE_NAME . ' SET dispatched = ?, workerId = ? WHERE executionType = ? AND (ISNULL(dispatched) OR dispatched < ?) LIMIT ' . intval($limit),
                    [$dispatchId, $workerId, $executionType, $dispatchId - 3000]);

                $results = $this->getDb()->fetchFirstColumn(
                    sprintf('SELECT id FROM %s WHERE executionType = ? AND workerId = ?', self::QUEUE_TABLE_NAME),
                    [$executionType, $workerId]
                );
            } else {
                $results = $this->getDb()->fetchFirstColumn(
                    sprintf('SELECT id FROM %s WHERE executionType = ?', self::QUEUE_TABLE_NAME),
                    [$executionType]
                );
            }

            return $results ?? []; // @phpstan-ignore-line
        } catch (TableNotFoundException $exception) {
            return $this->createQueueTableIfNotExisting(function () use ($executionType, $limit) {
                return $this->getAllQueueEntryIds($executionType, $limit);
            });
        }
    }

    /**
     * @param int $id
     *
     * @return array
     *
     * @throws Exception
     */
    public function getQueueEntryById(int $id): array
    {
        try {
            $result = $this->getDb()->fetchAssociative(
                sprintf('SELECT * FROM %s WHERE id = ?', self::QUEUE_TABLE_NAME),
                [$id]
            );

            return is_array($result) ? $result : [];
        } catch (TableNotFoundException $exception) {
            return $this->createQueueTableIfNotExisting(function () use ($id) {
                return $this->getQueueEntryById($id);
            });
        }
    }

    public function getQueueItemCount(string $configName, ?string $jobType = null): int
    {
        $sql = sprintf('SELECT count(*) as count FROM %s WHERE configName = ?', self::QUEUE_TABLE_NAME);
        $params = [$configName];
        if ($jobType !== null) {
            $sql .= ' AND jobType = ?';
            $params[] = $jobType;
        }

        try {
            return $this->getDb()->fetchOne($sql, $params) ?? 0;
        } catch (TableNotFoundException $exception) {
            return $this->createQueueTableIfNotExisting(function () use ($configName, $jobType) {
                return $this->getQueueItemCount($configName, $jobType);
            });
        }
    }

    /**
     * @param int $id
     *
     * @throws Exception
     */
    public function markQueueEntryAsProcessed($id): void
    {
        try {
            $this->getDb()->executeQuery(
                sprintf('DELETE FROM %s WHERE id = ?', self::QUEUE_TABLE_NAME),
                [$id]
            );
        } catch (TableNotFoundException $exception) {
            $this->createQueueTableIfNotExisting();
        }
    }

    /**
     * @param string $configName
     * @param int|null $keepItemId a queue item of the configuration that is not removed
     *
     * @return int the number of removed queue items
     *
     * @throws Exception
     */
    public function cleanupQueueItems(string $configName, ?int $keepItemId = null): int
    {
        $sql = sprintf('DELETE FROM %s WHERE configName = ?', self::QUEUE_TABLE_NAME);
        $params = [$configName];
        if ($keepItemId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $keepItemId;
        }

        try {
            return (int) $this->getDb()->executeStatement($sql, $params);
        } catch (TableNotFoundException $exception) {
            $this->createQueueTableIfNotExisting();

            return 0;
        }
    }
}
