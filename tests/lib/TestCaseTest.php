<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OCP\Constants;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Test\Traits\UserTrait;

/**
 * Tests for TestCase helpers. System config is persisted to config.php, so a
 * value leaked by a test outlives the run and the next one. The cleanup after
 * each test class must keep the data that existed before the tests ran.
 */
#[\PHPUnit\Framework\Attributes\Group('DB')]
class TestCaseTest extends TestCase {
	use UserTrait;

	private const KEY = 'testcase_overwrite_system_config';

	private IConfig $config;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->config = Server::get(IConfig::class);
		$this->config->deleteSystemValue(self::KEY);
	}

	#[\Override]
	protected function tearDown(): void {
		parent::tearDown();

		$this->config->deleteSystemValue(self::KEY);
	}

	public function testOverwriteSetsTheValue(): void {
		$this->overwriteSystemConfig(self::KEY, 'overwritten');

		$this->assertSame('overwritten', $this->config->getSystemValue(self::KEY));
	}

	public function testRestoreRemovesAPreviouslyUnsetKey(): void {
		$this->overwriteSystemConfig(self::KEY, 'overwritten');
		$this->restoreAllSystemConfig();

		$this->assertSame('fallback', $this->config->getSystemValue(self::KEY, 'fallback'));
	}

	public function testRestoreReturnsThePreviousValue(): void {
		$this->config->setSystemValue(self::KEY, 'original');

		$this->overwriteSystemConfig(self::KEY, 'overwritten');
		$this->restoreAllSystemConfig();

		$this->assertSame('original', $this->config->getSystemValue(self::KEY));
	}

	public function testRestoreReturnsThePreviousValueAfterRepeatedOverwrites(): void {
		$this->config->setSystemValue(self::KEY, 'original');

		$this->overwriteSystemConfig(self::KEY, 'first');
		$this->overwriteSystemConfig(self::KEY, 'second');
		$this->restoreAllSystemConfig();

		$this->assertSame('original', $this->config->getSystemValue(self::KEY));
	}

	public function testRestoreIsIdempotent(): void {
		$this->config->setSystemValue(self::KEY, 'original');

		$this->overwriteSystemConfig(self::KEY, 'overwritten');
		$this->restoreAllSystemConfig();
		$this->config->setSystemValue(self::KEY, 'set afterwards');
		$this->restoreAllSystemConfig();

		$this->assertSame('set afterwards', $this->config->getSystemValue(self::KEY));
	}

	/** false is falsy but set: an isset-based check would wrongly delete the key. */
	public function testRestoreReturnsAPreviousFalseValue(): void {
		$this->config->setSystemValue(self::KEY, false);

		$this->overwriteSystemConfig(self::KEY, true);
		$this->restoreAllSystemConfig();

		$this->assertFalse($this->config->getSystemValue(self::KEY, 'fallback'));
	}

	// This test cannot fail if this suite is run standalone.
	// It will only fail if the mount provider collection wasn't correctly reset after a different test suite was executed before this one.
	public function testMountProviderCollectionReset(): void {
		$owner = $this->createUser('owner', 'password');
		$receiver = $this->createUser('receiver', 'password');

		$ownerUserFolder = Server::get(IRootFolder::class)->getUserFolder($owner->getUID());
		$ownerNode = $ownerUserFolder->newFolder('foo');
		$this->assertInstanceOf(Folder::class, $ownerNode);

		$manager = Server::get(IManager::class);
		$manager->createShare(
			$manager->newShare()
				->setShareType(IShare::TYPE_USER)
				->setShareOwner($owner->getUID())
				->setSharedBy($owner->getUID())
				->setSharedWith($receiver->getUID())
				->setNode($ownerNode)
				->setPermissions(Constants::PERMISSION_ALL)
		);

		$receiverUserFolder = Server::get(IRootFolder::class)->getUserFolder($receiver->getUID());
		$receiverNode = $receiverUserFolder->get($ownerNode->getName());
		$this->assertInstanceOf(Folder::class, $receiverNode);
	}

	public function testCleanStrayDataFilesKeepsPreexistingEntries(): void {
		$dataDir = Server::get(ITempManager::class)->getTemporaryFolder();
		mkdir($dataDir . '/existing');
		touch($dataDir . '/existing/file.txt');
		mkdir($dataDir . '/added');
		touch($dataDir . '/added/file.txt');

		$this->withPreexistingData(['dataEntries' => ['existing' => true]], function () use ($dataDir): void {
			self::tearDownAfterClassCleanStrayDataFiles($dataDir);
		});

		$this->assertFileExists($dataDir . '/existing/file.txt');
		$this->assertDirectoryDoesNotExist($dataDir . '/added');
	}

	public function testCleanStoragesKeepsPreexistingRows(): void {
		$db = Server::get(IDBConnection::class);
		$existingId = $this->insertStorage($db, 'testcase::existing');
		$addedId = $this->insertStorage($db, 'testcase::added');

		try {
			$this->withPreexistingData(['maxStorageId' => $existingId], function () use ($db): void {
				self::tearDownAfterClassCleanStorages($db->getQueryBuilder());
			});

			$this->assertTrue($this->storageExists($db, $existingId));
			$this->assertFalse($this->storageExists($db, $addedId));
		} finally {
			$queryBuilder = $db->getQueryBuilder();
			$queryBuilder->delete('storages')
				->where($queryBuilder->expr()->in('numeric_id', $queryBuilder->createNamedParameter([$existingId, $addedId], IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
	}

	/**
	 * Run the callback with some of the recorded preexisting data replaced
	 */
	private function withPreexistingData(array $data, callable $callback): void {
		$property = new \ReflectionProperty(TestCase::class, 'preexistingData');
		$original = $property->getValue();
		$property->setValue(null, array_merge($original, $data));
		try {
			$callback();
		} finally {
			$property->setValue(null, $original);
		}
	}

	private function insertStorage(IDBConnection $db, string $id): int {
		$queryBuilder = $db->getQueryBuilder();
		$queryBuilder->insert('storages')
			->values([
				'id' => $queryBuilder->createNamedParameter($id),
				'available' => $queryBuilder->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		return $queryBuilder->getLastInsertId();
	}

	private function storageExists(IDBConnection $db, int $numericId): bool {
		$queryBuilder = $db->getQueryBuilder();
		$result = $queryBuilder->select('numeric_id')
			->from('storages')
			->where($queryBuilder->expr()->eq('numeric_id', $queryBuilder->createNamedParameter($numericId, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$exists = $result->fetchOne() !== false;
		$result->closeCursor();
		return $exists;
	}
}
